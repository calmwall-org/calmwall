<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * A router set up by hand before CalmWall is only looked at (View only). Internet-side rules alone
 * do not count: CalmWall never changes them and Health lists them anyway.
 */
final class Existing
{
    /** devices of interfaces that are not a network of the home (loopback, VPN and pf devices) */
    public const NOT_A_NETWORK = '/^(lo|enc|pflog|pfsync|ovpn|wg|tun|tailscale)\d*/';

    /**
     * @param array $facts Adapter\Facts::collect()
     * @param bool $calmWall CalmWall already set something up here (links, or a first setup's answers)
     * @return array ['found' => [plain lines], 'dhcp' => dnsmasq|isc|kea]; no lines = a fresh router
     */
    public static function found(array $facts, bool $calmWall): array
    {
        $dhcp = (string)($facts['other']['dhcp'] ?? 'dnsmasq');
        if ($calmWall) {
            return ['found' => [], 'dhcp' => $dhcp];
        }
        $inside = fn(array $ifs) => $ifs === [] || array_filter($ifs, fn($i) => !Preflight::internetPort((string)$i, $facts)) !== [];
        $networks = 0;
        $internet = 0;
        foreach ($facts['interfaces'] ?? [] as $key => $if) {
            if ($key === 'lan' || empty($if['enable']) || preg_match(self::NOT_A_NETWORK, (string)($if['if'] ?? '')) === 1) {
                continue;
            }
            Preflight::internetPort((string)$key, $facts) ? $internet++ : $networks++;
        }
        $rules = 0;
        foreach ($facts['manual_rule_interfaces'] ?? [] as $ifs) {
            $rules += $inside($ifs) ? 1 : 0;
        }
        $forwards = count(array_filter($facts['inbound'] ?? [], fn($r) => ($r['kind'] ?? '') === 'forward' && !Names::isManaged((string)$r['name'])));
        $ranges = count(array_filter($facts['dnsmasq']['ranges'] ?? [], fn($r) => ($r['interface'] ?? '') !== 'lan'));
        $vpns = (int)($facts['other']['vpns'] ?? 0);
        $aliases = count($facts['other']['aliases'] ?? []);

        $lines = array_values(array_filter([
            $networks > 0 ? Text::n('%d network besides the LAN', '%d networks besides the LAN', $networks) : null,
            $internet > 1 ? Text::t('More than one internet connection') : null,
            $rules > 0 ? Text::n('%d firewall rule made by hand', '%d firewall rules made by hand', $rules) : null,
            $forwards > 0 ? Text::n('%d port forward', '%d port forwards', $forwards) : null,
            $ranges > 0 ? Text::n('%d DHCP range besides the LAN', '%d DHCP ranges besides the LAN', $ranges) : null,
            $dhcp === 'isc' ? Text::t('Addresses are handed out by ISC DHCP') : null,
            $dhcp === 'kea' ? Text::t('Addresses are handed out by Kea') : null,
            $vpns > 0 ? Text::n('%d VPN', '%d VPNs', $vpns) : null,
            $aliases > 0 ? Text::n('%d alias', '%d aliases', $aliases) : null,
        ]));
        return ['found' => $lines, 'dhcp' => $dhcp];
    }
}
