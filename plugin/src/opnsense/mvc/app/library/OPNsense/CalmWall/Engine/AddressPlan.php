<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Address plan suggestions: <base>.<tag>.0/24, gateway .1, DHCP .15-.245.
 */
final class AddressPlan
{
    public const DEFAULT_LEASE = 86400;

    /** "A.B" with both octets 0-255 */
    public static function isValidBase(string $base): bool
    {
        if (!preg_match('/^(\d{1,3})\.(\d{1,3})$/', $base, $m)) {
            return false;
        }
        return (int)$m[1] <= 255 && (int)$m[2] <= 255;
    }

    /** next free tag of 10, 20, 30, ... 4090 */
    public static function nextTag(array $usedTags): ?int
    {
        $used = array_map('intval', $usedTags);
        for ($tag = 10; $tag <= 4090; $tag += 10) {
            if (!in_array($tag, $used, true)) {
                return $tag;
            }
        }
        return null;
    }

    /** null for an invalid base or a tag outside 1-255 (the third octet) */
    public static function subnetFor(string $base, int $tag): ?string
    {
        if (!self::isValidBase($base) || $tag < 1 || $tag > 255) {
            return null;
        }
        return sprintf('%s.%d.0/24', $base, $tag);
    }

    /**
     * For a /24: gateway .1, DHCP .15-.245.
     * @return array{gateway:string,dhcp_start:string,dhcp_end:string}|null
     */
    public static function defaultsFor(string $subnet): ?array
    {
        $parsed = Ip4::parseCidr($subnet);
        if ($parsed === null) {
            return null;
        }
        [$net, $prefix] = $parsed;
        $size = Ip4::size($prefix);
        $start = $size > 32 ? 15 : 2;
        $end = $size > 32 ? $size - 11 : $size - 2;
        return [
            'gateway' => Ip4::offset($net, 1),
            'dhcp_start' => Ip4::offset($net, $start),
            'dhcp_end' => Ip4::offset($net, $end),
        ];
    }

    /** A taken tag moves up by one (31, 32 ...); templates not listed take the next free of 70, 80 ... */
    public const TEMPLATE_TAGS = ['trusted' => 10, 'guests' => 20, 'iot' => 30, 'media' => 40,
        'cameras' => 50, 'kids' => 60];

    /**
     * Tag (and addresses) for a template. A tag is free when no network or VLAN on the trunk uses
     * it and its subnet <base>.<tag>.0/24 does not overlap $usedSubnets ([[addr, bits], ...]).
     */
    public static function suggestForTemplate(string $base, string $template, array $usedTags, array $usedSubnets): array
    {
        $used = array_map('intval', $usedTags);
        $free = function (int $tag) use ($base, $used, $usedSubnets): bool {
            if (in_array($tag, $used, true)) {
                return false;
            }
            $subnet = self::subnetFor($base, $tag);
            if ($subnet === null) {
                return true;
            }
            [$net, $prefix] = Ip4::parseCidr($subnet);
            foreach ($usedSubnets as [$addr, $bits]) {
                if (Ip4::overlaps($net, $prefix, (string)$addr, (int)$bits)) {
                    return false;
                }
            }
            return true;
        };
        $tag = null;
        $preferred = self::TEMPLATE_TAGS[$template] ?? null;
        if ($preferred !== null) {
            for ($t = $preferred; $t <= 4094 && $tag === null; $t++) {
                $tag = $free($t) ? $t : null;
            }
        } else {
            for ($t = 70; $t <= 4090 && $tag === null; $t += 10) {
                $tag = $free($t) ? $t : null;
            }
        }
        $result = ['tag' => $tag, 'subnet' => null, 'gateway' => null, 'dhcp_start' => null,
            'dhcp_end' => null, 'dhcp_lease' => self::DEFAULT_LEASE];
        $subnet = $tag !== null ? self::subnetFor($base, $tag) : null;
        if ($subnet !== null) {
            $result = array_merge($result, ['subnet' => $subnet], self::defaultsFor($subnet));
        }
        return $result;
    }

    public static function suggest(string $base, array $usedTags): array
    {
        $tag = self::nextTag($usedTags);
        $result = ['tag' => $tag, 'subnet' => null, 'gateway' => null, 'dhcp_start' => null,
            'dhcp_end' => null, 'dhcp_lease' => self::DEFAULT_LEASE];
        $subnet = $tag !== null ? self::subnetFor($base, $tag) : null;
        if ($subnet !== null) {
            $result = array_merge($result, ['subnet' => $subnet], self::defaultsFor($subnet));
        }
        return $result;
    }
}
