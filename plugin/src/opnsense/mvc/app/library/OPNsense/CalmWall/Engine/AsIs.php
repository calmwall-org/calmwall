<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * View only: the router's networks and firewall rules as OPNsense has them, shown read-only. No
 * interpretation (no access map): the table is OPNsense's own, with names instead of keys.
 */
final class AsIs
{
    /** interface key => the name the person gave it */
    public static function names(array $facts): array
    {
        $out = [];
        foreach ($facts['interfaces'] ?? [] as $key => $if) {
            $out[$key] = (string)($if['descr'] ?? '') !== '' ? (string)$if['descr'] : strtoupper((string)$key);
        }
        return $out;
    }

    /**
     * One card per network of the home (assigned, on, not the internet side).
     * @param array $dhcp ['isc' => key => [from, to], 'kea' => [[subnet, pools], ...]]
     */
    public static function networks(array $facts, array $dhcp): array
    {
        $names = self::names($facts);
        $vlans = [];
        foreach ($facts['vlans'] ?? [] as $v) {
            $vlans[(string)$v['vlanif']] = $v;
        }
        $out = [];
        foreach ($facts['interfaces'] ?? [] as $key => $if) {
            $device = (string)($if['if'] ?? '');
            if (empty($if['enable']) || Preflight::internetPort((string)$key, $facts) || preg_match(Existing::NOT_A_NETWORK, $device) === 1) {
                continue;
            }
            $subnets = array_map(fn($a) => Ip4::network($a[0], (int)$a[1]) . '/' . $a[1], $if['ipv4'] ?? []);
            $vlan = $vlans[$device] ?? null;
            $out[] = [
                'key' => (string)$key,
                'name' => $names[$key],
                'device' => $device,
                'vlan' => $vlan !== null ? ['tag' => (int)$vlan['tag'], 'port' => (string)$vlan['if']] : null,
                'subnets' => $subnets,
                'gateway' => array_map(fn($a) => $a[0], $if['ipv4'] ?? []),
                'dhcp' => self::dhcpOf((string)$key, $if['ipv4'] ?? [], $facts, $dhcp),
            ];
        }
        return $out;
    }

    private static function dhcpOf(string $key, array $ipv4, array $facts, array $dhcp): array
    {
        $out = [];
        foreach ($facts['dnsmasq']['ranges'] ?? [] as $r) {
            if (($r['interface'] ?? '') === $key) {
                $out[] = trim($r['start'] . ' – ' . $r['end']);
            }
        }
        if (isset($dhcp['isc'][$key])) {
            $out[] = implode(' – ', $dhcp['isc'][$key]);
        }
        foreach ($dhcp['kea'] ?? [] as [$subnet, $pools]) {
            $net = Ip4::parseCidr((string)$subnet);
            foreach ($ipv4 as $a) {
                if ($net !== null && Ip4::contains($net[0], $net[1], $a[0]) && $pools !== '') {
                    $out[] = str_replace('-', ' – ', $pools);
                }
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * A rule as a row of OPNsense's table.
     * @param array $r ['sequence', 'enabled', 'action', 'interface' (csv), 'direction', 'ipprotocol',
     *   'protocol', 'source_net', 'source_not', 'destination_net', 'destination_not', 'destination_port', 'description']
     */
    public static function rule(array $r, array $names): array
    {
        $ifs = array_values(array_filter(explode(',', (string)$r['interface']), 'strlen'));
        $net = fn(string $v, bool $not) => ($not ? '! ' : '') . self::net($v, $names);
        return [
            'order' => (int)$r['sequence'],
            'enabled' => (string)$r['enabled'] === '1',
            'floating' => count($ifs) !== 1,
            'interface' => $ifs === [] ? Text::t('Any') : implode(', ', array_map(fn($i) => $names[$i] ?? $i, $ifs)),
            'action' => (string)$r['action'],
            'direction' => (string)$r['direction'] === 'out' ? 'out' : 'in',
            'protocol' => trim(strtr((string)$r['ipprotocol'], ['inet46' => 'IPv4+6', 'inet6' => 'IPv6', 'inet' => 'IPv4'])
                . ' ' . ((string)$r['protocol'] === 'any' || (string)$r['protocol'] === '' ? '' : strtoupper((string)$r['protocol']))),
            'source' => $net((string)$r['source_net'], (string)$r['source_not'] === '1'),
            'destination' => $net((string)$r['destination_net'], (string)$r['destination_not'] === '1'),
            'port' => (string)$r['destination_port'] !== '' ? (string)$r['destination_port'] : '*',
            'description' => (string)$r['description'],
        ];
    }

    /** OPNsense's address words: "lan" = the LAN net, "lanip" = its address, "(self)" = the router */
    public static function net(string $v, array $names): string
    {
        $parts = array_map(function (string $p) use ($names) {
            if ($p === '' || $p === 'any') {
                return '*';
            }
            if ($p === '(self)') {
                return Text::t('This firewall');
            }
            if (isset($names[$p])) {
                return Text::t('%s net', $names[$p]);
            }
            if (str_ends_with($p, 'ip') && isset($names[substr($p, 0, -2)])) {
                return Text::t('%s address', $names[substr($p, 0, -2)]);
            }
            return $p;
        }, explode(',', $v));
        return implode(', ', $parts);
    }
}
