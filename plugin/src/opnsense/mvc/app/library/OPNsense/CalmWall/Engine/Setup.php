<?php

/*
 * Copyright (C) 2026 calmwall-org. All rights reserved.
 */

namespace OPNsense\CalmWall\Engine;

/**
 * The setup wizard: the answers become one desired state, applied by the same Planner, Preflight,
 * Executor and confirm window as every change. Pure: the adapter passes the facts in.
 */
final class Setup
{
    /** the networks the wizard offers, in its order (Home = the untagged LAN, always) */
    public const OFFER = ['guests', 'iot', 'kids'];
    /** Simple names -> DNS filter levels (ads off = protection only) */
    public const ADS = ['off' => 'malware', 'light' => 'light', 'recommended' => 'balanced', 'strict' => 'strict'];
    /** Simple names -> Active Protection levels, always Block */
    public const IDS = ['off' => 0, 'basic' => 1, 'recommended' => 3, 'maximum' => 5];
    public const GATEWAY_MONITOR = '1.1.1.1';
    /** second octets never suggested for 10.X: common in homes, VPNs and providers */
    private const AVOID_X = [0, 1, 10, 168, 254];

    /** the Simple Active Protection step suggested for this router (Hardware::recommend) */
    public static function idsSuggestion(array $recommend): string
    {
        return ($recommend['mode'] ?? '') === 'block' && (int)($recommend['level'] ?? 0) >= 3 ? 'recommended' : 'basic';
    }

    /** 10.X.0.0/16 overlaps one of $used ([[addr, bits]]: the WAN, the LAN, other networks)? */
    public static function baseClashes(string $base, array $used): bool
    {
        if (!AddressPlan::isValidBase($base)) {
            return true;
        }
        foreach ($used as [$addr, $bits]) {
            if (Ip4::overlaps("$base.0.0", 16, (string)$addr, (int)$bits)) {
                return true;
            }
        }
        return false;
    }

    /** a random "10.X" that clashes with nothing in $used */
    public static function suggestBase(array $used, ?callable $random = null): string
    {
        $random ??= fn(int $min, int $max) => random_int($min, $max);
        $choices = array_values(array_filter(range(2, 254), fn($x) => !in_array($x, self::AVOID_X, true)
            && !self::baseClashes("10.$x", $used)));
        return $choices === [] ? '10.20' : '10.' . $choices[$random(0, count($choices) - 1)];
    }

    /** the person's own number for 10.X (2 to 254, e.g. their house number) */
    public static function baseFromNumber(string $x): ?string
    {
        return preg_match('/^\d{1,3}$/', $x) === 1 && (int)$x >= 2 && (int)$x <= 254 ? '10.' . (int)$x : null;
    }

    /**
     * The answers worth keeping for another try (a rollback brings the router back to before the
     * wizard): only the known keys and values, so the kept copy never holds anything else.
     */
    public static function keep(array $answers): array
    {
        $word = fn($k, array $ok, string $default) => in_array($answers[$k] ?? null, $ok, true) ? $answers[$k] : $default;
        $base = trim((string)($answers['address_base'] ?? ''));
        $trunk = (string)($answers['trunk'] ?? '');
        return [
            'vlans' => in_array($answers['vlans'] ?? false, [true, 1, '1', 'true'], true),
            'networks' => array_values(array_intersect(self::OFFER, (array)($answers['networks'] ?? []))),
            'address_base' => AddressPlan::isValidBase($base) ? $base : '',
            'lan' => $word('lan', ['plan', 'keep'], 'plan'),
            'ads' => $word('ads', array_keys(self::ADS), 'recommended'),
            'ids' => $word('ids', array_keys(self::IDS), 'recommended'),
            'gateway_monitor' => in_array($answers['gateway_monitor'] ?? false, [true, 1, '1', 'true'], true),
            'ui_mode' => $word('ui_mode', ['simple', 'advanced'], 'simple'),
            'trunk' => preg_match('/^(lan|opt\d+)$/', $trunk) === 1 ? $trunk : '',
        ];
    }

    /**
     * A fresh install's LAN joins the address plan unless kept; an existing install never moves.
     * Returns null or {from, to (address/bits), gateway, reason: plan|conflict}.
     */
    public static function lanMove(bool $fresh, string $choice, ?string $lanSubnet, array $wanSubnets, string $base): ?array
    {
        $lan = $lanSubnet !== null ? Ip4::parseCidr($lanSubnet) : null;
        if (!$fresh || $lan === null || !AddressPlan::isValidBase($base)) {
            return null;
        }
        $to = "$base.1.0/24";
        $conflict = false;
        foreach ($wanSubnets as [$addr, $bits]) {
            $conflict = $conflict || Ip4::overlaps($lan[0], $lan[1], (string)$addr, (int)$bits);
        }
        if ($lanSubnet === $to || (!$conflict && $choice === 'keep')) {
            return null;
        }
        return ['from' => $lanSubnet, 'to' => "$base.1.1/24", 'subnet' => $to, 'gateway' => "$base.1.1",
            'reason' => $conflict ? 'conflict' : 'plan'];
    }

    /** "Home 10.57.1.1 · Guests 10.57.20.1 · …" (the third number = the network's number, LAN = 1) */
    public static function planLine(string $base, ?string $lanKept, array $templates): string
    {
        $parts = [Text::t('Home %s', $lanKept ?? "$base.1.1")];
        foreach ($templates as $t) {
            $parts[] = sprintf('%s %s.%d.1', Templates::networkName($t), $base, AddressPlan::TEMPLATE_TAGS[$t] ?? 0);
        }
        return implode(' · ', $parts);
    }

    /**
     * The LAN (Home) keeps its subnet unless it collides with the internet side
     * or with the address plan; then it moves to <base>.1.0/24. Returns null or the reason.
     */
    public static function lanConflict(?string $lanSubnet, array $wanSubnets, string $base, array $newSubnets): ?string
    {
        $lan = $lanSubnet !== null ? Ip4::parseCidr($lanSubnet) : null;
        if ($lan === null) {
            return null;
        }
        foreach ($wanSubnets as [$addr, $bits]) {
            if (Ip4::overlaps($lan[0], $lan[1], (string)$addr, (int)$bits)) {
                return Text::t('Your home network uses the same addresses as the internet side (%s): it gets new addresses.', $lanSubnet);
            }
        }
        foreach ($newSubnets as $subnet) {
            $s = Ip4::parseCidr($subnet);
            if ($s !== null && Ip4::overlaps($lan[0], $lan[1], $s[0], $s[1])) {
                return Text::t('Your home network (%s) overlaps the new networks: it gets new addresses.', $lanSubnet);
            }
        }
        return null;
    }

    /**
     * An existing template is not created again, so running the setup again gives an empty plan.
     * Returns {settings: [field => value], networks: [[fields]], card: [[name, tag, example]], problems: []}
     */
    public static function desired(array $answers, array $networks, array $usedSubnets): array
    {
        $problems = [];
        $base = trim((string)($answers['address_base'] ?? ''));
        if (!AddressPlan::isValidBase($base)) {
            $problems[] = Text::t('Choose an address plan like 10.20.');
        }
        $ads = (string)($answers['ads'] ?? 'recommended');
        $ids = (string)($answers['ids'] ?? 'recommended');
        if (!isset(self::ADS[$ads]) || !isset(self::IDS[$ids])) {
            $problems[] = Text::t('Choose how CalmWall protects you.');
        }
        $settings = [
            'address_base' => $base,
            'dns_filter' => self::ADS[$ads] ?? 'balanced',
            'ids_enabled' => (self::IDS[$ids] ?? 3) > 0,
            'ids_off_ack' => (self::IDS[$ids] ?? 3) === 0,
            'ui_mode' => ($answers['ui_mode'] ?? 'simple') === 'advanced' ? 'advanced' : 'simple',
            'lan_ipv6_off' => true,
        ];
        if (($ids = self::IDS[$ids] ?? 3) > 0) {
            $settings += ['ids_level' => $ids, 'ids_mode' => 'block', 'ids_where' => 'home'];
        }
        $trunk = (string)($answers['trunk'] ?? '');
        if ($trunk !== '') {
            if (preg_match('/^(lan|opt\d+)$/', $trunk) !== 1) {
                $problems[] = Text::t('Choose the home port.');
            } else {
                $settings['trunk_interface'] = $trunk;
            }
        }
        if (!empty($answers['gateway_monitor'])) {
            $settings['gateway_monitor_ip'] = self::GATEWAY_MONITOR; // on in the wizard
        }

        $have = array_map(fn($n) => (string)($n['template'] ?? ''), array_filter($networks, fn($n) => ($n['state'] ?? '') !== 'deleting'));
        $tags = array_map(fn($n) => (int)($n['tag'] ?? 0), $networks);
        $subnets = $usedSubnets;
        foreach ($networks as $n) {
            if (($p = Ip4::parseCidr((string)($n['subnet'] ?? ''))) !== null) {
                $subnets[] = $p;
            }
        }
        $wanted = !empty($answers['vlans']) ? array_values(array_intersect(self::OFFER, (array)($answers['networks'] ?? []))) : [];
        $new = [];
        $card = [[Text::t('Home'), Text::t('none'), Text::t('Your main Wi-Fi and cables, as they are now')]];
        foreach ($wanted as $template) {
            if (in_array($template, $have, true)) {
                continue;
            }
            $s = $problems === [] ? AddressPlan::suggestForTemplate($base, $template, $tags, $subnets) : ['tag' => null];
            if ($s['tag'] === null || $s['subnet'] === null) {
                $problems[] = Text::t('No free number (VLAN) for %s.', Templates::name($template));
                continue;
            }
            $tags[] = $s['tag'];
            $subnets[] = Ip4::parseCidr($s['subnet']);
            $net = ['name' => Templates::networkName($template), 'template' => $template, 'tag' => (string)$s['tag'],
                'subnet' => $s['subnet'], 'gateway' => $s['gateway'], 'dhcp_enabled' => true,
                'dhcp_start' => $s['dhcp_start'], 'dhcp_end' => $s['dhcp_end'], 'dhcp_lease' => (string)$s['dhcp_lease']]
                + Templates::defaults($template);
            $new[] = $net;
            $card[] = [$net['name'], (string)$s['tag'], self::example($template, (int)$s['tag'])];
        }
        return ['settings' => $settings, 'networks' => $new, 'card' => $card, 'problems' => $problems];
    }

    /**
     * A port the person can choose: a physical Ethernet port ($ether: `ifconfig -l ether`), never a
     * VLAN, bridge, lagg, tunnel or the loopback.
     */
    public static function isPort(string $device, array $ether): bool
    {
        return in_array($device, $ether, true) && !str_contains($device, '_vlan')
            && preg_match('/^(lo|vlan|bridge|lagg|tap|tun|wg|gif|gre|ovpn|enc|pflog|pfsync|ipsec)\d/', $device) !== 1;
    }

    /** the printable card of networks that exist (the wizard's last screen, opened at the new address) */
    public static function card(array $networks): array
    {
        $card = [[Text::t('Home'), Text::t('none'), Text::t('Your main Wi-Fi and cables, as they are now')]];
        foreach ($networks as $n) {
            if (in_array($n['template'] ?? '', self::OFFER, true) && (int)($n['tag'] ?? 0) > 0) {
                $card[] = [(string)$n['name'], (string)$n['tag'], self::example((string)$n['template'], (int)$n['tag'])];
            }
        }
        return $card;
    }

    /** the printable card's example column */
    public static function example(string $template, int $tag): string
    {
        return match ($template) {
            'guests' => Text::t('New Wi-Fi name "Home-Guests" → %d', $tag),
            'iot' => Text::t('Wi-Fi "Home-Smart" → %d, or the switch port your TV is plugged into', $tag),
            'kids' => Text::t('Wi-Fi "Home-Kids" → %d', $tag),
            default => Text::t('Wi-Fi or switch port → %d', $tag),
        };
    }

    /** "What will be done", in the words of the wizard (the technical plan is behind "details") */
    public static function steps(array $desired, array $current): array
    {
        $steps = [Text::t('Save a backup of your current router settings')];
        foreach ($desired['networks'] as $n) {
            $steps[] = Text::t('Create the network %s (number %s, addresses %s)', $n['name'], $n['tag'], $n['subnet']);
        }
        $s = $desired['settings'];
        if (($current['dns_filter'] ?? '') !== $s['dns_filter']) {
            $steps[] = $s['dns_filter'] === 'malware'
                ? Text::t('Block dangerous and fake sites in all networks (ad blocking off)')
                : Text::t('Block ads and trackers: %s, in all networks', self::adsName($s['dns_filter']));
        }
        if (!empty($s['ids_enabled'])) {
            if (empty($current['ids_enabled']) || (int)($current['ids_level'] ?? 0) !== $s['ids_level'] || ($current['ids_mode'] ?? '') !== 'block') {
                $steps[] = Text::t('Turn on Active Protection: %s', self::idsName((int)$s['ids_level']));
            }
        } elseif (!empty($current['ids_enabled'])) {
            $steps[] = Text::t('Turn off Active Protection');
        }
        if (isset($desired['dns'])) {
            $steps[] = Text::t('DNS: %s', $desired['dns']);
        }
        if (isset($s['gateway_monitor_ip']) && ($current['gateway_monitor_ip'] ?? '') !== $s['gateway_monitor_ip']) {
            $steps[] = Text::t('Measure the connection quality (a small ping to %s every 5 seconds)', $s['gateway_monitor_ip']);
        }
        if (!empty($s['lan_ipv6_off']) && empty($current['lan_ipv6_off'])) {
            $steps[] = Text::t('IPv6 is off on Home in this version; devices use IPv4.');
        }
        if (!empty($desired['lan'])) {
            $l = $desired['lan'];
            $steps[] = Text::t('Last: Home moves to %s.x — the router becomes %s and your computer gets a new address', preg_replace('/\.\d+\/\d+$/', '', $l['to']), $l['gateway']);
        }
        return $steps;
    }

    public static function adsName(string $level): string
    {
        return match ($level) {
            'light' => Text::t('Light'),
            'balanced' => Text::t('Recommended'),
            'strict' => Text::t('Strict'),
            default => Text::t('Off'),
        };
    }

    public static function idsName(int $level): string
    {
        return match (true) {
            $level <= 0 => Text::t('Off'),
            $level <= 2 => Text::t('Basic'),
            $level <= 3 => Text::t('Recommended'),
            default => Text::t('Maximum'),
        };
    }
}
