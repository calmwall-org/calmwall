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
    public const ALIAS_DNS_ALLOWED = 'calmwall_dns_allowed';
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
    /** all-ports exceptions as entries of one alias, right after the single exception rules */
    public const SEQ_ACCESS = 201;
    /** Force DNS: block DNS over TLS / QUIC (port 853) before the network's own rules */
    public const SEQ_DNS = 390;
    public const SEQ_OWN = 400;
    /** offset of each own rule inside the 400 block; scan and reach share 7, as only Offline has reach and it has no scan */
    private const OWN_ORDER = ['dns' => 0, 'ntp' => 1, 'ping' => 2, 'admin' => 3, 'closed' => 6, 'scan' => 7,
        'reach' => 7, 'internet' => 8];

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

        // what each source may not reach, and what its all-ports exceptions open: one alias each
        $netRef = fn(string $ref) => $ref === 'lan' ? "__{$lan}_network"
            : (str_starts_with($sources[$ref]['iface'], '@net:') ? $sources[$ref]['iface'] : '__' . $sources[$ref]['iface'] . '_network');
        $known = fn(string $ref) => $ref === 'lan' ? $lan !== '' : isset($live[$ref]);
        $nameOf = fn(string $ref) => $ref === 'lan' ? 'LAN' : (string)$live[$ref]['name'];
        $closed = [];
        $access = [];
        // the LAN's two rules come with the first CalmWall network (a stop alone needs only its own)
        $lanTemplate = $lan !== '' && $live !== [];
        foreach (array_merge(array_keys($live), $lanTemplate ? ['lan'] : []) as $from) {
            $access[$from] = [];
            if ($from !== 'lan' && !empty($live[$from]['block_to_other'])) {
                $closed[$from] = [self::ALIAS_PRIVATE];
                continue;
            }
            $trusted = $from === 'lan' || $sources[$from]['trusted'];
            $targets = array_values(array_filter(array_keys($live), fn($t) => $t !== $from
                && !empty($live[$t][$trusted ? 'block_from_trusted' : 'block_from_other'])));
            $closed[$from] = array_map($netRef, $targets);
        }
        foreach ($settings['exceptions'] ?? [] as $id => $e) {
            $from = (string)$e['from_network'];
            $to = (string)$e['to_network'];
            if (!empty($e['enabled']) && $known($from) && $known($to) && $from !== $to
                && (string)$e['service'] === 'all' && (string)$e['from_device'] === '') {
                $access[$from][(string)$id] = (string)$e['to_device'] !== '' ? (string)$e['to_device'] : $netRef($to);
            }
        }
        $who = fn(string $ref, string $device) => $device !== '' ? sprintf('%s (%s)', $nameOf($ref), $device) : $nameOf($ref);
        $aliasName = fn(string $ref, string $what) => $ref === 'lan' ? "calmwall_lan_$what" : 'calmwall_' . (int)($live[$ref]['tag'] ?? 0) . "_$what";
        $lines = self::entryLines($settings, $networks, $facts, $lan, $closed, $access);
        foreach ($closed as $from => $c) {
            $result['aliases']["alias:closed:$from"] = ['network' => $from === 'lan' ? null : $from, 'about' => $from === 'lan' ? [] : [$from],
                'lines' => $lines["closed:$from"],
                'fields' => ['enabled' => '1', 'name' => $aliasName($from, 'closed'), 'type' => 'network',
                    'content' => implode("\n", $c), 'expire' => '',
                    'description' => self::descr($nameOf($from), 'networks it may not reach')]];
        }
        foreach ($access as $from => $entries) {
            $result['aliases']["alias:access:$from"] = ['network' => $from === 'lan' ? null : $from, 'about' => $from === 'lan' ? [] : [$from],
                'lines' => $lines["access:$from"],
                'fields' => ['enabled' => '1', 'name' => $aliasName($from, 'access'), 'type' => 'network',
                    'content' => implode("\n", array_values(array_unique($entries))), 'expire' => '',
                    'description' => self::descr($nameOf($from), 'exceptions on all ports')]];
        }
        // the alias entries carry the sentences (lines), so the two rules need none
        $accessRule = function (string $from, string $iface) use ($aliasName, $nameOf): array {
            return self::rule($from === 'lan' ? null : $from, $from === 'lan' ? [] : [$from], '', [
                    'action' => 'pass', 'interface' => $iface, 'destination_net' => $aliasName($from, 'access'), 'ipprotocol' => 'inet',
                    'sequence' => (string)self::SEQ_ACCESS, 'description' => self::descr($nameOf($from), 'exceptions on all ports')]);
        };
        $closedRule = function (string $from, string $iface) use ($aliasName, $nameOf): array {
            // a table holds no link-local addresses, so IPv6 here never cuts link-local DNS to the router
            return self::rule($from === 'lan' ? null : $from, $from === 'lan' ? [] : [$from], '', [
                    'action' => 'block', 'interface' => $iface, 'destination_net' => $aliasName($from, 'closed'),
                    'sequence' => (string)(self::SEQ_OWN + self::OWN_ORDER['closed']),
                    'description' => self::descr($nameOf($from), 'block networks it may not reach')]);
        };
        if ($lanTemplate) {
            $lanUsed = true;
            $result['rules']['lan:access'] = $accessRule('lan', self::LAN_GROUP);
            $result['rules']['lan:closed'] = $closedRule('lan', self::LAN_GROUP);
        }

        $forceDns = [];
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

            // the network's own rules
            foreach (self::ownRules($uuid, $net, $src, $closedRule($uuid, $src)) as $key => $rule) {
                $result['rules']["$uuid:$key"] = $rule;
            }
            $result['rules']["$uuid:access"] = $accessRule($uuid, $src);

            // Force DNS: DNS over TLS / QUIC (853) is blocked here; plain DNS goes to the router (one NAT rule below)
            if (!empty($net['force_dns'])) {
                $forceDns[$uuid] = $net;
                $result['rules']["$uuid:dot"] = self::rule($uuid, [$uuid], Text::t('block encrypted DNS to other servers (DNS over TLS)'), [
                    'action' => 'block', 'interface' => $src, 'protocol' => 'TCP/UDP', 'destination_port' => '853',
                    'sequence' => (string)self::SEQ_DNS, 'description' => self::descr($name, 'Force DNS: block DNS over TLS'),
                ]);
            }
        }
        // Force DNS: plain DNS to anything but this router is answered by the router, one rule for all such networks
        if ($forceDns !== []) {
            $about = array_keys($forceDns);
            $result['aliases']['alias:dns_allowed'] = ['network' => null, 'about' => $about, 'fields' => [
                'enabled' => '1', 'name' => self::ALIAS_DNS_ALLOWED, 'type' => 'host',
                'content' => implode("\n", array_values(array_unique(array_filter(array_map(fn($n) => (string)($n['gateway'] ?? ''), $forceDns))))),
                'expire' => '', 'description' => Names::MARKER . ' this router\'s addresses (Force DNS)',
            ]];
            $result['nats']['dns_rdr'] = ['network' => null, 'about' => $about,
                'step' => Text::t('send DNS to other servers to this router instead'),
                'fields' => ['disabled' => '0', 'interface' => implode(',', array_map(fn($u) => $sources[$u]['iface'], $about)),
                    'ipprotocol' => 'inet', 'protocol' => 'tcp/udp', 'source_network' => 'any', 'source_not' => '0',
                    'destination_network' => self::ALIAS_DNS_ALLOWED, 'destination_not' => '1', 'destination_port' => '53',
                    'target' => '127.0.0.1', 'local_port' => '53', 'pass' => 'pass', 'descr' => Names::MARKER . ' Force DNS: DNS to this router']];
        }

        // exceptions with a port or from one device: a rule on the source interface, before the protection
        foreach ($settings['exceptions'] ?? [] as $id => $e) {
            $from = (string)$e['from_network'];
            $to = (string)$e['to_network'];
            if (empty($e['enabled']) || !$known($from) || !$known($to) || $from === $to || isset($access[$from][(string)$id])) {
                continue;
            }
            [$proto, $port, $alias] = Services::ruleParts($e);
            if ($alias !== null) {
                $result['aliases'][$alias[0]] = ['fields' => $alias[1]];
            }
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

    /**
     * each entry a closed or access alias has or wants, in the words of the rule it stands for:
     * ["closed:<from>" => [entry => ['key', 'network', 'about', 'step', 'what']], "access:<from>" => ...]
     */
    private static function entryLines(array $settings, array $networks, array $facts, string $lan, array $closed, array $access): array
    {
        $name = fn(string $ref) => $ref === 'lan' ? 'LAN' : (string)($networks[$ref]['name'] ?? $ref);
        $refs = $lan !== '' ? ["__{$lan}_network" => 'lan'] : [];
        foreach ($networks as $uuid => $n) {
            $refs["@net:$uuid"] = $uuid;
            if ((string)($n['interface'] ?? '') !== '') {
                $refs['__' . $n['interface'] . '_network'] = $uuid;
            }
        }
        // a device address belongs to the CalmWall network around it, else to the LAN
        $refOf = function (string $entry) use ($refs, $networks, $lan): ?string {
            if (isset($refs[$entry]) || !Ip4::isAddress($entry)) {
                return $refs[$entry] ?? null;
            }
            foreach ($networks as $uuid => $n) {
                $p = Ip4::parseCidr((string)($n['subnet'] ?? ''));
                if ($p !== null && Ip4::contains($p[0], $p[1], $entry)) {
                    return $uuid;
                }
            }
            return $lan !== '' ? 'lan' : null;
        };
        $about = fn(string ...$refs) => array_values(array_unique(array_filter($refs, fn($r) => $r !== 'lan')));
        $current = function (string $key) use ($facts): array {
            $ref = (string)($facts['managed'][$key]['ref'] ?? '');
            return array_filter(explode("\n", (string)($facts['fw_aliases'][$ref]['content'] ?? '')), fn($e) => $e !== '');
        };
        $out = [];
        foreach ($closed as $from => $entries) {
            $out["closed:$from"] = [];
            foreach (array_merge($entries, $current("alias:closed:$from")) as $entry) {
                $to = $refOf($entry);
                if ($entry === self::ALIAS_PRIVATE) {
                    $out["closed:$from"][$entry] = ['key' => "$from:other", 'network' => $about($from)[0] ?? null, 'about' => $about($from),
                        'step' => Text::t('block access to your other networks'), 'what' => self::descr($name($from), 'block other networks')];
                } elseif ($to !== null) {
                    $out["closed:$from"][$entry] = ['key' => "$to:protect:$from", 'network' => $about($to)[0] ?? null,
                        'about' => $about($to, $from), 'step' => Text::t('block %s from reaching %s', $name($from), $name($to)),
                        'what' => self::descr($name($from), sprintf('block %s', $name($to)))];
                }
            }
        }
        foreach ($access as $from => $byId) {
            $line = fn(string $key, string $to, string $device) => ['key' => $key, 'network' => $about($from, $to)[0] ?? null,
                'about' => $about($from, $to), 'step' => Text::t('allow %s to reach %s: %s', $name($from),
                    $device !== '' ? sprintf('%s (%s)', $name($to), $device) : $name($to), Services::shortName('all', [])),
                'what' => self::descr($name($from), sprintf('exception to %s (all)', $name($to)))];
            $out["access:$from"] = [];
            foreach ($current("alias:access:$from") as $entry) {
                $to = $refOf($entry);
                if ($to !== null) {
                    $out["access:$from"][$entry] = $line("exc:$from:$entry", $to, Ip4::isAddress($entry) ? $entry : '');
                }
            }
            foreach ($byId as $id => $entry) {
                $e = $settings['exceptions'][$id];
                $out["access:$from"][$entry] = $line("exc:$id", (string)$e['to_network'], (string)$e['to_device']);
            }
        }
        return $out;
    }

    private static function ownRules(string $uuid, array $net, string $src, array $closed): array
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
        $r['closed'] = $closed;
        if ($offline && empty($net['block_to_other'])) {
            $add('reach', Text::t('allow access to your other networks'), ['action' => 'pass',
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

    /** interface key of a network, or "@net:<uuid>" while it does not exist yet */
    public static function ifaceRef(string $uuid, array $net, array $facts): string
    {
        $key = (string)($net['interface'] ?? '');
        return $key !== '' && isset($facts['interfaces'][$key]) ? $key : '@net:' . $uuid;
    }

    /**
     * "@net:<uuid>" -> the network's interface key, also inside an interface list; in an alias's content
     * -> its interface network; left as it is while $iface has no key for it
     */
    public static function resolve(array $fields, callable $iface): array
    {
        foreach ($fields as $k => $v) {
            if (!str_contains((string)$v, '@net:')) {
                continue;
            }
            $sep = $k === 'content' ? "\n" : ',';
            $fields[$k] = implode($sep, array_map(function (string $part) use ($iface, $k): string {
                $key = str_starts_with($part, '@net:') ? $iface(substr($part, 5)) : '';
                return $key === '' ? $part : ($k === 'content' ? "__{$key}_network" : $key);
            }, explode($sep, (string)$v)));
        }
        return $fields;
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
