<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/** names and markers of CalmWall objects */
final class Names
{
    /** description prefix of every OPNsense object CalmWall creates */
    public const MARKER = '[CalmWall]';
    /** interface group with all CalmWall networks */
    public const GROUP = 'calmwall_int';
    public const GROUP_DESCR = '[CalmWall] internal networks';

    /** display name: ASCII, starts with a letter, 1-32 chars; "/" allowed */
    private const NAME_RE = '/^[A-Za-z]([A-Za-z0-9 _\/-]{0,30}[A-Za-z0-9_-])?$/';
    /** interface description: OPNsense allows only [a-z0-9_] there */
    public const SLUG_MAX = 16;

    public static function isValidName(string $name): bool
    {
        return preg_match(self::NAME_RE, $name) === 1 && trim($name) === $name;
    }

    /** case-insensitive key for name uniqueness ("IoT" and "iot" clash) */
    public static function nameKey(string $name): string
    {
        return strtolower(trim($name));
    }

    /** may be empty: slugCandidates() supplies the fallback */
    public static function slug(string $name): string
    {
        $slug = strtolower($name);
        $slug = preg_replace('~[\s/-]+~', '_', $slug);
        $slug = preg_replace('/[^a-z0-9_]/', '', $slug);
        $slug = preg_replace('/_+/', '_', $slug);
        return rtrim(substr(trim($slug, '_'), 0, self::SLUG_MAX), '_');
    }

    /** slugs a network may use, in order of preference: from the name, then vlan<tag>, vlan<tag>_2 ... */
    public static function slugCandidates(array $net): array
    {
        $list = [];
        $base = self::slug((string)($net['name'] ?? ''));
        if ($base !== '' && preg_match('/^[a-z]/', $base)) {
            $list[] = $base;
        }
        $tag = (int)($net['tag'] ?? 0);
        if ($tag > 0) {
            $list[] = 'vlan' . $tag;
            for ($i = 2; $i <= 9; $i++) {
                $list[] = 'vlan' . $tag . '_' . $i;
            }
        }
        return $list;
    }

    /**
     * decided together so the result is stable: a network keeps its current description while it is
     * one of its candidates and free, and always while the network is being deleted
     */
    public static function assignSlugs(array $networks, array $facts): array
    {
        $owned = [];
        foreach ($networks as $net) {
            if (!empty($net['interface'])) {
                $owned[$net['interface']] = true;
            }
        }
        $taken = [];
        foreach ($facts['interfaces'] ?? [] as $key => $if) {
            if (isset($owned[$key])) {
                continue;
            }
            $taken[strtolower((string)$key)] = true;
            if (($if['descr'] ?? '') !== '') {
                $taken[strtolower((string)$if['descr'])] = true;
            }
        }
        $free = fn(string $slug) => !isset($taken[$slug]) && !self::isReservedSlug($slug);

        $uuids = array_keys($networks);
        sort($uuids, SORT_STRING);
        $result = [];
        foreach ($uuids as $uuid) {
            $net = $networks[$uuid];
            $current = strtolower((string)($facts['interfaces'][$net['interface'] ?? '']['descr'] ?? ''));
            if ($current === '') {
                continue;
            }
            $deleting = ($net['state'] ?? '') === 'deleting';
            if ($deleting || (in_array($current, self::slugCandidates($net), true) && $free($current) &&
                    !in_array($current, $result, true))) {
                $result[$uuid] = $current;
            }
        }
        foreach ($uuids as $uuid) {
            if (isset($result[$uuid])) {
                continue;
            }
            $result[$uuid] = '';
            foreach (self::slugCandidates($networks[$uuid]) as $slug) {
                if ($free($slug) && !in_array($slug, $result, true)) {
                    $result[$uuid] = $slug;
                    break;
                }
            }
        }
        return array_replace(array_fill_keys(array_keys($networks), ''), $result);
    }

    public static function vlanDescr(string $name): string
    {
        return self::MARKER . ' ' . $name;
    }

    public static function rangeDescr(string $name): string
    {
        return self::MARKER . ' ' . $name . ' DHCP';
    }

    public static function isManaged(?string $descr): bool
    {
        return $descr !== null && strpos($descr, self::MARKER) === 0;
    }

    /** aliases OPNsense makes itself */
    private const OPNSENSE_ALIASES = ['bogons', 'bogonsv6', 'virusprot', 'sshlockout'];

    /** an alias someone made in OPNsense: not CalmWall's, not one of OPNsense's own */
    public static function handMadeAlias(string $name, string $descr): bool
    {
        return !self::isManaged($descr) && !str_starts_with($name, '__') && !in_array($name, self::OPNSENSE_ALIASES, true);
    }

    /** names OPNsense uses for interface identifiers and well-known devices */
    public static function isReservedSlug(string $slug): bool
    {
        return in_array($slug, ['wan', 'lan', 'lo0', 'any', 'self', 'enc0', 'openvpn', 'ipsec', 'wireguard'], true)
            || preg_match('/^opt\d+$/', $slug) === 1
            || $slug === self::GROUP;
    }
}
