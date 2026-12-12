<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Short DHCP lease from the moment the wizard opens: a lease set just before the LAN move is kept
 * until its renewal, so clients would not ask DHCP again soon after the move. Pure.
 */
final class WizardLease
{
    public const SECONDS = 120;
    /** a wizard left open (or a browser closed) never keeps the short lease longer than this */
    public const MAX_AGE = 7200;

    /**
     * What to change when the wizard opens: null = nothing (setup done, already short, no DHCP range
     * on the LAN). Else ['saved' => setting value, 'set' => [uuid => '120']].
     * @param array $ranges Dnsmasq DHCP ranges (Adapter\Facts): uuid => [interface, start, lease]
     */
    public static function start(bool $fresh, string $saved, array $ranges, string $lanKey, int $now): ?array
    {
        if (!$fresh || trim($saved) !== '') {
            return null; // never overwrite the person's value with our own 120
        }
        $old = [];
        foreach ($ranges as $uuid => $r) {
            // the IPv4 range of the LAN (a fresh OPNsense also has an IPv6 "constructor" range there)
            if (($r['interface'] ?? '') === $lanKey && Ip4::isAddress((string)($r['start'] ?? ''))
                && preg_match('/^[0-9a-f-]{36}$/', (string)$uuid)) {
                $old[$uuid] = preg_match('/^\d{1,7}$/', (string)($r['lease'] ?? '')) ? (string)$r['lease'] : '';
            }
        }
        if ($old === []) {
            return null;
        }
        return ['saved' => self::encode($now, $old), 'set' => array_fill_keys(array_keys($old), (string)self::SECONDS)];
    }

    public static function encode(int $since, array $old): string
    {
        return $since . ';' . implode(',', array_map(fn($u, $v) => "$u=$v", array_keys($old), $old));
    }

    /** [since, [uuid => old lease ('' = OPNsense's default)]]; [0, []] when nothing is kept */
    public static function decode(string $saved): array
    {
        if (!preg_match('/^(\d{1,10});(.+)$/', trim($saved), $m)) {
            return [0, []];
        }
        $old = [];
        foreach (explode(',', $m[2]) as $pair) {
            if (preg_match('/^([0-9a-f-]{36})=(\d{0,7})$/', $pair, $p)) {
                $old[$p[1]] = $p[2];
            }
        }
        return [(int)$m[1], $old];
    }

    /**
     * Never while a confirm window is open: the move may still come, and a rollback gives it back itself.
     * "setup_state done" alone is not enough: the wizard saves it before its apply starts.
     */
    public static function due(string $saved, bool $windowOpen, int $now, bool $force = false): bool
    {
        [$since, $old] = self::decode($saved);
        if ($old === [] || $windowOpen) {
            return false;
        }
        return $force || $now - $since >= self::MAX_AGE;
    }
}
