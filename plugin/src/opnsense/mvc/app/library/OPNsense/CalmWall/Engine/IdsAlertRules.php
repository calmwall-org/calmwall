<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/** Suricata alerts in plain words. Pure, unit-tested. */
final class IdsAlertRules
{
    /**
     * EVE alert rows -> ['time', 'sid', 'signature', 'category', 'severity', 'blocked', 'device', 'network', 'remote']
     * The device is the side inside a home network (home-side inspection names it); otherwise "this router".
     * @param array $networks subnet => network name
     * @param array $names ip => device name (Adapter\DeviceNames)
     */
    public static function plain(array $rows, array $networks, array $names = []): array
    {
        $out = [];
        foreach ($rows as $r) {
            $a = $r['alert'] ?? [];
            $src = (string)($r['src_ip'] ?? '');
            $dst = (string)($r['dest_ip'] ?? '');
            [$device, $network, $remote] = ['', '', ''];
            foreach ([[$src, $dst], [$dst, $src]] as [$inside, $other]) {
                $name = self::networkOf($inside, $networks);
                if ($name !== null) {
                    [$device, $network, $remote] = [$inside, $name, $other];
                    break;
                }
            }
            $out[] = [
                'time' => (int)strtotime((string)($r['timestamp'] ?? '')),
                'sid' => (int)($a['signature_id'] ?? 0),
                'signature' => (string)($a['signature'] ?? ''),
                'category' => (string)($a['category'] ?? ''),
                'severity' => (int)($a['severity'] ?? 3),
                'blocked' => ($a['action'] ?? '') === 'blocked',
                'device' => $device,
                'device_name' => $device !== '' ? (string)($names[$device] ?? '') : '',
                'who' => Devices::who($device, $network, $names),
                'network' => $network,
                'remote' => $remote !== '' ? $remote : ($device === '' ? $src : ''),
            ];
        }
        return $out;
    }

    /** one event per device, signature and hour; severity 1-2 only */
    public static function events(array $alerts, array $seen, int $max = Threats::MAX_EVENTS): array
    {
        $events = [];
        $over = 0;
        foreach ($alerts as $a) {
            if ($a['severity'] > 2 || $a['sid'] === 0) {
                continue;
            }
            $key = ($a['device'] ?: 'router') . '|' . $a['sid'] . '|' . intdiv($a['time'], 3600);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true; // also when left out: the summary event covers it
            if (count($events) >= $max) {
                $over++;
                continue;
            }
            $who = $a['device'] !== '' ? ($a['who'] ?? Devices::who($a['device'], $a['network'], [])) : Text::t('This router');
            $events[] = ['network' => $a['network'] !== '' ? $a['network'] : 'CalmWall', 'severity' => $a['blocked'] ? 'warning' : 'info',
                'message' => $a['blocked']
                    ? Text::t('%s: threat blocked — %s (signature %d).', $who, $a['signature'], $a['sid'])
                    : Text::t('%s: possible threat (alert only) — %s (signature %d).', $who, $a['signature'], $a['sid'])];
        }
        $min = intdiv(time(), 3600) - 24;
        $seen = array_filter($seen, fn($k) => (int)substr(strrchr($k, '|'), 1) >= $min, ARRAY_FILTER_USE_KEY);
        return [$events, $seen, $over];
    }

    /**
     * Repeats grouped: one row per signature and device per day, newest first,
     * with the count and the last time, so a flood of one alert cannot hide a second threat.
     * @param array $alerts plain() rows, oldest first
     */
    public static function group(array $alerts, int $limit = 20): array
    {
        $rows = [];
        foreach ($alerts as $a) {
            $key = $a['sid'] . '|' . ($a['device'] ?: 'router') . '|' . date('Y-m-d', $a['time']);
            if (!isset($rows[$key])) {
                $rows[$key] = $a + ['count' => 0, 'first' => $a['time']];
            }
            $rows[$key] = array_merge($rows[$key], array_intersect_key($a, array_flip(['time', 'blocked', 'remote', 'severity'])));
            $rows[$key]['count']++;
        }
        $rows = array_values($rows);
        usort($rows, fn($x, $y) => $y['time'] <=> $x['time']);
        return array_slice($rows, 0, $limit);
    }

    private static function networkOf(string $ip, array $networks): ?string
    {
        if (!Ip4::isAddress($ip)) {
            return null;
        }
        foreach ($networks as $cidr => $name) {
            $p = Ip4::parseCidr($cidr);
            if ($p !== null && Ip4::contains($p[0], $p[1], $ip)) {
                return $name;
            }
        }
        return null;
    }
}
