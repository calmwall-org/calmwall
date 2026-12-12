<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Pre-flight checks for one network. Pure: OPNsense comes in through $facts (shape: Planner).
 * Returns [field => message]; "__global" for problems that belong to no single field.
 */
final class Preflight
{
    public const MIN_LEASE = 120;
    public const MAX_LEASE = 31536000;

    /**
     * The LAN moves with no confirm window, so only when the router's page will open on the new address.
     * $webgui: ['antilockout' => bool, 'interfaces' => [keys the page listens on; empty = all]].
     */
    public static function moveGui(string $key, array $webgui): ?string
    {
        if (empty($webgui['antilockout']) || $key !== 'lan') {
            return Text::t('The LAN address was not changed: the router\'s page might not open on the new address, because OPNsense\'s anti-lockout rule does not cover this port (Firewall › Settings › Advanced). Nothing was changed.');
        }
        $on = $webgui['interfaces'] ?? [];
        if ($on !== [] && !in_array($key, $on, true)) {
            return Text::t('The LAN address was not changed: the router\'s page does not listen on the LAN (System › Settings › Administration, Listen Interfaces). Nothing was changed.');
        }
        return null;
    }

    /** a port that leads to the internet: the WAN, one with its own gateway, or one with a dynamic address */
    public static function internetPort(string $key, array $facts): bool
    {
        $if = $facts['interfaces'][$key] ?? [];
        return $key === 'wan' || ($if['gateway'] ?? '') !== ''
            || !in_array($if['type4'] ?? '', ['', 'none', 'staticv4'], true);
    }

    /**
     * The home port carries the LAN and every CalmWall VLAN: a physical port of the inside, never the
     * internet side, a VLAN or the interface of a CalmWall network.
     */
    public static function trunkProblem(string $trunk, array $facts, array $networks): ?string
    {
        $if = $facts['interfaces'][$trunk] ?? [];
        if (empty($if['if']) || empty($if['enable'])) {
            return Text::t('The home port (trunk interface "%s") does not exist or is disabled.', $trunk);
        }
        if (self::internetPort($trunk, $facts)) {
            return Text::t('The home port cannot be a port that leads to the internet.');
        }
        if (preg_match('/^(lan|opt\d+)$/', $trunk) !== 1) {
            return Text::t('The home port (trunk interface "%s") does not exist or is disabled.', $trunk);
        }
        $device = (string)$if['if'];
        if (str_contains($device, '_vlan') || str_starts_with($device, 'vlan') || str_contains($device, '.')
            || in_array($trunk, array_column($networks, 'interface'), true)) {
            return Text::t('The home port must be a physical port, not one of the networks.');
        }
        return null;
    }

    /** a new home port moves every VLAN: refused while the caller is connected through one of them */
    public static function trunkChange(string $from, string $to, array $networks, ?string $callerIp): ?string
    {
        if ($from === $to || $callerIp === null || !Ip4::isAddress($callerIp)) {
            return null;
        }
        foreach ($networks as $net) {
            $p = Ip4::parseCidr((string)($net['subnet'] ?? ''));
            if (($net['state'] ?? '') !== 'deleting' && $p !== null && Ip4::contains($p[0], $p[1], $callerIp)) {
                return Text::t('You are connected through network "%s" (%s). A new home port moves it to another port and would cut you off. Connect through the LAN first.',
                    (string)($net['name'] ?? ''), $callerIp);
            }
        }
        return null;
    }

    public static function forSave(string $uuid, array $net, array $networks, array $settings, array $facts,
        ?string $callerIp = null): array
    {
        $errors = self::lockoutOnSave($uuid, $net, $facts, $callerIp);
        $own = $networks[$uuid] ?? [];
        $ownIf = $own['interface'] ?? '';

        if (!empty($facts['pending_interfaces'])) {
            $errors['__global'] = Text::t(
                'OPNsense has unapplied interface changes. Apply or discard them in Interfaces: Assignments first.'
            );
        }

        $trunk = (string)($settings['trunk_interface'] ?? '');
        if (($p = self::trunkProblem($trunk, $facts, $networks)) !== null) {
            $errors['__global'] = $p;
        }

        // RAM guard: refuse the level (own or router-wide) whose lists do not fit this router
        $net = Filters::effective($net, $settings);
        if (($p = Filters::ramProblem((string)($net['dns_filter'] ?? ''), (int)($facts['ram_mb'] ?? 0),
            ($net['template'] ?? '') === 'kids')) !== null) {
            $errors['dns_filter'] = $p;
        }
        // the allowlist of the DNS filter: domain names only
        if (($p = Filters::listProblem((string)($net['dns_allow'] ?? ''), (string)($net['dns_block'] ?? ''))) !== null) {
            $errors['dns_allow'] = $p;
        }

        // name (display) and slug (interface description)
        $name = (string)($net['name'] ?? '');
        if (!Names::isValidName($name)) {
            $errors['name'] = Text::t(
                'Use 1 to 32 English letters, digits, spaces, "-", "_" or "/", starting with a letter.'
            );
        } else {
            foreach ($networks as $otherUuid => $other) {
                if ($otherUuid !== $uuid && Names::nameKey((string)($other['name'] ?? '')) === Names::nameKey($name)) {
                    $errors['name'] = Text::t('A network named "%s" already exists.', $other['name']);
                }
            }
            // a name equal to another OPNsense interface (LAN, WAN, ...) would show two networks with one name
            if (!isset($errors['name'])) {
                $owned = array_filter(array_map(fn($n) => (string)($n['interface'] ?? ''), $networks));
                foreach ($facts['interfaces'] ?? [] as $key => $if) {
                    if (in_array((string)$key, $owned, true)) {
                        continue;
                    }
                    $descr = (string)($if['descr'] ?? '');
                    if (Names::nameKey($name) === strtolower((string)$key) ||
                        ($descr !== '' && Names::nameKey($name) === strtolower($descr))) {
                        $errors['name'] = Text::t(
                            'A network called "%s" already exists in OPNsense. Choose another name.',
                            $descr !== '' ? $descr : strtoupper((string)$key)
                        );
                        break;
                    }
                }
            }
            if (!isset($errors['name']) && (Names::assignSlugs($networks, $facts)[$uuid] ?? '') === '') {
                $errors['name'] = Text::t('No free interface name is left for this network. Please choose another name.');
            }
        }

        if (($net['type'] ?? 'vlan') !== 'vlan') {
            $errors['type'] = Text::t('Only VLAN networks are supported in this version.');
        }
        if (($net['ipv6_mode'] ?? 'off') !== 'off') {
            $errors['ipv6_mode'] = Text::t('IPv6 is not supported in this version yet.');
        }

        // VLAN tag
        $tag = (int)($net['tag'] ?? 0);
        if ($tag < 2 || $tag > 4094) {
            $errors['tag'] = Text::t('The VLAN tag must be between 2 and 4094.');
        } else {
            foreach ($networks as $otherUuid => $other) {
                if ($otherUuid !== $uuid && (int)($other['tag'] ?? 0) === $tag) {
                    $errors['tag'] = Text::t('VLAN %d is already used by network "%s".', $tag, $other['name'] ?? '');
                }
            }
            $trunkDev = $facts['interfaces'][$trunk]['if'] ?? '';
            // leftover CalmWall devices are removed by the next apply before anything is created
            $orphans = Planner::orphanVlans($networks, $facts);
            foreach ($facts['vlans'] ?? [] as $vlanUuid => $vlan) {
                if (
                    !isset($errors['tag']) && $vlanUuid !== ($own['vlan_uuid'] ?? '') && !isset($orphans[$vlanUuid]) &&
                    $vlan['if'] === $trunkDev && (int)$vlan['tag'] === $tag
                ) {
                    $errors['tag'] = Text::t('VLAN %d already exists on the home port in OPNsense.', $tag);
                }
            }
        }

        // subnet and gateway
        $parsed = Ip4::parseCidr((string)($net['subnet'] ?? ''));
        if ($parsed === null) {
            $errors['subnet'] = Text::t('Enter a network address with prefix, for example 10.20.30.0/24 (prefix 8 to 30).');
            return $errors;
        }
        [$subnet, $prefix] = $parsed;
        $gateway = (string)($net['gateway'] ?? '');
        if (!Ip4::isAddress($gateway) || !Ip4::isHost($subnet, $prefix, $gateway)) {
            $errors['gateway'] = Text::t('The gateway must be an address inside %s/%d.', $subnet, $prefix);
        }
        foreach ($networks as $otherUuid => $other) {
            $o = Ip4::parseCidr((string)($other['subnet'] ?? ''));
            if ($otherUuid !== $uuid && $o !== null && Ip4::overlaps($subnet, $prefix, $o[0], $o[1])) {
                $errors['subnet'] = Text::t('This subnet overlaps with network "%s" (%s).', $other['name'] ?? '', $other['subnet']);
            }
        }
        if (!isset($errors['subnet'])) {
            foreach ($facts['interfaces'] ?? [] as $key => $if) {
                if ($key === $ownIf) {
                    continue;
                }
                foreach ($if['ipv4'] ?? [] as [$addr, $bits]) {
                    if (Ip4::overlaps($subnet, $prefix, $addr, (int)$bits)) {
                        $label = !empty($if['descr']) ? $if['descr'] : strtoupper($key);
                        $errors['subnet'] = Text::t(
                            'This subnet overlaps with interface %s (%s/%d).',
                            $label,
                            Ip4::network($addr, (int)$bits),
                            $bits
                        );
                        break 2;
                    }
                }
            }
        }
        if (!isset($errors['subnet'])) {
            foreach ($facts['reserved_subnets'] ?? [] as [$addr, $bits, $what]) {
                if (Ip4::overlaps($subnet, $prefix, $addr, (int)$bits)) {
                    $errors['subnet'] = Text::t('This subnet overlaps with %s (%s/%d).', $what, $addr, $bits);
                    break;
                }
            }
        }

        // DHCP
        if (!empty($net['dhcp_enabled'])) {
            $start = (string)($net['dhcp_start'] ?? '');
            $end = (string)($net['dhcp_end'] ?? '');
            if (!Ip4::isAddress($start) || !Ip4::isHost($subnet, $prefix, $start)) {
                $errors['dhcp_start'] = Text::t('The first DHCP address must be inside %s/%d.', $subnet, $prefix);
            }
            if (!Ip4::isAddress($end) || !Ip4::isHost($subnet, $prefix, $end)) {
                $errors['dhcp_end'] = Text::t('The last DHCP address must be inside %s/%d.', $subnet, $prefix);
            }
            if (!isset($errors['dhcp_start']) && !isset($errors['dhcp_end'])) {
                if (Ip4::toLong($start) > Ip4::toLong($end)) {
                    $errors['dhcp_end'] = Text::t('The last DHCP address must not be before the first one.');
                } elseif (
                    Ip4::isAddress($gateway) &&
                    Ip4::toLong($gateway) >= Ip4::toLong($start) && Ip4::toLong($gateway) <= Ip4::toLong($end)
                ) {
                    $errors['dhcp_start'] = Text::t('The DHCP range must not include the gateway %s.', $gateway);
                }
            }
            foreach (['dns1', 'dns2'] as $field) {
                $dns = (string)($net[$field] ?? '');
                if ($dns !== '' && !Ip4::isAddress($dns)) {
                    $errors[$field] = Text::t('Enter an IPv4 address, or leave it empty to use this router as DNS server.');
                }
            }
            if ((string)($net['dns1'] ?? '') === '' && (string)($net['dns2'] ?? '') !== '') {
                $errors['dns1'] = Text::t('Fill in DNS 1 first.');
            }
            $domain = (string)($net['search_domain'] ?? '');
            if ($domain !== '' && !self::isDomain($domain)) {
                $errors['search_domain'] = Text::t('Use a domain like "lan" or "home.example": letters, digits, "-" and dots.');
            }
            $lease = (int)($net['dhcp_lease'] ?? 0);
            if ($lease < self::MIN_LEASE || $lease > self::MAX_LEASE) {
                $errors['dhcp_lease'] = Text::t(
                    'The lease time must be between %d and %d seconds.',
                    self::MIN_LEASE,
                    self::MAX_LEASE
                );
            }
        }

        return $errors;
    }

    public static function isDomain(string $domain): bool
    {
        return strlen($domain) <= 253 &&
            preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/i', $domain) === 1;
    }

    /** refuse changes that would cut the caller's way to the admin page through this network */
    public static function lockoutOnSave(string $uuid, array $net, array $facts, ?string $callerIp): array
    {
        $key = (string)($net['interface'] ?? '');
        $iface = $key !== '' ? ($facts['interfaces'][$key] ?? null) : null;
        if ($callerIp === null || !Ip4::isAddress($callerIp) || $iface === null) {
            return [];
        }
        $inside = false;
        foreach ($iface['ipv4'] ?? [] as [$addr, $bits]) {
            if (Ip4::contains(Ip4::network($addr, (int)$bits), (int)$bits, $callerIp)) {
                $inside = true;
            }
        }
        if (!$inside) {
            return [];
        }
        $parsed = Ip4::parseCidr((string)($net['subnet'] ?? ''));
        $addressChange = $parsed === null || (string)($iface['ipaddr'] ?? '') !== (string)($net['gateway'] ?? '') ||
            (int)($iface['subnet'] ?? 0) !== $parsed[1];
        $vlan = $facts['vlans'][$net['vlan_uuid'] ?? ''] ?? null;
        $tagChange = $vlan !== null && (int)$vlan['tag'] !== (int)($net['tag'] ?? 0);
        // blocking the admin page now, while it is open (no CalmWall block rule in place yet)
        $current = $facts['fw_rules'][$facts['managed']["$uuid:admin"]['ref'] ?? ''] ?? null;
        $adminBlock = !empty($net['block_admin']) && ($current['action'] ?? '') !== 'block';
        if ($addressChange || $tagChange) {
            return ['__global' => Text::t(
                'You are connected through network "%s" (%s). Changing its addresses or VLAN tag would lock you out. Connect through another network first.',
                $net['name'] ?? '', $callerIp)];
        }
        if ($adminBlock) {
            return ['__global' => Text::t(
                'You are connected through network "%s" (%s). Blocking the router admin page there would lock you out. Connect through another network first.',
                $net['name'] ?? '', $callerIp)];
        }
        return [];
    }

    /**
     * @param string|null $callerIp address the current API request comes from
     */
    public static function forDelete(string $uuid, array $networks, array $settings, array $facts, ?string $callerIp): array
    {
        $errors = [];
        $net = $networks[$uuid] ?? [];
        $iface = (string)($net['interface'] ?? '');
        if (!empty($facts['pending_interfaces'])) {
            $errors['__global'] = Text::t(
                'OPNsense has unapplied interface changes. Apply or discard them in Interfaces: Assignments first.'
            );
        }
        $parsed = Ip4::parseCidr((string)($net['subnet'] ?? ''));
        if ($callerIp !== null && $parsed !== null && Ip4::isAddress($callerIp) && Ip4::contains($parsed[0], $parsed[1], $callerIp)) {
            $errors['__global'] = Text::t(
                'You are connected through network "%s" (%s). Deleting it would lock you out.',
                $net['name'] ?? '',
                $callerIp
            );
        }
        if ($iface !== '' && $iface === ($settings['trunk_interface'] ?? '')) {
            $errors['__global'] = Text::t('Network "%s" is the home port (trunk) and cannot be deleted.', $net['name'] ?? '');
        }
        $refs = $facts['foreign_rule_refs'][$iface] ?? [];
        if ($iface !== '' && !empty($refs)) {
            $errors['__global'] = Text::t(
                'Firewall rules not created by CalmWall use network "%s": %s. Remove them first.',
                $net['name'] ?? '',
                implode(', ', array_slice($refs, 0, 5))
            );
        }
        return $errors;
    }
}
