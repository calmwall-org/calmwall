<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Who is online: one list for the Devices counts and the page, so they always agree.
 * Pure: Adapter\Stats collects the ARP table, the leases and the interfaces.
 */
final class Online
{
    /** FreeBSD net.link.ether.inet.max_age default: an ARP entry's "expires" counts down from it */
    public const ARP_MAX_AGE = 1200;
    /** the ARP lifetime: FreeBSD renews a used entry only near its end, so its age is not last activity */
    public const ONLINE_AGE = self::ARP_MAX_AGE;
    /** OPNsense's Dnsmasq default when a range has no lease time */
    public const DEFAULT_LEASE = 86400;

    /**
     * @param array $arp    `arp -an --libxo json` entries: ip-address, mac-address, interface, expires, permanent, hostname
     * @param array $leases Dnsmasq records: address, hwaddr, hostname, expire
     * @param array $nets   interface key => [device, address, bits, network ref ('lan', uuid or ''), lease seconds]
     *                      in display order
     * @param array $names  ip => name (Adapter\DeviceNames)
     */
    public static function list(array $arp, array $leases, array $nets, array $names, int $now): array
    {
        $byDev = [];
        foreach ($nets as $key => $n) {
            $byDev[(string)$n[0]] = $key;
        }
        $own = [];
        $found = [];
        foreach ($arp as $e) {
            $ip = (string)($e['ip-address'] ?? '');
            if (!empty($e['permanent'])) {
                $own[$ip] = true;
                continue;
            }
            $key = $byDev[(string)($e['interface'] ?? '')] ?? null;
            $mac = strtolower((string)($e['mac-address'] ?? ''));
            if ($key === null || !Ip4::isAddress($ip) || !preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/', $mac)) {
                continue; // another interface (the internet side) or an unanswered lookup ("incomplete")
            }
            $left = isset($e['expires']) ? (int)$e['expires'] : null;
            $host = (string)($e['hostname'] ?? '');
            $found[$ip] = ['key' => $key, 'ip' => $ip, 'mac' => $mac, 'arp_name' => $host !== '?' ? $host : '',
                'seen' => $left !== null ? $now - max(0, self::ARP_MAX_AGE - $left) : $now];
        }
        foreach ($leases as $l) {
            $ip = (string)($l['address'] ?? '');
            $expire = (int)($l['expire'] ?? 0);
            if (isset($found[$ip]) || isset($own[$ip]) || !Ip4::isAddress($ip) || ($expire !== 0 && $expire < $now)) {
                continue;
            }
            foreach ($nets as $key => $n) {
                if (Ip4::contains((string)$n[1], (int)$n[2], $ip)) {
                    $lease = (int)($n[4] ?? 0) ?: self::DEFAULT_LEASE;
                    $found[$ip] = ['key' => $key, 'ip' => $ip, 'mac' => strtolower((string)($l['hwaddr'] ?? '')),
                        'arp_name' => '', 'seen' => $expire > 0 ? min($now, $expire - $lease) : null];
                    break;
                }
            }
        }
        $order = array_flip(array_keys($nets));
        $rows = [];
        foreach ($found as $ip => $d) {
            $name = DeviceName::clean((string)($names[$ip] ?? ''));
            $rows[] = ['interface' => $d['key'], 'network' => (string)$nets[$d['key']][3], 'ip' => $ip,
                'name' => $name !== '' ? $name : DeviceName::clean($d['arp_name']),
                'online' => $d['seen'] !== null && $now - $d['seen'] <= self::ONLINE_AGE,
                'seen' => $d['seen']];
        }
        usort($rows, fn($a, $b) => [$order[$a['interface']], $a['name'] === '', strtolower($a['name']), ip2long($a['ip'])]
            <=> [$order[$b['interface']], $b['name'] === '', strtolower($b['name']), ip2long($b['ip'])]);
        return $rows;
    }

    /** the online counts of the same list: [total, interface key => count] */
    public static function counts(array $rows): array
    {
        $on = array_values(array_filter($rows, fn($r) => $r['online']));
        return [count($on), array_count_values(array_column($on, 'interface'))];
    }

    /** "online", "seen 25 min ago", "seen 2 h ago", "has an address" (a lease without a start) */
    public static function seenText(array $row, int $now): string
    {
        if ($row['online']) {
            return Text::t('online');
        }
        if ($row['seen'] === null) {
            return Text::t('has an address');
        }
        $min = max(1, intdiv($now - (int)$row['seen'], 60));
        return $min < 60 ? Text::t('seen %d min ago', $min) : Text::t('seen %d h ago', intdiv($min, 60));
    }
}
