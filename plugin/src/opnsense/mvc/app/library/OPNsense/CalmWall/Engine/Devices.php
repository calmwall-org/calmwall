<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Devices seen in a network, for "One device…" in Add exception. Pure: the controller collects
 * the leases, the ARP table and the router's own addresses, which are never offered.
 */
final class Devices
{
    /** FreeBSD net.link.ether.inet.max_age default */
    public const ARP_MAX_AGE = 1200;

    /**
     * @param array $nets         ref => [network address, bits]
     * @param array $leases       dnsmasq records: address, hwaddr, hostname, expire
     * @param array $arp          OPNsense ARP list: ip, mac, hostname, manufacturer, expires, expired, permanent
     * @param array $own          the router's own IPv4 addresses
     * @param array $leaseTimes   ref => lease time in seconds (when known)
     * @param array $reservations CalmWall reservations: mac, ip, name
     * @param callable $vendorOf  fn(string $mac): string, for macs ARP did not name
     */
    public static function list(array $nets, array $leases, array $arp, array $own, array $leaseTimes,
        array $reservations, int $now, callable $vendorOf): array
    {
        $own = array_flip($own);
        foreach ($arp as $a) {
            if (!empty($a['permanent'])) {
                $own[(string)$a['ip']] = true;
            }
        }
        $resName = [];
        $reserved = [];
        foreach ($reservations as $r) {
            $reserved[strtolower((string)$r['mac'])] = true;
            $resName[(string)$r['ip']] = (string)($r['name'] ?? '');
        }
        $found = [];
        $place = function (string $ip) use ($nets, $own): ?string {
            if (!Ip4::isAddress($ip) || isset($own[$ip])) {
                return null;
            }
            foreach ($nets as $ref => [$addr, $bits]) {
                if (Ip4::contains($addr, (int)$bits, $ip)) {
                    return (string)$ref;
                }
            }
            return null;
        };
        foreach ($leases as $l) {
            $ip = (string)($l['address'] ?? '');
            if (($ref = $place($ip)) === null) {
                continue;
            }
            $host = (string)($l['hostname'] ?? '');
            $expire = (int)($l['expire'] ?? 0);
            $found[$ip] = ['network' => $ref, 'ip' => $ip, 'mac' => strtolower((string)($l['hwaddr'] ?? '')),
                'name' => $host !== '*' ? $host : '', 'vendor' => '',
                'seen' => $expire > 0 && !empty($leaseTimes[$ref]) ? min($now, $expire - (int)$leaseTimes[$ref]) : null];
        }
        foreach ($arp as $a) {
            $ip = (string)($a['ip'] ?? '');
            if (!empty($a['expired']) || ($ref = $place($ip)) === null) {
                continue;
            }
            $mac = strtolower((string)($a['mac'] ?? ''));
            $d = $found[$ip] ?? ['network' => $ref, 'ip' => $ip, 'mac' => $mac, 'name' => '', 'vendor' => '', 'seen' => null];
            if ($d['mac'] !== $mac && $d['mac'] !== '') {
                continue; // the lease is from another device that had this address before
            }
            $d['mac'] = $mac;
            if ($d['name'] === '') {
                $d['name'] = (string)($a['hostname'] ?? '');
            }
            $d['vendor'] = (string)($a['manufacturer'] ?? '');
            $left = (int)($a['expires'] ?? -1);
            if ($left >= 0) {
                $d['seen'] = max((int)($d['seen'] ?? 0), $now - max(0, self::ARP_MAX_AGE - $left));
            }
            $found[$ip] = $d;
        }
        foreach ($found as $ip => &$d) {
            if (($resName[$ip] ?? '') !== '') {
                $d['name'] = $resName[$ip]; // the admin's name wins over the one the device announces
            }
            $d['name'] = DeviceName::clean($d['name']);
            if ($d['vendor'] === '' && $d['mac'] !== '') {
                $d['vendor'] = self::isRandomMac($d['mac']) ? '' : $vendorOf($d['mac']);
            }
            $d['random_mac'] = $d['mac'] !== '' && self::isRandomMac($d['mac']);
            $d['reserved'] = isset($reserved[$d['mac']]);
        }
        unset($d);
        $list = array_values($found);
        usort($list, fn($a, $b) => [$a['network'], ip2long($a['ip'])] <=> [$b['network'], ip2long($b['ip'])]);
        return $list;
    }

    /**
     * A device in words: "Smart TV (10.42.40.12) in Smart home", the IP
     * alone when no name is known, "this router" when there is no device.
     * @param array $names ip => name (DHCP leases, Dnsmasq hosts, CalmWall reservations)
     */
    public static function who(string $ip, string $network, array $names): string
    {
        if ($ip === '') {
            return Text::t('this router');
        }
        $name = trim((string)($names[$ip] ?? ''));
        $device = $name !== '' && $name !== '*' ? sprintf('%s (%s)', $name, $ip) : $ip;
        return $network !== '' ? Text::t('%s in %s', $device, $network) : $device;
    }

    /** locally administered MAC (phones and laptops use a random one per network) */
    public static function isRandomMac(string $mac): bool
    {
        return preg_match('/^[0-9a-f]{2}/i', $mac) === 1 && (hexdec(substr($mac, 0, 2)) & 2) === 2;
    }
}
