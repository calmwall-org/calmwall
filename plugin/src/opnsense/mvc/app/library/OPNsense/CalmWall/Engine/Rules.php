<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * the firewall rules CalmWall wants, from the networks' access levels and toggles; pure;
 * every rule has exactly one source interface, and its order comes from `sequence` only
 */
final class Rules
{
    /** state_message of networks waiting for their first rules */
    public const UPGRADE_NOTE = 'Firewall rules come with this update. Apply to turn them on.';
    public const LAN_GROUP = 'calmwall_lan';
    public const LAN_GROUP_DESCR = '[CalmWall] untagged LAN';
    public const ALIAS_PRIVATE = 'calmwall_private';
    public const ALIAS_SCANNERS = 'calmwall_scanners';
    /** "other networks": private, carrier-grade NAT, link-local, ULA */
    public const PRIVATE_NETS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10',
        '169.254.0.0/16', 'fc00::/7', 'fe80::/10'];
    /** scan protection: 300 new TCP connections in 10 s, blocked for 15 min */
    public const SCAN_CONNECTIONS = 300;
    public const SCAN_SECONDS = 10;
    public const SCAN_BLOCK_SECONDS = 900;

    /** sequence blocks per source interface */
    public const SEQ_STOP_SELF = 99;
    public const SEQ_STOP = 100;
    public const SEQ_PAUSE = 110;
    public const SEQ_SCANNERS = 150;
    /**
     * the router rules (DNS, time, ping, admin page) come before the exceptions: the router has an
     * address in every network, so an exception must neither open it nor carry its connections
     */
    public const SEQ_ROUTER = 190;
    public const SEQ_EXCEPTIONS = 200;
    public const SEQ_PROTECT = 300;
    /** Force DNS: block DNS over TLS / QUIC (port 853) before the network's own rules */
    public const SEQ_DNS = 390;
    public const SEQ_OWN = 400;
    /** offset of each own rule inside the 400 block */
    private const OWN_ORDER = ['dns' => 0, 'ntp' => 1, 'ping' => 2, 'admin' => 3, 'dns_server' => 4,
        'other' => 6, 'scan' => 7, 'internet' => 8];

    /** fields compared for "changed" and "drift" (same order everywhere) */
    public const RULE_FIELDS = ['enabled', 'action', 'quick', 'interface', 'direction', 'ipprotocol', 'protocol',
        'source_net', 'source_not', 'destination_net', 'destination_not', 'destination_port', 'sequence',
        'statetype', 'max-src-conn-rate', 'max-src-conn-rates', 'overload', 'description', 'log'];
    public const ALIAS_FIELDS = ['enabled', 'name', 'type', 'content', 'expire', 'description', 'updatefreq'];
    /** left out of the fingerprint while empty or off, so older objects keep theirs (no false drift) */
    private const OPTIONAL_FIELDS = ['log', 'updatefreq'];
    /**
     * destination NAT rule fields (Firewall\DNat), flattened: source_network = source.network and so on;
     * Force DNS: rdr pass of port 53 to anything but the allowed servers -> 127.0.0.1:53
     */
    public const NAT_FIELDS = ['disabled', 'interface', 'ipprotocol', 'protocol', 'source_network', 'source_not',
        'destination_network', 'destination_not', 'destination_port', 'target', 'local_port', 'pass', 'descr'];
    /** Dnsmasq host (DHCP reservation) fields */
    public const HOST_FIELDS = ['host', 'ip', 'hwaddr', 'descr'];

    public static function desired(array $settings, array $networks, array $facts): array
    {
        $live = [];
        foreach ($networks as $uuid => $net) {
            if (($net['state'] ?? '') !== 'deleting') {
                $live[$uuid] = $net;
            }
        }
        $result = ['groups' => [], 'aliases' => [], 'rules' => [], 'hosts' => [], 'nats' => []];
        $stop = !empty($settings['emergency_stop']);
        $lan = (string)($settings['trunk_interface'] ?? '');
        if ($lan !== '' && Preflight::internetPort($lan, $facts)) {
            $lan = ''; // the LAN rules (and the emergency stop's pass to the router) never go on the internet side
        }
        if (empty($live) && !($stop && $lan !== '')) {
            return $result;
        }
        $iface = fn(string $uuid) => self::ifaceRef($uuid, $live[$uuid], $facts);

        $result['aliases']['alias:private'] = ['fields' => [
            'enabled' => '1', 'name' => self::ALIAS_PRIVATE, 'type' => 'network',
            'content' => implode("\n", self::PRIVATE_NETS), 'expire' => '',
            'description' => Names::MARKER . ' private networks (other networks)',
        ]];
        $scan = array_filter($live, fn($n) => !empty($n['scan_protection']));
        if (!empty($scan)) {
            $result['aliases']['alias:scanners'] = ['fields' => [
                'enabled' => '1', 'name' => self::ALIAS_SCANNERS, 'type' => 'external', 'content' => '',
                'expire' => (string)self::SCAN_BLOCK_SECONDS,
                'description' => Names::MARKER . ' devices blocked by scan protection',
            ]];
        }

        // sources: every live network, plus the untagged LAN (Trusted by definition)
        $sources = [];
        foreach ($live as $uuid => $net) {
            $sources[$uuid] = ['iface' => $iface($uuid), 'trusted' => ($net['access_level'] ?? '') === 'trusted',
                'name' => (string)$net['name']];
        }
        $lanUsed = false;

        // emergency stop and pause block the internet only; the router, DHCP/DNS and the other
        // networks follow the normal rules
        $noInternet = ['action' => 'block', 'destination_net' => self::ALIAS_PRIVATE, 'destination_not' => '1'];
        if ($stop) {
            foreach ($live as $uuid => $net) {
                $result['rules']["$uuid:stop"] = self::rule($uuid, [$uuid], Text::t('emergency stop: block the internet'),
                    array_merge($noInternet, ['interface' => $sources[$uuid]['iface'], 'sequence' => (string)self::SEQ_STOP,
                        'description' => self::descr((string)$net['name'], 'emergency stop (no internet)')]));
            }
            if ($lan !== '') {
                $lanUsed = true;
                // the router stays reachable on all its LAN addresses (also a public IPv6 one)
                $result['rules']['lan:stop_self'] = self::rule(null, [], Text::t('emergency stop: keep the router reachable'),
                    ['action' => 'pass', 'interface' => self::LAN_GROUP, 'destination_net' => '(self)',
                        'sequence' => (string)self::SEQ_STOP_SELF, 'description' => self::descr('LAN', 'emergency stop: router stays reachable')]);
                $result['rules']['lan:stop'] = self::rule(null, [], Text::t('emergency stop: block the internet'),
                    array_merge($noInternet, ['interface' => self::LAN_GROUP, 'sequence' => (string)self::SEQ_STOP,
                        'description' => self::descr('LAN', 'emergency stop (no internet)')]));
            }
        }
        foreach ($live as $uuid => $net) {
            if (!empty($net['paused'])) {
                $result['rules']["$uuid:pause"] = self::rule($uuid, [$uuid], Text::t('pause the internet'),
                    array_merge($noInternet, ['interface' => $sources[$uuid]['iface'], 'sequence' => (string)self::SEQ_PAUSE,
                        'description' => self::descr((string)$net['name'], 'internet paused')]));
            }
        }

        foreach ($live as $uuid => $net) {
            $name = (string)$net['name'];
            $src = $sources[$uuid]['iface'];

            // block devices caught by scan protection
            if (!empty($net['scan_protection'])) {
                $result['rules']["$uuid:scanners"] = self::rule($uuid, [$uuid], Text::t('block devices that scan other devices'), [
                    'action' => 'block', 'interface' => $src, 'source_net' => self::ALIAS_SCANNERS,
                    'sequence' => (string)self::SEQ_SCANNERS, 'description' => self::descr($name, 'block scanning devices'),
                ]);
            }

            // protection: other sources must not reach this network; a source that blocks all
            // private ranges itself (Isolated, Offline) needs no rule per target
            $i = 0;
            $protectFrom = array_merge(array_keys($sources), $lan !== '' ? ['lan'] : []);
            foreach ($protectFrom as $from) {
                if ($from === $uuid || ($from !== 'lan' && !empty($live[$from]['block_to_other']))) {
                    continue; // never on its own network
                }
                $trusted = $from === 'lan' ? true : $sources[$from]['trusted'];
                $blocked = $trusted ? !empty($net['block_from_trusted']) : !empty($net['block_from_other']);
                if (!$blocked) {
                    continue;
                }
                $fromName = $from === 'lan' ? 'LAN' : $sources[$from]['name'];
                $fromIface = $from === 'lan' ? self::LAN_GROUP : $sources[$from]['iface'];
                $lanUsed = $lanUsed || $from === 'lan';
                $result['rules']["$uuid:protect:$from"] = self::rule($uuid, $from === 'lan' ? [$uuid] : [$uuid, $from],
                    Text::t('block %s from reaching %s', $fromName, $name), [
                        'action' => 'block', 'interface' => $fromIface, 'destination_net' => $src,
                        // the interface net of a v4-only network is v4 + fe80::/10 in IPv6; blocking
                        // fe80::/10 from LAN would cut link-local DNS/DHCPv6 to the router there
                        'ipprotocol' => ($net['ipv6_mode'] ?? 'off') === 'off' ? 'inet' : 'inet46',
                        'sequence' => (string)(self::SEQ_PROTECT + min(99, $i++)),
                        'description' => self::descr($fromName, sprintf('block %s', $name)),
                    ]);
            }

            // the network's own rules
            foreach (self::ownRules($uuid, $net, $src) as $key => $rule) {
                $result['rules']["$uuid:$key"] = $rule;
            }

            // Force DNS: plain DNS to any server but the allowed ones is
            // answered by this router; DNS over TLS / QUIC (853) is blocked
            if (!empty($net['force_dns'])) {
                $allowed = self::allowedDns($net);
                $result['aliases']["alias:dns:$uuid"] = ['fields' => [
                    'enabled' => '1', 'name' => self::dnsAlias($net), 'type' => 'host',
                    'content' => implode("\n", $allowed), 'expire' => '',
                    'description' => self::descr($name, 'DNS servers devices may use'),
                ]];
                $result['nats']["$uuid:dns_rdr"] = ['network' => $uuid, 'about' => [$uuid],
                    'step' => count($allowed) > 1
                        ? Text::t('send all other DNS to this router (devices may use %s, which you set)', implode(', ', array_slice($allowed, 1)))
                        : Text::t('send DNS to other servers to this router instead'),
                    'fields' => ['disabled' => '0', 'interface' => $src, 'ipprotocol' => 'inet', 'protocol' => 'tcp/udp',
                        'source_network' => $src, 'source_not' => '0', 'destination_network' => self::dnsAlias($net),
                        'destination_not' => '1', 'destination_port' => '53', 'target' => '127.0.0.1', 'local_port' => '53',
                        'pass' => 'pass', 'descr' => self::descr($name, 'Force DNS: DNS to this router')]];
                $result['rules']["$uuid:dot"] = self::rule($uuid, [$uuid], Text::t('block encrypted DNS to other servers (DNS over TLS)'), [
                    'action' => 'block', 'interface' => $src, 'protocol' => 'TCP/UDP', 'destination_port' => '853',
                    'sequence' => (string)self::SEQ_DNS, 'description' => self::descr($name, 'Force DNS: block DNS over TLS'),
                ]);
            }
        }

        // exceptions of the Firewall page: on the source interface, before the protection
        foreach ($settings['exceptions'] ?? [] as $id => $e) {
            $from = (string)$e['from_network'];
            $to = (string)$e['to_network'];
            $known = fn(string $ref) => $ref === 'lan' ? $lan !== '' : isset($live[$ref]);
            if (empty($e['enabled']) || !$known($from) || !$known($to) || $from === $to) {
                continue;
            }
            [$proto, $port, $alias] = Services::ruleParts($e);
            if ($alias !== null) {
                $result['aliases'][$alias[0]] = ['fields' => $alias[1]];
            }
            $nameOf = fn(string $ref) => $ref === 'lan' ? 'LAN' : (string)$live[$ref]['name'];
            $who = fn(string $ref, string $device) => $device !== '' ? sprintf('%s (%s)', $nameOf($ref), $device) : $nameOf($ref);
            $lanUsed = $lanUsed || $from === 'lan';
            $about = array_values(array_filter([$from, $to], fn($r) => $r !== 'lan'));
            $result['rules']["exc:$id"] = self::rule($about[0] ?? null, $about,
                Text::t('allow %s to reach %s: %s', $who($from, (string)$e['from_device']), $who($to, (string)$e['to_device']),
                    Services::shortName((string)$e['service'], $e)), [
                    'action' => 'pass', 'interface' => $from === 'lan' ? self::LAN_GROUP : $sources[$from]['iface'],
                    'source_net' => (string)$e['from_device'] !== '' ? (string)$e['from_device'] : 'any',
                    'destination_net' => (string)$e['to_device'] !== '' ? (string)$e['to_device']
                        : ($to === 'lan' ? $lan : $sources[$to]['iface']),
                    'protocol' => $proto, 'destination_port' => $port, 'ipprotocol' => 'inet',
                    'sequence' => (string)self::SEQ_EXCEPTIONS,
                    'description' => self::descr($nameOf($from), sprintf('exception to %s (%s)', $nameOf($to), (string)$e['service'])),
                ]);
        }

        // DHCP reservations (devices in exceptions keep their address)
        foreach ($settings['reservations'] ?? [] as $id => $res) {
            $net = (string)$res['network'];
            if ($net !== 'lan' && !isset($live[$net])) {
                continue;
            }
            $label = DeviceName::stored((string)$res['name']) ?: (string)$res['ip']; // also names stored before the cleaning
            $host = trim(preg_replace('/[^a-z0-9-]+/', '-', strtolower($label)), '-');
            $result['hosts']["host:$id"] = ['network' => $net === 'lan' ? null : $net, 'about' => $net === 'lan' ? [] : [$net],
                'step' => Text::t('keep the address %s for %s', $res['ip'], $label),
                'fields' => ['host' => $host !== '' && !ctype_digit($host[0]) ? substr($host, 0, 63) : 'device-' . str_replace('.', '-', $res['ip']),
                    'ip' => (string)$res['ip'], 'hwaddr' => strtolower((string)$res['mac']),
                    'descr' => Names::MARKER . ' reservation ' . $label]];
        }

        // threat lists: every network and the LAN; the DoH list with Force DNS
        if (array_key_exists('threat_lists_off', $settings)) {
            $threatSources = [];
            foreach ($live as $uuid => $net) {
                $threatSources[$uuid] = ['iface' => $sources[$uuid]['iface'], 'name' => (string)$net['name'], 'owner' => $uuid, 'net' => $net];
            }
            if ($lan !== '') {
                $threatSources['lan'] = ['iface' => self::LAN_GROUP, 'name' => 'LAN', 'owner' => null, 'net' => null];
            }
            $threats = Threats::desired($settings, $threatSources,
                fn(?string $owner, array $about, string $step, array $fields) => self::rule($owner, $about, $step, $fields));
            $result['aliases'] += $threats['aliases'];
            $result['rules'] += $threats['rules'];
            $lanUsed = $lanUsed || ($lan !== '' && isset($threats['rules']['threats']));
        }

        if ($lanUsed) {
            $result['groups']['group:lan'] = ['ifname' => self::LAN_GROUP, 'members' => [$lan],
                'descr' => self::LAN_GROUP_DESCR];
        }
        return $result;
    }

    private static function ownRules(string $uuid, array $net, string $src): array
    {
        $name = (string)$net['name'];
        $offline = ($net['access_level'] ?? '') === 'offline';
        $r = [];
        // a fixed sequence per role: switching one rule off never renumbers the others
        $add = function (string $key, string $step, array $fields) use (&$r, $uuid, $src) {
            $base = in_array($key, ['dns', 'ntp', 'ping', 'admin'], true) ? self::SEQ_ROUTER : self::SEQ_OWN;
            $r[$key] = self::rule($uuid, [$uuid], $step, array_merge(['interface' => $src,
                'sequence' => (string)($base + self::OWN_ORDER[preg_replace('/_\d+$/', '', $key)]
                    + (preg_match('/_(\d+)$/', $key, $m) ? (int)$m[1] : 0))], $fields));
        };

        $add('dns', Text::t('allow DNS and time from the router'), ['action' => 'pass', 'protocol' => 'TCP/UDP',
            'destination_net' => '(self)', 'destination_port' => '53', 'description' => self::descr($name, 'DNS to the router')]);
        $add('ntp', Text::t('allow DNS and time from the router'), ['action' => 'pass', 'protocol' => 'UDP',
            'destination_net' => '(self)', 'destination_port' => '123', 'description' => self::descr($name, 'time (NTP) from the router')]);
        if (!empty($net['block_ping'])) {
            // where the admin page is blocked, the admin block right after it blocks ping too
            if (empty($net['block_admin'])) {
                $add('ping', Text::t('block ping to the router'), ['action' => 'block', 'protocol' => 'ICMP',
                    'ipprotocol' => 'inet', 'destination_net' => '(self)', 'description' => self::descr($name, 'block ping to the router')]);
            }
        } else {
            $add('ping', Text::t('allow ping to the router'), ['action' => 'pass', 'protocol' => 'ICMP',
                'ipprotocol' => 'inet', 'destination_net' => '(self)', 'description' => self::descr($name, 'ping to the router')]);
        }
        // explicit either way: the router's address in this network is a private address, so
        // without a pass here "block other networks" would also close the admin page
        if (!empty($net['block_admin'])) {
            $add('admin', Text::t('block the router admin page'), ['action' => 'block', 'destination_net' => '(self)',
                'description' => self::descr($name, 'block the router (admin page)')]);
        } else {
            $add('admin', Text::t('allow the router admin page'), ['action' => 'pass', 'destination_net' => '(self)',
                'description' => self::descr($name, 'router (admin page)')]);
        }
        $blockOther = !empty($net['block_to_other']);
        if ($blockOther || $offline) {
            // own DNS servers inside other networks (e.g. a Pi-hole) stay reachable
            foreach (array_values(array_unique(array_filter([(string)($net['dns1'] ?? ''), (string)($net['dns2'] ?? '')]))) as $i => $server) {
                if (self::isPrivate($server)) {
                    $add("dns_server_$i", Text::t('allow the DNS server %s', $server), ['action' => 'pass',
                        'protocol' => 'TCP/UDP', 'destination_net' => $server, 'destination_port' => '53',
                        'ipprotocol' => 'inet', 'description' => self::descr($name, "DNS server $server")]);
                }
            }
        }
        if ($blockOther) {
            $add('other', Text::t('block access to your other networks'), ['action' => 'block',
                'destination_net' => self::ALIAS_PRIVATE, 'description' => self::descr($name, 'block other networks')]);
        } elseif ($offline) {
            $add('other', Text::t('allow access to your other networks'), ['action' => 'pass',
                'destination_net' => self::ALIAS_PRIVATE, 'description' => self::descr($name, 'other networks')]);
        }
        if ($offline) {
            $add('internet', Text::t('no internet'), ['action' => 'block',
                'description' => self::descr($name, 'no internet')]);
            return $r;
        }
        if (!empty($net['scan_protection'])) {
            $add('scan', Text::t('turn on scan protection'), ['action' => 'pass', 'protocol' => 'TCP',
                'statetype' => 'keep', 'max-src-conn-rate' => (string)self::SCAN_CONNECTIONS,
                'max-src-conn-rates' => (string)self::SCAN_SECONDS, 'overload' => '@alias:scanners',
                'description' => self::descr($name, 'internet (TCP, scan protection)')]);
        }
        $add('internet', Text::t('allow internet'), ['action' => 'pass',
            'description' => self::descr($name, 'internet')]);
        return $r;
    }

    private static function rule(?string $owner, array $about, string $step, array $fields): array
    {
        $defaults = ['enabled' => '1', 'action' => 'pass', 'quick' => '1', 'direction' => 'in',
            'ipprotocol' => 'inet46', 'protocol' => 'any', 'source_net' => 'any', 'source_not' => '0',
            'destination_net' => 'any', 'destination_not' => '0', 'destination_port' => '', 'statetype' => 'keep',
            'max-src-conn-rate' => '', 'max-src-conn-rates' => '', 'overload' => '', 'log' => '0'];
        $fields = array_merge($defaults, $fields);
        $ordered = [];
        foreach (self::RULE_FIELDS as $f) {
            $ordered[$f] = (string)($fields[$f] ?? '');
        }
        return ['network' => $owner, 'about' => $about, 'step' => $step, 'fields' => $ordered];
    }

    /** the DNS servers a Force DNS network may use: this router, plus the servers the user set */
    public static function allowedDns(array $net): array
    {
        $servers = [(string)($net['gateway'] ?? '')];
        foreach ([(string)($net['dns1'] ?? ''), (string)($net['dns2'] ?? '')] as $ip) {
            if (Ip4::isAddress($ip)) {
                $servers[] = $ip;
            }
        }
        return array_values(array_unique(array_filter($servers)));
    }

    public static function dnsAlias(array $net): string
    {
        return 'calmwall_dns_' . (int)($net['tag'] ?? 0);
    }

    /** interface key of a network, or "@net:<uuid>" while it does not exist yet */
    public static function ifaceRef(string $uuid, array $net, array $facts): string
    {
        $key = (string)($net['interface'] ?? '');
        return $key !== '' && isset($facts['interfaces'][$key]) ? $key : '@net:' . $uuid;
    }

    public static function descr(string $network, string $what): string
    {
        return sprintf('%s %s: %s', Names::MARKER, $network, $what);
    }

    public static function isPrivate(string $ip): bool
    {
        if (!Ip4::isAddress($ip)) {
            return false;
        }
        foreach (self::PRIVATE_NETS as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            if (Ip4::isAddress($net) && Ip4::contains($net, (int)$bits, $ip)) {
                return true;
            }
        }
        return false;
    }

    /** fingerprint of rule or alias fields (order-independent for multi-value fields) */
    public static function fingerprint(array $fields, array $names): string
    {
        $norm = [];
        foreach ($names as $f) {
            $v = (string)($fields[$f] ?? '');
            if (in_array($f, self::OPTIONAL_FIELDS, true) && ($v === '' || $v === '0')) {
                continue;
            }
            if ($f === 'interface' || $f === 'content') {
                $parts = preg_split('/[,\n]/', $v, -1, PREG_SPLIT_NO_EMPTY);
                sort($parts);
                $v = implode(',', $parts);
            }
            $norm[$f] = $v;
        }
        return substr(hash('sha256', json_encode($norm)), 0, 16);
    }

    /** for Health, field by field: [['field', 'calmwall' => wanted, 'now' => in OPNsense]], normalised like fingerprint() */
    public static function changes(array $want, ?array $actual, array $names): array
    {
        if ($actual === null) {
            return [];
        }
        $out = [];
        foreach ($names as $f) {
            if (!array_key_exists($f, $want) || self::fingerprint($want, [$f]) === self::fingerprint($actual, [$f])) {
                continue;
            }
            $out[] = ['field' => $f, 'calmwall' => (string)$want[$f], 'now' => (string)($actual[$f] ?? '')];
        }
        return $out;
    }

    /**
     * scan protection over every network the Overview shows, the LAN included (it has none), named:
     * "Scan protection on in Guests, Smart home; off in LAN"
     */
    public static function scanLine(array $live): string
    {
        $on = [];
        $off = [Text::t('LAN')];
        foreach ($live as $n) {
            if (empty($n['scan_protection'])) {
                $off[] = (string)$n['name'];
            } else {
                $on[] = (string)$n['name'];
            }
        }
        return $on === [] ? Text::t('Scan protection off')
            : Text::t('Scan protection on in %s; off in %s', implode(', ', $on), implode(', ', $off));
    }
}
