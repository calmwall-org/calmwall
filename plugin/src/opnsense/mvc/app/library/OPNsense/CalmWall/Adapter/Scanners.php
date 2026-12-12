<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Ip4;
use OPNsense\CalmWall\Engine\Rules;
use OPNsense\CalmWall\Engine\Text;

/**
 * Devices blocked by scan protection: pf table calmwall_scanners, filled by the TCP rules'
 * "overload" option and expired by OPNsense (alias "expire").
 */
class Scanners
{
    public const STATE = '/var/db/calmwall/scanners.json';

    /** @return array of ['ip', 'since', 'network', 'mac'] */
    public static function blocked(): array
    {
        $state = self::state();
        $out = [];
        foreach (self::table() as $ip) {
            $out[] = ['ip' => $ip, 'since' => $state[$ip]['since'] ?? null,
                'network' => $state[$ip]['network'] ?? self::networkOf($ip), 'mac' => $state[$ip]['mac'] ?? self::macOf($ip)];
        }
        return $out;
    }

    /** cron: remember new entries and log one event each; forget expired ones */
    public static function watch(): int
    {
        $state = self::state();
        $now = self::table();
        $events = new Events();
        $new = 0;
        foreach ($now as $ip) {
            if (isset($state[$ip])) {
                continue;
            }
            $network = self::networkOf($ip);
            $mac = self::macOf($ip);
            $state[$ip] = ['since' => time(), 'network' => $network, 'mac' => $mac];
            $events->add('protection.scan_blocked', 'warning', $network !== '' ? $network : 'CalmWall',
                Text::t('Device %s in network "%s" was blocked for 15 minutes: it opened too many connections (scan protection).',
                    $ip, $network !== '' ? $network : '?'),
                $mac !== '' ? "MAC $mac" : '');
            $new++;
        }
        $state = array_intersect_key($state, array_flip($now));
        self::save($state);
        return $new;
    }

    public static function unblock(string $ip): array
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return ['status' => 'error', 'message' => 'invalid address'];
        }
        // drop its source tracking too, or the next connection puts it straight back
        exec('/sbin/pfctl -q -K ' . escapeshellarg($ip) . ' 2>&1');
        exec('/sbin/pfctl -q -t ' . Rules::ALIAS_SCANNERS . ' -T delete ' . escapeshellarg($ip) . ' 2>&1', $out, $rc);
        $state = self::state();
        $network = $state[$ip]['network'] ?? self::networkOf($ip);
        unset($state[$ip]);
        self::save($state);
        (new Events())->add('protection.scan_unblocked', 'info', $network !== '' ? $network : 'CalmWall',
            Text::t('Device %s was unblocked.', $ip));
        return ['status' => $rc === 0 ? 'ok' : 'error'];
    }

    private static function table(): array
    {
        exec('/sbin/pfctl -q -t ' . Rules::ALIAS_SCANNERS . ' -T show 2>/dev/null', $out);
        return array_values(array_filter(array_map('trim', $out), fn($ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false));
    }

    private static function networkOf(string $ip): string
    {
        if (!Ip4::isAddress($ip)) {
            return '';
        }
        foreach ((new CalmWall())->networksArray() as $net) {
            $parsed = Ip4::parseCidr((string)$net['subnet']);
            if ($parsed !== null && Ip4::contains($parsed[0], $parsed[1], $ip)) {
                return (string)$net['name'];
            }
        }
        return '';
    }

    private static function macOf(string $ip): string
    {
        exec('/usr/sbin/arp -n ' . escapeshellarg($ip) . ' 2>/dev/null', $out);
        return preg_match('/at ([0-9a-f:]{17})/i', implode(' ', $out), $m) ? strtolower($m[1]) : '';
    }

    private static function state(): array
    {
        $data = @file_get_contents(self::STATE);
        $state = $data !== false ? json_decode($data, true) : null;
        return is_array($state) ? $state : [];
    }

    private static function save(array $state): void
    {
        RootFile::writePrivate(self::STATE, (string)json_encode($state), LOCK_EX);
    }
}
