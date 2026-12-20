<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * turns the desired CalmWall state into ordered actions on OPNsense objects; pure: the Executor runs them;
 * values starting with "@" are resolved at execution time, because new objects get their ids only then
 */
final class Planner
{
    /** changes that cannot cut access to the router (filter and threat lists, update time) skip the confirm window */
    public static function instant(array $actions): bool
    {
        $any = false;
        foreach ($actions as $a) {
            $op = (string)($a['op'] ?? '');
            $key = (string)($a['key'] ?? '');
            if (in_array($op, ['fw.apply', 'network.state'], true)) {
                continue;
            }
            $safe = str_starts_with($op, 'fw.dnsbl_') || $op === 'dns.dnsbl_apply' || $key === 'ids:cron'
                || (str_starts_with($op, 'fw.alias_') && preg_match('/^alias:(threats?(:|$)|doh_)/', $key) === 1)
                || (str_starts_with($op, 'fw.rule_') && preg_match('/(^|:)(threats|doh|doh_exempt)$/', $key) === 1);
            if (!$safe) {
                return false;
            }
            $any = true;
        }
        return $any;
    }

    public static function plan(array $settings, array $networks, array $facts, ?string $callerIp = null,
        bool $repair = false): array
    {
        $actions = [];
        $stateActions = [];
        $drift = [];
        $errors = [];
        $linked = $networks;
        $networks = self::ownInterfaces($networks, $facts);
        // a network that lost its interface keeps its rules until it gets an interface of its own again
        $lost = array_keys(array_filter($networks, fn($n, $uuid) => ($n['state'] ?? '') === 'applied'
            && ($n['interface'] ?? '') !== ($linked[$uuid]['interface'] ?? ''), ARRAY_FILTER_USE_BOTH));

        // deletes first: they free tags and subnets for the others
        uksort($networks, function ($a, $b) use ($networks) {
            $da = ($networks[$a]['state'] ?? '') === 'deleting' ? 0 : 1;
            $db = ($networks[$b]['state'] ?? '') === 'deleting' ? 0 : 1;
            return $da <=> $db ?: strcmp((string)($networks[$a]['name'] ?? ''), (string)($networks[$b]['name'] ?? '')) ?: strcmp($a, $b);
        });

        $slugs = Names::assignSlugs($networks, $facts);
        foreach ($networks as $uuid => $net) {
            if (($net['state'] ?? '') === 'deleting') {
                $err = Preflight::forDelete($uuid, $networks, $settings, $facts, $callerIp);
                $err += self::dnsmasqDeleteCheck($net, $facts);
                if (!empty($err)) {
                    $errors[$uuid] = $err;
                    continue;
                }
                $actions = array_merge($actions, self::planDelete($uuid, $net, $facts));
                continue;
            }
            $err = Preflight::forSave($uuid, $net, $networks, $settings, $facts, $callerIp);
            if (!empty($err)) {
                $errors[$uuid] = $err;
                continue;
            }
            $netActions = self::planSave($uuid, $net, $settings, $facts, $slugs[$uuid] ?? '');
            if (($net['state'] ?? '') === 'applied') {
                // changed outside CalmWall: only reported; Repair puts it back
                if (!empty($netActions)) {
                    $drift[$uuid] = $netActions;
                    if ($repair) {
                        $actions = array_merge($actions, $netActions);
                    }
                }
                continue;
            }
            $actions = array_merge($actions, $netActions);
            // after the firewall rules: a network is "applied" only with its rules in place
            $stateActions[] = ['op' => 'network.state', 'network' => $uuid, 'state' => 'applied'];
        }

        [$orphansFirst, $orphansLast] = self::planOrphans($settings, $networks, $facts, $errors);
        [$rulesFirst, $rulesLast, $ruleDrift, $uncovered] = self::planRules($settings, $networks, $facts,
            $errors + ($repair ? [] : array_fill_keys($lost, [])), $repair);
        // rules of deleted networks go before their interfaces disappear, new rules after they exist;
        // threat protection goes after everything else
        [$idsActions, $idsDrift] = self::planIds($settings, $networks, $facts, $repair);
        [$gwActions, $gwDrift] = self::planGateway($settings, $facts, $repair);
        $idsActions = array_merge($idsActions, $gwActions, self::planLanIpv6Off($settings, $facts));
        $idsDrift += $gwDrift;
        $all = array_merge($orphansFirst, $rulesFirst, $actions, $rulesLast, $stateActions, $orphansLast);
        if (in_array('vlan.del', array_column($all, 'op'), true) || in_array('if.del', array_column($all, 'op'), true)) {
            // a network goes away: Suricata lets go of its device first
            $actions = array_merge($idsActions, $all);
        } else {
            $actions = array_merge($all, $idsActions);
        }
        // the LAN move is last and deferred: the apply answers over the old address first,
        // then a detached run moves the LAN (no confirm window, no rollback)
        $move = self::planLanMove($settings, $facts);
        return ['actions' => $actions, 'drift' => $drift, 'errors' => $errors, 'rule_drift' => $ruleDrift + $idsDrift,
            'lan_move' => $move['to'], 'deferred' => $move['actions'], 'uncovered' => $uncovered, 'lost' => $lost];
    }

    /** the DNS filter and the threat lists cover IPv4 only, so an IPv6 LAN would pass both */
    public static function planLanIpv6Off(array $settings, array $facts): array
    {
        $key = (string)($settings['trunk_interface'] ?? '') ?: 'lan';
        if (empty($settings['lan_ipv6_off']) || (string)($facts['interfaces'][$key]['ipv6'] ?? '') === '') {
            return [];
        }
        return [['op' => 'if.set', 'key' => $key, 'network' => null, 'device' => (string)$facts['interfaces'][$key]['if'], 'fields' => ['type6' => ''],
            'step' => Text::t('Turn IPv6 off on "%s": devices use IPv4', Text::t('LAN'))], ['op' => 'if.apply', 'network' => null]];
    }

    /** moves the LAN to settings lan_move ("10.57.1.1/24"): its DHCP range first, then the address */
    public static function planLanMove(array $settings, array $facts): array
    {
        $want = trim((string)($settings['lan_move'] ?? ''));
        [$addr, $bits] = array_pad(explode('/', $want), 2, '');
        $key = (string)($settings['trunk_interface'] ?? 'lan');
        $if = $facts['interfaces'][$key] ?? null;
        if ($want === '' || !Ip4::isAddress($addr) || !ctype_digit($bits) || $if === null
            || ($if['ipaddr'] === $addr && (string)$if['subnet'] === $bits)) {
            return ['actions' => [], 'to' => null];
        }
        $subnet = Ip4::network($addr, (int)$bits) . '/' . $bits;
        $d = AddressPlan::defaultsFor($subnet) ?? [];
        $actions = [];
        foreach ($facts['dnsmasq']['ranges'] ?? [] as $uuid => $r) {
            // the IPv4 range only: a fresh OPNsense also has an IPv6 one ("constructor") on the LAN
            if ($r['interface'] === $key && Ip4::isAddress((string)$r['start'])) {
                $actions[] = ['op' => 'dhcp.range_set', 'uuid' => $uuid, 'network' => null, 'key' => 'lan:move',
                    'fields' => ['start' => $d['dhcp_start'] ?? '', 'end' => $d['dhcp_end'] ?? ''],
                    'old' => ['start' => (string)$r['start'], 'end' => (string)($r['end'] ?? '')]];
            }
        }
        // the MVC interface model takes "address/bits" (as for the VLAN interfaces, if.add)
        $actions[] = ['op' => 'if.set', 'key' => $key, 'network' => null, 'lan_move' => true, 'device' => (string)$if['if'],
            'fields' => ['type4' => 'staticv4', 'ipaddr' => "$addr/$bits"]];
        $actions[] = ['op' => 'if.apply', 'network' => null];
        $actions[] = ['op' => 'dhcp.apply', 'network' => null];
        return ['actions' => $actions, 'to' => ['from' => ($if['ipaddr'] ?? '') . '/' . ($if['subnet'] ?? ''), 'to' => $want,
            'subnet' => $subnet, 'gateway' => $addr]];
    }

    /**
     * the OPNsense interface of a network's parent port, where Active Protection checks its traffic;
     * null when the network has no VLAN yet
     */
    public static function idsPortOf(array $net, array $facts): ?string
    {
        $parent = (string)($facts['vlans'][$net['vlan_uuid'] ?? '']['if'] ?? '');
        if ($parent === '') {
            return null;
        }
        foreach ($facts['interfaces'] ?? [] as $key => $if) {
            if ((string)($if['if'] ?? '') === $parent) {
                return (string)$key;
            }
        }
        return (string)($net['interface'] ?? '') !== '' ? (string)$net['interface'] : null;
    }

    /** Suricata runs on the parent devices of the LAN and every network: every VLAN is seen there */
    public static function idsFacts(array $settings, array $networks, array $facts): array
    {
        $trunk = (string)($settings['trunk_interface'] ?? 'lan');
        $ports = [$trunk];
        $subnets = [];
        foreach ($networks as $net) {
            if (($net['state'] ?? '') === 'deleting') {
                continue;
            }
            $port = self::idsPortOf($net, $facts);
            if ($port !== null) {
                $ports[] = $port;
            }
            if ((string)($net['subnet'] ?? '') !== '') {
                $subnets[] = (string)$net['subnet'];
            }
        }
        $ports = array_values(array_unique($ports));
        sort($ports);
        $managed = array_filter(array_keys($facts['managed'] ?? []), fn($k) => str_starts_with($k, 'ids:'));
        // the rule update job is CalmWall's while IDS has none, or uses the one CalmWall linked, or
        // OPNsense's untouched default job while Active Protection is on through CalmWall
        $current = (string)($facts['ids']['update_cron'] ?? '');
        $linked = (string)($facts['managed']['ids:cron']['ref'] ?? '');
        $job = $facts['ids']['crons'][$current] ?? null;
        $mine = $facts['ids']['crons'][$linked] ?? null;
        $default = $current !== $linked && !empty($settings['ids_enabled']) && IdsRules::isDefault($job);
        $free = $current === '' || $current === $linked || $job === null || $default;
        // taken over only while CalmWall has no job of its own: never two nightly updates
        $adopt = $default && $mine === null;
        return ['trunk' => $trunk, 'ports' => $ports, 'subnets' => $subnets, 'managed_any' => $managed !== [],
            'cron' => $free && isset($facts['ids']['cron_seed'])
                ? ['seed' => (int)$facts['ids']['cron_seed'], 'hour' => (int)($settings['update_hour'] ?? 3), 'adopt' => $adopt ? $current : '',
                    'at' => $mine !== null ? [(int)($mine['hours'] ?? -1), (int)($mine['minutes'] ?? -1)] : null] : null];
    }

    /** the gateway monitor's probe interval in seconds */
    public const GW_INTERVAL = 5;
    /** gateway fields CalmWall sets and fingerprints (Planner and Executor: one list) */
    public const GW_FIELDS = ['monitor_disable', 'monitor', 'interval'];
    /** the fields of links written without the interval */
    private const GW_FIELDS_V1 = ['monitor_disable', 'monitor'];

    /** turning the monitor off in CalmWall gives it back as it was (off) */
    private static function planGateway(array $settings, array $facts, bool $repair): array
    {
        if (!array_key_exists('gateway_monitor_ip', $settings) || empty($facts['gateway'])) {
            return [[], []];
        }
        $gw = $facts['gateway'];
        $ip = (string)$settings['gateway_monitor_ip'];
        $link = $facts['managed']['gw:monitor'] ?? null;
        // every 5 seconds, not OPNsense's 1: about 90 MB a month instead of 0.5 GB
        $names = self::GW_FIELDS;
        $have = Rules::fingerprint($gw, $names);
        $legacy = false;
        if ($link !== null && $link['have'] !== $have && $link['have'] === Rules::fingerprint($gw, self::GW_FIELDS_V1)) {
            // a link written without the interval, unchanged since: not drift, written again with it
            $link = ['have' => $have] + $link;
            $legacy = true;
        }
        $base = ['key' => 'gw:monitor', 'network' => null, 'about' => [], 'gateway' => $gw];
        if ($ip === '') {
            if ($link === null) {
                return [[], []];
            }
            return [[['op' => 'gw.set', 'fields' => ['monitor_disable' => '1', 'monitor' => '', 'interval' => ''], 'forget' => true,
                'step' => Text::t('Stop measuring the connection quality (OPNsense gateway monitoring off again)')] + $base,
                ['op' => 'gw.apply', 'network' => null]], []];
        }
        $want = ['monitor_disable' => '0', 'monitor' => $ip, 'interval' => (string)self::GW_INTERVAL];
        $step = Text::t('Measure the connection quality: OPNsense pings %s every %d seconds through the internet gateway %s', $ip, self::GW_INTERVAL, $gw['name']);
        if ($link !== null && $link['have'] !== $have) {
            if (!$repair) {
                return [[], ['gw:monitor' => ['reason' => 'changed', 'kind' => 'setting', 'network' => null, 'about' => [], 'step' => $step,
                    'changes' => Rules::changes($want, $gw, $names)]]];
            }
        } elseif (Rules::fingerprint($want, $names) === $have) {
            $relink = $link === null || $legacy;
            return [$relink ? [['op' => 'gw.set', 'fields' => $want, 'quiet' => true, 'step' => $step] + $base] : [], []];
        }
        return [[['op' => 'gw.set', 'fields' => $want, 'step' => $step] + $base, ['op' => 'gw.apply', 'network' => null]], []];
    }

    /**
     * threat protection objects (Ids::desired) against what CalmWall wrote before and what is in
     * OPNsense now, like planRules: changed outside CalmWall = drift, replaced only with $repair
     */
    private static function planIds(array $settings, array $networks, array $facts, bool $repair): array
    {
        if (!array_key_exists('ids_enabled', $settings) || !isset($facts['ids']['general'])) {
            return [[], []];
        }
        $want = Ids::desired($settings, self::idsFacts($settings, $networks, $facts));
        $managed = array_filter($facts['managed'] ?? [], fn($k) => str_starts_with($k, 'ids:'), ARRAY_FILTER_USE_KEY);
        $ids = $facts['ids'];
        $actual = function (string $kind, string $ref) use ($ids): ?array {
            return match ($kind) {
                'general' => $ids['general'],
                'offload' => $ids['offload'],
                'file' => isset($ids['files'][$ref]) ? ['filename' => $ref, 'enabled' => $ids['files'][$ref]['enabled']] : null,
                'policy' => $ids['policies'][$ref] ?? null,
                'rule' => $ids['rules'][$ref] ?? null,
                'cron' => $ids['crons'][$ref] ?? null,
                default => null,
            };
        };
        $actions = [];
        $drift = [];
        foreach ($want as $key => $w) {
            $names = array_keys($w['fields']);
            $link = $managed[$key] ?? null;
            $base = ['key' => $key, 'kind' => $w['kind'], 'network' => null, 'about' => [], 'fields' => $w['fields'],
                'step' => Ids::step($key, $w)];
            $ref = $link['ref'] ?? match ($w['kind']) {
                'file' => $w['fields']['filename'], 'rule' => $w['fields']['sid'], 'general' => 'general', 'offload' => 'offload',
                'cron' => (string)($w['adopt'] ?? ''),
                default => '',
            };
            $have = $ref !== '' ? $actual($w['kind'], (string)$ref) : null;
            if ($w['kind'] === 'cron' && $link !== null && $have !== null && Rules::fingerprint($have, $names) !== $link['have']) {
                // the user changed CalmWall's job: it is theirs from now on, never touched again
                $actions[] = ['op' => 'ids.unlink', 'key' => $key, 'network' => null, 'about' => []];
                continue;
            }
            if ($w['kind'] === 'cron' && $link !== null && $have === null) {
                $link = null; // deleted: a new one at CalmWall's time
                $ref = '';
            }
            if ($link === null) {
                if ($w['kind'] === 'cron' && $have !== null) {
                    $actions[] = ['op' => 'ids.set', 'uuid' => $ref] + $base; // OPNsense's default job becomes CalmWall's
                } elseif ($have === null || Rules::fingerprint($have, $names) !== Rules::fingerprint($w['fields'], $names)) {
                    $actions[] = ['op' => 'ids.set'] + $base;
                } else {
                    $actions[] = ['op' => 'ids.set', 'quiet' => true] + $base; // already as wanted: only the link
                }
            } elseif ($have === null || Rules::fingerprint($have, $names) !== $link['have']) {
                if ($repair) {
                    $actions[] = ['op' => 'ids.set', 'uuid' => $link['ref']] + $base;
                } else {
                    $drift[$key] = ['reason' => $have === null ? 'deleted' : 'changed', 'kind' => 'ids', 'network' => null,
                        'about' => [], 'step' => $base['step'], 'changes' => Rules::changes($w['fields'], $have, $names)];
                }
            } elseif (Rules::fingerprint($w['fields'], $names) !== $link['want']) {
                $actions[] = ['op' => 'ids.set', 'uuid' => $link['ref']] + $base;
            }
        }
        foreach ($managed as $key => $link) {
            if (!isset($want[$key])) {
                $actions[] = ['op' => 'ids.del', 'key' => $key, 'ref' => $link['ref'], 'have' => $link['have'], 'network' => null, 'about' => [],
                    'step' => Ids::delStep($key)];
            }
        }
        // the update job: after Suricata's apply (a refused config restores the IDS settings, never the
        // job's link), and its time or switch alone restarts nothing
        $isCron = fn($a) => ($a['key'] ?? '') === 'ids:cron';
        $cron = array_values(array_filter($actions, $isCron));
        $actions = array_values(array_filter($actions, fn($a) => !$isCron($a)));
        if (array_filter($actions, fn($a) => empty($a['quiet'])) !== []) {
            $actions[] = ['op' => 'ids.apply', 'network' => null, 'enabled' => !empty($settings['ids_enabled'])];
        }
        return [array_merge($actions, $cron), $drift];
    }

    /** drift is replaced only with $repair; stop and pause rules are never left out, even for drift or errors */
    private static function planRules(array $settings, array $networks, array $facts, array $errors, bool $repair): array
    {
        // a network with errors changes nothing in this apply: one it cannot create is left out, one it
        // cannot delete stays, and its entries in shared aliases stay as they are (keepErrored)
        $kept = [];
        foreach ($networks as $uuid => $n) {
            if (!isset($errors[$uuid])) {
                $kept[$uuid] = $n;
            } elseif (self::wasCreated($n)) {
                $kept[$uuid] = ($n['state'] ?? '') === 'deleting' ? array_merge($n, ['state' => 'applied']) : $n;
            }
        }
        $desired = Rules::desired($settings, $kept, $facts);
        $errTokens = [];
        $errGateways = [];
        foreach (array_keys($errors) as $uuid) {
            $key = (string)($networks[$uuid]['interface'] ?? '');
            array_push($errTokens, "@net:$uuid", ...($key !== '' ? [$key, "__{$key}_network"] : []));
            array_push($errGateways, (string)($networks[$uuid]['gateway'] ?? ''), (string)($facts['interfaces'][$key]['ipv4'][0][0] ?? ''));
        }
        $dns = Dns::desired($settings);
        $filters = Filters::desired(self::filterSources($settings, $networks, $facts));
        $managed = $facts['managed'] ?? [];
        $first = [];
        $early = [];
        $last = [];
        $drift = [];
        $uncovered = [];
        $errored = array_keys($errors);
        $frozen = fn(array $about) => !empty(array_intersect($about, $errored));

        $resolve = function (array $fields) use ($networks, $facts, $managed): array {
            $fields = Rules::resolve($fields, function (string $uuid) use ($networks, $facts): string {
                $key = (string)($networks[$uuid]['interface'] ?? '');
                return $key !== '' && isset($facts['interfaces'][$key]) ? $key : '';
            });
            foreach ($fields as $k => $v) {
                if ($v === '@alias:scanners' && isset($managed['alias:scanners'])) {
                    $fields[$k] = $managed['alias:scanners']['ref'];
                }
            }
            return $fields;
        };

        // the LAN group (rules from the untagged LAN)
        foreach ($desired['groups'] as $key => $g) {
            $current = null;
            foreach ($facts['groups'] ?? [] as $gid => $group) {
                if (($group['ifname'] ?? '') === $g['ifname']) {
                    $current = $group;
                }
            }
            if ($current === null || $current['members'] != $g['members'] || !isset($managed[$key])) {
                $last[] = ['op' => 'fw.group_ensure', 'key' => $key, 'network' => null, 'about' => [],
                    'ifname' => $g['ifname'], 'members' => $g['members'], 'descr' => $g['descr']];
                $last[] = ['op' => 'group.apply', 'network' => null];
            }
        }

        $kinds = [
            'alias' => [$desired['aliases'], Rules::ALIAS_FIELDS, 'fw_aliases'],
            'rule' => [$desired['rules'], Rules::RULE_FIELDS, 'fw_rules'],
            'host' => [$desired['hosts'], Rules::HOST_FIELDS, 'dhcp_hosts'],
            'nat' => [$desired['nats'], Rules::NAT_FIELDS, 'fw_nats'],
            'dot' => [$dns['dots'], Dns::DOT_FIELDS, 'unbound_dots'],
            'dnsbl' => [$filters, Filters::FIELDS, 'unbound_dnsbl'],
        ];
        foreach ($kinds as $kind => [$want, $names, $factKey]) {
            foreach ($want as $key => $spec) {
                $about = $spec['about'] ?? [];
                $protect = $kind === 'rule' && self::isProtectionKey($key);
                // a shared alias or NAT rule is not held back: keepErrored keeps the entries of networks with errors
                $shared = ($spec['network'] ?? null) === null && in_array($kind, ['alias', 'nat'], true);
                if ($frozen($about) && !$protect && !$shared) {
                    continue;
                }
                $fields = $resolve($spec['fields']);
                $netId = (string)($spec['network'] ?? '');
                if ($protect && str_starts_with($fields['interface'], '@net:')) {
                    if (self::wasCreated($networks[$netId] ?? [])) {
                        $uncovered[$netId] = (string)$networks[$netId]['name'];
                        continue;
                    }
                    // a new network that this apply does not create has no interface for the rule yet
                    if ($frozen($about)) {
                        continue;
                    }
                }
                $fix = $repair || $protect;
                $link = $managed[$key] ?? null;
                $actual = $link !== null ? ($facts[$factKey][$link['ref']] ?? null) : null;
                if ($errTokens !== [] && in_array($kind, ['alias', 'nat'], true)) {
                    // the router's address stays allowed while the NAT rule keeps the interface; a block keeps what it wants
                    $fields = self::keepErrored($fields, $kind === 'alias' ? 'content' : 'interface', $actual,
                        $key === 'alias:dns_allowed' ? array_filter($errGateways) : $errTokens, str_starts_with($key, 'alias:closed:'));
                }
                $base = ['key' => $key, 'network' => $spec['network'] ?? null, 'about' => $about,
                    'step' => $spec['step'] ?? '', 'fields' => $fields];
                if (isset($spec['lines'])) {
                    $base['entries'] = self::entryChanges($spec['lines'], $actual, $fields, $resolve);
                }
                if ($link === null) {
                    $last[] = array_merge(['op' => "fw.{$kind}_add"], $base);
                } elseif ($actual === null) {
                    if ($fix) {
                        $last[] = array_merge(['op' => "fw.{$kind}_add"], $base);
                    } else {
                        $drift[$key] = ['reason' => 'deleted', 'kind' => $kind, 'network' => $base['network'],
                            'about' => $about, 'step' => $base['step'], 'held' => Rules::fingerprint($fields, $names) !== $link['want']];
                    }
                } elseif (Rules::fingerprint($actual, $names) !== $link['have']) {
                    if ($fix) {
                        $last[] = array_merge(['op' => "fw.{$kind}_set", 'uuid' => $link['ref']], $base);
                    } else {
                        $drift[$key] = ['reason' => 'changed', 'kind' => $kind, 'network' => $base['network'],
                            'about' => $about, 'step' => $base['step'], 'changes' => Rules::changes($fields, $actual, $names),
                            // a change CalmWall wants now is held back by the change made in OPNsense
                            'held' => Rules::fingerprint($fields, $names) !== $link['want']];
                    }
                } elseif (Rules::fingerprint($fields, $names) !== $link['want']) {
                    $set = array_merge(['op' => "fw.{$kind}_set", 'uuid' => $link['ref']], $base);
                    // a rule that lets go of the network group must do so before the last network takes the group away
                    $inGroup = fn(array $f) => in_array(Names::GROUP, explode(',', (string)($f['interface'] ?? '')), true);
                    // an alias or NAT rule lets go of a removed network before its interface goes
                    $entries = fn(array $f) => array_merge(explode("\n", (string)($f['content'] ?? '')), explode(',', (string)($f['interface'] ?? '')));
                    $drops = array_diff($entries($actual), $entries($fields));
                    $leaving = array_filter($networks, fn($n) => ($n['state'] ?? '') === 'deleting' && (string)($n['interface'] ?? '') !== ''
                        && array_intersect([(string)$n['interface'], '__' . $n['interface'] . '_network'], $drops) !== []);
                    if (($kind === 'rule' && $inGroup($actual) && !$inGroup($fields)) || (in_array($kind, ['alias', 'nat'], true) && $leaving !== [])) {
                        $early[] = $set;
                    } else {
                        $last[] = $set;
                    }
                }
            }
        }

        // DNSSEC: a managed setting; changed in OPNsense = drift, like a rule
        if (isset($facts['unbound']['dnssec']) && array_key_exists('dnssec', $settings)) {
            $want = ['dnssec' => $dns['dnssec']];
            $link = $managed['setting:dnssec'] ?? null;
            $step = $dns['dnssec'] === '1' ? Text::t('turn on DNSSEC (checks that DNS answers are genuine)') : Text::t('turn off DNSSEC');
            $base = ['key' => 'setting:dnssec', 'network' => null, 'about' => [], 'step' => $step, 'fields' => $want];
            $actual = ['dnssec' => (string)$facts['unbound']['dnssec']];
            if ($link === null) {
                if ($actual !== $want) {
                    $last[] = array_merge(['op' => 'dns.setting'], $base);
                } else {
                    $last[] = array_merge(['op' => 'dns.setting', 'quiet' => true], $base); // only the link
                }
            } elseif (Rules::fingerprint($actual, ['dnssec']) !== $link['have']) {
                if ($repair) {
                    $last[] = array_merge(['op' => 'dns.setting'], $base);
                } else {
                    $drift['setting:dnssec'] = ['reason' => 'changed', 'kind' => 'setting', 'network' => null, 'about' => [], 'step' => $step,
                        'changes' => Rules::changes($want, $actual, ['dnssec'])];
                }
            } elseif (Rules::fingerprint($want, ['dnssec']) !== $link['want']) {
                $last[] = array_merge(['op' => 'dns.setting'], $base);
            }
        }

        // links that are no longer wanted, then unlinked CalmWall objects (left by an interrupted apply)
        $wanted = array_merge($desired['groups'], $desired['aliases'], $desired['rules'], $desired['hosts'],
            $desired['nats'], $dns['dots'], $filters, ['setting:dnssec' => []],
            ['gw:monitor' => []]); // planGateway keeps or forgets its own link
        $dels = ['rule' => [], 'alias' => [], 'group' => [], 'host' => [], 'nat' => [], 'dot' => [], 'dnsbl' => [], 'setting' => []];
        $linkedRefs = [];
        $sharedDns = isset($desired['nats']['dns_rdr']) ? explode(',', $resolve($desired['nats']['dns_rdr']['fields'])['interface']) : [];
        foreach ($managed as $key => $link) {
            $linkedRefs[] = $link['ref'];
            if (isset($wanted[$key])) {
                continue;
            }
            $about = array_values(array_intersect(array_keys($networks), explode(':', $key)));
            if ($link['kind'] === 'nat' && $about === []) {
                // the shared Force DNS rule concerns the networks still on its interface list
                $ifs = explode(',', (string)($facts['fw_nats'][$link['ref']]['interface'] ?? ''));
                $about = array_keys(array_filter($networks, fn($n) => in_array((string)($n['interface'] ?? ''), $ifs, true)));
            }
            // frozen rules of networks with errors may still use the aliases and the LAN group
            if (($frozen($about) && !self::isProtectionKey($key)) || ($link['kind'] !== 'rule' && !empty($errored))) {
                continue;
            }
            $what = $facts['fw_rules'][$link['ref']]['description'] ?? $facts['fw_aliases'][$link['ref']]['name']
                ?? $facts['dhcp_hosts'][$link['ref']]['descr'] ?? $facts['fw_nats'][$link['ref']]['descr']
                ?? $facts['unbound_dots'][$link['ref']]['description'] ?? $facts['unbound_dnsbl'][$link['ref']]['description'] ?? $key;
            // an old Force DNS rule of one network says nothing while the shared one covers that network
            $covered = preg_match('/^(?:alias:dns:)?([^:]+)(?::dns_rdr)?$/', $key, $m) === 1 && $key !== $m[1]
                && in_array((string)($networks[$m[1]]['interface'] ?? ''), $sharedDns, true);
            $rule = $link['kind'] === 'rule' && str_starts_with($key, 'exc:') ? ($facts['fw_rules'][$link['ref']] ?? null) : null;
            $dels[$link['kind']][] = ['op' => "fw.{$link['kind']}_del", 'key' => $key, 'uuid' => $link['ref'],
                'network' => null, 'about' => $about, 'what' => $what] + ($covered ? ['quiet' => true] : [])
                + ($rule !== null ? ['old' => ['source_net' => (string)$rule['source_net'], 'destination_net' => (string)$rule['destination_net']]] : []);
        }
        foreach (['rule' => 'fw_rules', 'alias' => 'fw_aliases', 'host' => 'dhcp_hosts', 'nat' => 'fw_nats',
            'dot' => 'unbound_dots', 'dnsbl' => 'unbound_dnsbl'] as $kind => $factKey) {
            foreach ($facts[$factKey] ?? [] as $uuid => $obj) {
                if (!in_array($uuid, $linkedRefs, true) && self::created($uuid, $facts)) {
                    $dels[$kind][] = ['op' => "fw.{$kind}_del", 'key' => null, 'uuid' => $uuid, 'network' => null,
                        'about' => [], 'what' => $obj['description'] ?? $obj['name'] ?? $obj['descr'] ?? $uuid];
                }
            }
        }
        // a setting link is never deleted from OPNsense, only forgotten
        $dels['setting'] = array_map(fn($d) => array_merge($d, ['op' => 'dns.setting_forget']), $dels['setting']);
        $late = self::lateDeletes($dels, $networks, $facts);
        // the NAT rules go first: they name the aliases
        $first = array_merge($early, $dels['nat'], $dels['rule'], $dels['alias'], $dels['group'], $dels['host'], $dels['dot'],
            $dels['setting']);
        // a replaced filter policy goes in the same build as its successor, so the lists never run near empty
        $last = array_merge($dels['dnsbl'], $last);
        if (!empty(array_filter($first, fn($a) => in_array(explode('_', $a['op'])[0], ['fw.rule', 'fw.alias', 'fw.group', 'fw.nat'], true)))) {
            $first[] = ['op' => 'fw.apply', 'network' => null];
        }
        if (!empty($dels['host'])) {
            $first[] = ['op' => 'dhcp.apply', 'network' => null];
        }
        if (!empty($dels['dot'])) {
            $first[] = ['op' => 'dns.apply', 'network' => null];
        }
        // order of the last block: group, aliases, rules, then one filter reload
        usort($last, fn($a, $b) => self::fwOrder($a['op']) <=> self::fwOrder($b['op']));
        if (!empty(array_filter($last, fn($a) => strpos($a['op'], 'fw.alias') === 0 || strpos($a['op'], 'fw.rule') === 0
            || strpos($a['op'], 'fw.nat') === 0))) {
            $last[] = ['op' => 'fw.apply', 'network' => null];
        }
        if ($late !== []) {
            // blocks that are replaced go after their replacement is in place, so nothing is open in between
            $last = array_merge($last, $late, [['op' => 'fw.apply', 'network' => null]]);
        }
        if (!empty(array_filter($last, fn($a) => strpos($a['op'], 'fw.dot') === 0 || ($a['op'] === 'dns.setting' && empty($a['quiet']))))) {
            $last[] = ['op' => 'dns.apply', 'network' => null];
        }
        // the blocklists are downloaded and built once, after everything else
        if (!empty(array_filter($last, fn($a) => strpos($a['op'], 'fw.dnsbl') === 0))) {
            $last[] = ['op' => 'dns.dnsbl_apply', 'network' => null, 'about' => array_values(array_unique(array_merge(
                ...array_map(fn($a) => $a['about'] ?? [], array_filter($last, fn($a) => strpos($a['op'], 'fw.dnsbl') === 0)))))];
        }
        // own DNS servers are gone: a DHCP option left from them goes with the rules, so Health names it as a rules update
        $options = false;
        foreach ($networks as $uuid => $n) {
            $option = $facts['dnsmasq']['options'][$n['dhcp_option_uuid'] ?? ''] ?? null;
            if ($option !== null && !isset($errors[$uuid]) && ($n['state'] ?? '') !== 'deleting' && !empty($n['dhcp_enabled'])) {
                $last[] = ['op' => 'dhcp.option_del', 'network' => $uuid, 'about' => [$uuid], 'uuid' => $n['dhcp_option_uuid'],
                    'step' => Text::t('%s: devices will use the router\'s DNS instead of %s.', (string)$n['name'],
                        str_replace(',', ', ', (string)($option['value'] ?? ''))) . ' '
                        . Text::t('Devices in %s get the new DNS when they reconnect: turn Wi-Fi off and on.', (string)$n['name'])];
                $options = true;
            }
        }
        if ($options || !empty(array_filter($last, fn($a) => strpos($a['op'], 'fw.host') === 0))) {
            $last[] = ['op' => 'dhcp.apply', 'network' => null];
        }
        return [$first, $last, $drift, $uncovered];
    }

    /**
     * names of the networks a wanted stop or pause rule is not in place for (the LAN as "LAN"): the
     * rule could not be placed, or it is still to be written
     */
    public static function protectionGaps(array $plan, array $networks): array
    {
        $gaps = $plan['uncovered'] ?? [];
        foreach ($plan['actions'] as $a) {
            if (in_array($a['op'], ['fw.rule_add', 'fw.rule_set'], true) && self::isProtectionKey((string)($a['key'] ?? ''))
                && !str_starts_with((string)($a['fields']['interface'] ?? ''), '@net:')) {
                $uuid = (string)($a['network'] ?? '');
                $gaps[$uuid] = $uuid === '' ? Text::t('LAN') : (string)($networks[$uuid]['name'] ?? $uuid);
            }
        }
        return array_values($gaps);
    }

    /** only the stop/pause rules and what they name: anything else waiting gets its backup and confirm window */
    public static function protectionOnly(array $actions): array
    {
        $group = false;
        $out = array_values(array_filter($actions, function ($a) use (&$group) {
            $keep = (str_starts_with($a['op'], 'fw.rule_') && self::isProtectionKey((string)($a['key'] ?? ''))
                && !str_starts_with((string)($a['fields']['interface'] ?? ''), '@net:'))
            || (in_array($a['op'], ['fw.alias_add', 'fw.alias_set'], true) && ($a['key'] ?? '') === 'alias:private')
            || ($a['op'] === 'fw.group_ensure' && ($a['key'] ?? '') === 'group:lan');
            // the group is applied right after it is written, before the rules that name it
            $keep = $keep || ($a['op'] === 'group.apply' && $group);
            $group = $group || ($keep && $a['op'] === 'fw.group_ensure');
            return $keep;
        }));
        if ($out !== []) {
            $out[] = ['op' => 'fw.apply', 'network' => null];
        }
        return $out;
    }

    /**
     * takes out of $dels the old blocks and Force DNS rules that the new layout replaces, with the aliases
     * they name; what names a leaving network or group, or an alias holding one, stays first
     */
    private static function lateDeletes(array &$dels, array $networks, array $facts): array
    {
        $leaving = [];
        foreach ($networks as $n) {
            if (($n['state'] ?? '') === 'deleting' && (string)($n['interface'] ?? '') !== '') {
                array_push($leaving, (string)$n['interface'], '__' . $n['interface'] . '_network');
            }
        }
        $groups = array_map(fn($d) => (string)($facts['groups'][$d['uuid']]['ifname'] ?? ''), $dels['group']);
        $content = [];
        foreach ($facts['fw_aliases'] ?? [] as $a) {
            $content[(string)($a['name'] ?? '')] = explode("\n", (string)($a['content'] ?? ''));
        }
        // the objects a rule names, with what its aliases hold
        $names = function (array $r, array $fields) use ($content): array {
            $out = array_merge(...array_map(fn($k) => explode(',', (string)($r[$k] ?? '')), $fields));
            return array_merge($out, ...array_map(fn($n) => $content[$n] ?? [], $out));
        };
        $late = ['nat' => [], 'rule' => [], 'alias' => []];
        $named = [];
        foreach (['rule' => ['fw_rules', '/^[^:]+:(protect:[^:]+|other)$/', ['interface', 'source_net', 'destination_net']],
            'nat' => ['fw_nats', '/^[^:]+:dns_rdr$/', ['interface', 'source_network', 'destination_network']]] as $kind => [$factKey, $replaced, $fields]) {
            foreach ($dels[$kind] as $i => $d) {
                $r = $facts[$factKey][$d['uuid']] ?? null;
                if ($r === null || preg_match($replaced, (string)$d['key']) !== 1 || ($kind === 'rule' && ($r['action'] ?? '') !== 'block')
                    || array_intersect(array_merge($leaving, $groups), $names($r, $fields)) !== []) {
                    continue;
                }
                $late[$kind][] = $d;
                array_push($named, ...array_merge(...array_map(fn($k) => explode(',', (string)($r[$k] ?? '')), $fields)));
                unset($dels[$kind][$i]);
            }
            $dels[$kind] = array_values($dels[$kind]);
        }
        foreach ($dels['alias'] as $i => $d) {
            if (in_array((string)($facts['fw_aliases'][$d['uuid']]['name'] ?? ''), $named, true)) {
                $late['alias'][] = $d;
                unset($dels['alias'][$i]);
            }
        }
        $dels['alias'] = array_values($dels['alias']);
        return array_merge($late['nat'], $late['rule'], $late['alias']);
    }

    /** entries of networks with errors stay where they are now (in or out); the rest follow the settings */
    private static function keepErrored(array $fields, string $field, ?array $actual, array $tokens, bool $addWanted = false): array
    {
        if (!isset($fields[$field])) {
            return $fields;
        }
        $sep = $field === 'content' ? "\n" : ',';
        $split = fn(string $v) => array_values(array_filter(explode($sep, $v), fn($p) => $p !== ''));
        $want = $split((string)$fields[$field]);
        $have = $split((string)($actual[$field] ?? ''));
        $out = array_filter($want, fn($p) => !in_array($p, $tokens, true) || in_array($p, $have, true)
            || ($addWanted && !str_starts_with($p, '@net:')));
        foreach ($have as $p) {
            if (in_array($p, $tokens, true) && !in_array($p, $out, true)) {
                $out[] = $p;
            }
        }
        $fields[$field] = implode($sep, $out);
        return $fields;
    }

    /** the entries an alias gains and loses, as the rule actions they stand for (Changes::lines) */
    private static function entryChanges(array $lines, ?array $actual, array $fields, callable $resolve): array
    {
        $split = fn(string $v) => array_values(array_filter(explode("\n", $v), fn($e) => $e !== ''));
        $byEntry = [];
        foreach ($lines as $entry => $line) {
            $byEntry[(string)$resolve(['content' => (string)$entry])['content']] = $line;
        }
        $old = $split((string)($actual['content'] ?? ''));
        $new = $split((string)($fields['content'] ?? ''));
        $out = [];
        foreach (array_diff($new, $old) as $e) {
            if (isset($byEntry[$e])) {
                $l = $byEntry[$e];
                $out[] = ['op' => 'fw.rule_add', 'key' => $l['key'], 'network' => $l['network'], 'about' => $l['about'], 'step' => $l['step'],
                    'what' => $l['what'], 'entry' => $e];
            }
        }
        foreach (array_diff($old, $new) as $e) {
            if (isset($byEntry[$e])) {
                $l = $byEntry[$e];
                $out[] = ['op' => 'fw.rule_del', 'key' => $l['key'], 'network' => null, 'about' => $l['about'], 'what' => $l['what']];
            }
        }
        return $out;
    }

    /** names of the networks that still have own DNS servers in place: the DHCP option, passes, or an allowed server */
    public static function ownDnsLeft(array $networks, array $facts): array
    {
        $names = [];
        foreach ($networks as $uuid => $n) {
            $keys = array_filter(array_keys($facts['managed'] ?? []), fn($k) => preg_match('/^' . preg_quote((string)$uuid, '/')
                . ':(dns_server_\d+|doh_own_\d+)$/', (string)$k) === 1);
            $alias = $facts['fw_aliases'][$facts['managed']["alias:dns:$uuid"]['ref'] ?? ''] ?? null;
            $servers = array_diff(array_filter(explode("\n", (string)($alias['content'] ?? ''))), [(string)($n['gateway'] ?? '')]);
            if (($n['state'] ?? '') !== 'deleting' && ($keys !== [] || $servers !== []
                || isset($facts['dnsmasq']['options'][$n['dhcp_option_uuid'] ?? '']))) {
                $names[] = (string)$n['name'];
            }
        }
        return $names;
    }

    /** the rules of the Emergency stop and of Pause */
    public static function isProtectionKey(string $key): bool
    {
        return preg_match('/:(stop|stop_self|pause)$/', $key) === 1;
    }

    /** a network that exists in OPNsense (or did): it has devices a stop must reach */
    private static function wasCreated(array $net): bool
    {
        return ($net['vlan_uuid'] ?? '') !== '' || ($net['state'] ?? '') === 'applied';
    }

    /**
     * who gets a DNS filter: every live network with its subnet, and the untagged LAN (Trusted by
     * definition); each with the level and lists it actually uses (Filters::effective)
     */
    public static function filterSources(array $settings, array $networks, array $facts): array
    {
        if (!array_key_exists('lan_dns_filter', $settings)) {
            return []; // settings without the DNS filter: no filters managed
        }
        $out = [];
        foreach ($networks as $uuid => $net) {
            if (($net['state'] ?? '') === 'deleting' || (string)($net['subnet'] ?? '') === '') {
                continue;
            }
            // its own settings or the router-wide ones
            $out[$uuid] = ['name' => (string)$net['name'], 'subnet' => (string)$net['subnet'], 'net' => Filters::effective($net, $settings)];
        }
        $lan = (string)($settings['trunk_interface'] ?? '');
        $lanIp = $facts['interfaces'][$lan]['ipv4'][0] ?? null;
        if ($lan !== '' && $lanIp !== null) {
            $out['lan'] = ['name' => 'LAN', 'subnet' => Ip4::network($lanIp[0], (int)$lanIp[1]) . '/' . (int)$lanIp[1],
                'net' => Filters::lan($settings)];
        }
        return $out;
    }

    private static function fwOrder(string $op): int
    {
        return match (true) {
            $op === 'fw.group_ensure' => 0,
            $op === 'group.apply' => 1,
            strpos($op, 'fw.alias') === 0 => 2,
            strpos($op, 'fw.host') === 0 => 4,
            strpos($op, 'fw.nat') === 0 => 5,  // after the aliases they name
            strpos($op, 'fw.dot') === 0, $op === 'dns.setting' => 6,
            strpos($op, 'fw.dnsbl') === 0 => 7,
            default => 3,
        };
    }

    /**
     * OPNsense reuses the lowest free interface key, so a link to an interface not on the network's
     * own VLAN device is dropped; that interface is never changed or deleted
     */
    public static function ownInterfaces(array $networks, array $facts): array
    {
        $linked = array_filter(array_column($networks, 'vlan_uuid'));
        $spare = [];
        foreach ($facts['vlans'] ?? [] as $vuuid => $v) {
            if (Names::isManaged((string)($v['descr'] ?? '')) && !in_array($vuuid, $linked, true)) {
                $spare[] = (string)$v['vlanif'];
            }
        }
        foreach ($networks as $uuid => $net) {
            $key = (string)($net['interface'] ?? '');
            if ($key === '' || !isset($facts['interfaces'][$key])) {
                continue;
            }
            $device = (string)($facts['interfaces'][$key]['if'] ?? '');
            $own = array_merge($spare, array_filter([(string)($facts['vlans'][$net['vlan_uuid'] ?? '']['vlanif'] ?? ''),
                (string)($net['vlan_device'] ?? '')]));
            if ($device === '' || !in_array($device, $own, true)) {
                $networks[$uuid]['interface'] = '';
            }
        }
        return $networks;
    }

    private static function planSave(string $uuid, array $net, array $settings, array $facts, string $slug): array
    {
        $a = [];
        $trunkDev = $facts['interfaces'][$settings['trunk_interface']]['if'] ?? '';
        $tag = (int)$net['tag'];
        [$subnet, $prefix] = Ip4::parseCidr($net['subnet']);

        // 1. VLAN device
        $vlan = $facts['vlans'][$net['vlan_uuid'] ?? ''] ?? null;
        $oldVlan = null;
        $deviceChanged = false;
        if ($vlan === null || (int)$vlan['tag'] !== $tag || $vlan['if'] !== $trunkDev) {
            if ($vlan !== null) {
                // tag change: a new device is created and the interface is relinked to it
                $oldVlan = ['uuid' => $net['vlan_uuid'], 'vlanif' => $vlan['vlanif']];
            }
            $a[] = ['op' => 'vlan.add', 'network' => $uuid, 'if' => $trunkDev, 'tag' => $tag,
                'descr' => Names::vlanDescr($net['name'])];
            $a[] = ['op' => 'vlan.configure'];
            $device = '@vlan_device';
            $deviceChanged = true;
        } else {
            if ($vlan['descr'] !== Names::vlanDescr($net['name'])) {
                $a[] = ['op' => 'vlan.set', 'uuid' => $net['vlan_uuid'], 'fields' => ['descr' => Names::vlanDescr($net['name'])]];
            }
            $device = $vlan['vlanif'];
        }

        // 2. interface assignment + IPv4
        $key = $net['interface'] ?? '';
        $iface = $key !== '' ? ($facts['interfaces'][$key] ?? null) : null;
        if ($iface === null) {
            $a[] = ['op' => 'if.add', 'network' => $uuid, 'device' => $device, 'descr' => $slug,
                'ipaddr' => $net['gateway'] . '/' . $prefix];
            $a[] = ['op' => 'if.apply'];
            $key = '@interface';
            $deviceChanged = true;
        } else {
            $fields = [];
            $needApply = false;
            if ($device !== $iface['if']) {
                $fields['if'] = $device;
                $needApply = true;
                $deviceChanged = true;
            }
            if (($iface['type4'] ?? '') !== 'staticv4' || ($iface['ipaddr'] ?? '') !== $net['gateway'] ||
                (int)($iface['subnet'] ?? 0) !== $prefix) {
                $fields['type4'] = 'staticv4';
                $fields['ipaddr'] = $net['gateway'] . '/' . $prefix;
                $needApply = true;
            }
            if (empty($iface['enable'])) {
                $fields['enable'] = '1';
                $needApply = true;
            }
            if (($iface['descr'] ?? '') !== $slug) {
                $fields['descr'] = $slug;
            }
            if (!empty($fields)) {
                $a[] = ['op' => 'if.set', 'key' => $key, 'device' => $iface['if'], 'fields' => $fields];
            }
            if ($needApply) {
                $a[] = ['op' => 'if.apply'];
            }
        }
        if ($oldVlan !== null) {
            $a[] = ['op' => 'vlan.del', 'uuid' => $oldVlan['uuid'], 'vlanif' => $oldVlan['vlanif']];
            $a[] = ['op' => 'vlan.configure'];
        }

        // 3. interface group
        $group = self::findGroup($facts);
        if ($key === '@interface' || $group === null || !in_array($key, $group['members'], true)) {
            $a[] = ['op' => 'group.add_member', 'key' => $key];
            $a[] = ['op' => 'group.apply'];
        }

        // 4. DHCP (Dnsmasq)
        $listen = $facts['dnsmasq']['listen'] ?? [];
        $range = $facts['dnsmasq']['ranges'][$net['dhcp_range_uuid'] ?? ''] ?? null;
        $dhcpChanged = false;
        if (!empty($net['dhcp_enabled'])) {
            // empty listen list = all interfaces: leave it alone
            if (!empty($listen) && ($key === '@interface' || !in_array($key, $listen, true))) {
                $a[] = ['op' => 'dhcp.listen_add', 'key' => $key];
                $dhcpChanged = true;
            }
            $want = ['interface' => $key, 'start' => $net['dhcp_start'], 'end' => $net['dhcp_end'],
                'lease' => (string)(int)$net['dhcp_lease'], 'domain' => (string)($net['search_domain'] ?? ''),
                'description' => Names::rangeDescr($net['name'])];
            if ($range === null) {
                $a[] = array_merge(['op' => 'dhcp.range_add', 'network' => $uuid], $want);
                $dhcpChanged = true;
            } else {
                $diff = [];
                foreach ($want as $field => $value) {
                    if ((string)($range[$field] ?? '') !== (string)$value) {
                        $diff[$field] = $value;
                    }
                }
                if (!empty($diff)) {
                    $a[] = ['op' => 'dhcp.range_set', 'uuid' => $net['dhcp_range_uuid'], 'fields' => $diff];
                    $dhcpChanged = true;
                }
            }
            $dhcpChanged = $dhcpChanged || $deviceChanged;
        } else {
            if ($range !== null) {
                $a[] = ['op' => 'dhcp.range_del', 'network' => $uuid, 'uuid' => $net['dhcp_range_uuid']];
                $dhcpChanged = true;
            }
            if (isset($facts['dnsmasq']['options'][$net['dhcp_option_uuid'] ?? ''])) {
                $a[] = ['op' => 'dhcp.option_del', 'network' => $uuid, 'uuid' => $net['dhcp_option_uuid']];
                $dhcpChanged = true;
            }
            if (in_array($key, $listen, true) && count($listen) > 1) {
                $a[] = ['op' => 'dhcp.listen_del', 'key' => $key];
                $dhcpChanged = true;
            }
        }
        if ($dhcpChanged) {
            $a[] = ['op' => 'dhcp.apply'];
        }

        foreach ($a as &$action) {
            $action['network'] = $action['network'] ?? $uuid;
        }
        return $a;
    }

    private static function planDelete(string $uuid, array $net, array $facts): array
    {
        $a = [];
        $key = $net['interface'] ?? '';
        $listen = $facts['dnsmasq']['listen'] ?? [];

        // 1. DHCP
        $dhcp = false;
        if (isset($facts['dnsmasq']['ranges'][$net['dhcp_range_uuid'] ?? ''])) {
            $a[] = ['op' => 'dhcp.range_del', 'network' => $uuid, 'uuid' => $net['dhcp_range_uuid']];
            $dhcp = true;
        }
        if (isset($facts['dnsmasq']['options'][$net['dhcp_option_uuid'] ?? ''])) {
            $a[] = ['op' => 'dhcp.option_del', 'network' => $uuid, 'uuid' => $net['dhcp_option_uuid']];
            $dhcp = true;
        }
        if ($key !== '' && in_array($key, $listen, true) && count($listen) > 1) {
            $a[] = ['op' => 'dhcp.listen_del', 'network' => $uuid, 'key' => $key];
            $dhcp = true;
        }
        if ($dhcp) {
            $a[] = ['op' => 'dhcp.apply', 'network' => $uuid];
        }

        // 2. CalmWall rules of this network: removed by planRules, before the interfaces go

        // 3. group membership
        $group = self::findGroup($facts);
        if ($key !== '' && $group !== null && in_array($key, $group['members'], true)) {
            $a[] = ['op' => 'group.del_member', 'network' => $uuid, 'key' => $key];
            $a[] = ['op' => 'group.apply', 'network' => $uuid];
        }

        // 4. interface assignment
        if ($key !== '' && isset($facts['interfaces'][$key])) {
            $a[] = ['op' => 'if.del', 'network' => $uuid, 'key' => $key, 'device' => $facts['interfaces'][$key]['if']];
            $a[] = ['op' => 'if.apply', 'network' => $uuid];
        }

        // 5. VLAN device
        $vlan = $facts['vlans'][$net['vlan_uuid'] ?? ''] ?? null;
        if ($vlan !== null) {
            $a[] = ['op' => 'vlan.del', 'network' => $uuid, 'uuid' => $net['vlan_uuid'], 'vlanif' => $vlan['vlanif']];
            $a[] = ['op' => 'vlan.configure', 'network' => $uuid];
        }

        $a[] = ['op' => 'network.remove', 'network' => $uuid];
        return $a;
    }

    /** never turn a non-empty Dnsmasq listen list into an empty one ("all interfaces") */
    private static function dnsmasqDeleteCheck(array $net, array $facts): array
    {
        $listen = $facts['dnsmasq']['listen'] ?? [];
        $key = $net['interface'] ?? '';
        if ($key !== '' && $listen === [$key]) {
            return ['__global' => Text::t(
                'Dnsmasq serves DHCP only on network "%s". Add another interface to Dnsmasq or clear its interface list first.',
                $net['name'] ?? ''
            )];
        }
        return [];
    }

    /** unassigned orphans go first (they may block a tag), still-assigned ones last, once this plan frees them */
    private static function planOrphans(array $settings, array $networks, array $facts, array $errors): array
    {
        $first = [];
        $last = [];
        $linkedRanges = array_filter(array_column($networks, 'dhcp_range_uuid'));
        $linkedOptions = array_filter(array_column($networks, 'dhcp_option_uuid'));
        $dhcp = false;
        foreach ($facts['dnsmasq']['ranges'] ?? [] as $uuid => $range) {
            if (Names::isManaged($range['description'] ?? '') && !in_array($uuid, $linkedRanges, true) && self::created($uuid, $facts)) {
                $first[] = ['op' => 'dhcp.range_del', 'network' => null, 'uuid' => $uuid];
                $dhcp = true;
            }
        }
        foreach ($facts['dnsmasq']['options'] ?? [] as $uuid => $option) {
            if (Names::isManaged($option['description'] ?? '') && !in_array($uuid, $linkedOptions, true) && self::created($uuid, $facts)) {
                $first[] = ['op' => 'dhcp.option_del', 'network' => null, 'uuid' => $uuid];
                $dhcp = true;
            }
        }
        if ($dhcp) {
            $first[] = ['op' => 'dhcp.apply', 'network' => null];
        }

        $assignedNow = array_column($facts['interfaces'] ?? [], 'if');
        $assignedAfter = self::devicesAfterPlan($settings, $networks, $facts, $errors);
        foreach (self::orphanVlans($networks, $facts) as $uuid => $v) {
            if (in_array($v['vlanif'], $assignedAfter, true)) {
                continue; // still in use after this plan: never delete an assigned device
            }
            $del = ['op' => 'vlan.del', 'network' => null, 'uuid' => $uuid, 'vlanif' => $v['vlanif']];
            if (in_array($v['vlanif'], $assignedNow, true)) {
                $last[] = $del;
            } else {
                $first[] = $del;
            }
        }
        foreach ([&$first, &$last] as &$list) {
            if (in_array('vlan.del', array_column($list, 'op'), true)) {
                $list[] = ['op' => 'vlan.configure', 'network' => null];
            }
        }
        return [$first, $last];
    }

    /** CalmWall VLAN devices that no network links to */
    public static function orphanVlans(array $networks, array $facts): array
    {
        $linked = array_filter(array_column($networks, 'vlan_uuid'));
        $result = [];
        foreach ($facts['vlans'] ?? [] as $uuid => $v) {
            if (Names::isManaged($v['descr'] ?? '') && !in_array($uuid, $linked, true) && self::created($uuid, $facts)) {
                $result[$uuid] = $v;
            }
        }
        return $result;
    }

    /**
     * CalmWall deletes an unlinked object only when it created it (journal Adapter\Created): a
     * "[CalmWall]" description alone may be an admin's own copy
     */
    private static function created(string $uuid, array $facts): bool
    {
        return in_array($uuid, $facts['created'] ?? [], true);
    }

    /** "[CalmWall]" objects that CalmWall neither links nor created: left alone, shown on Health */
    public static function notOurs(array $networks, array $facts): array
    {
        $linked = array_merge(array_column($facts['managed'] ?? [], 'ref'),
            array_filter(array_column($networks, 'vlan_uuid')), array_filter(array_column($networks, 'dhcp_range_uuid')),
            array_filter(array_column($networks, 'dhcp_option_uuid')));
        $out = [];
        $all = ($facts['fw_rules'] ?? []) + ($facts['fw_aliases'] ?? []) + ($facts['dhcp_hosts'] ?? []) + ($facts['fw_nats'] ?? [])
            + ($facts['unbound_dots'] ?? []) + ($facts['unbound_dnsbl'] ?? []) + ($facts['dnsmasq']['ranges'] ?? [])
            + ($facts['dnsmasq']['options'] ?? []) + ($facts['vlans'] ?? []);
        foreach ($all as $uuid => $obj) {
            $what = (string)($obj['description'] ?? $obj['descr'] ?? $obj['name'] ?? '');
            if (Names::isManaged($what) && !in_array($uuid, $linked, true) && !self::created((string)$uuid, $facts)) {
                $out[] = $what;
            }
        }
        sort($out);
        return $out;
    }

    /** devices that will still be assigned to an interface after this plan ran */
    private static function devicesAfterPlan(array $settings, array $networks, array $facts, array $errors): array
    {
        $trunkDev = $facts['interfaces'][$settings['trunk_interface'] ?? '']['if'] ?? '';
        $owned = [];
        foreach ($networks as $uuid => $n) {
            $key = $n['interface'] ?? '';
            if ($key === '' || !isset($facts['interfaces'][$key]) || isset($errors[$uuid]) ||
                ($n['state'] ?? '') === 'applied') {
                continue; // unchanged by this plan
            }
            if (($n['state'] ?? '') === 'deleting') {
                $owned[$key] = null;
                continue;
            }
            $v = $facts['vlans'][$n['vlan_uuid'] ?? ''] ?? null;
            $ok = $v !== null && (int)$v['tag'] === (int)$n['tag'] && $v['if'] === $trunkDev;
            $owned[$key] = $ok ? $v['vlanif'] : null; // null: relinked to a new device
        }
        $devices = [];
        foreach ($facts['interfaces'] ?? [] as $key => $if) {
            $device = array_key_exists($key, $owned) ? $owned[$key] : $if['if'];
            if ($device !== null) {
                $devices[] = $device;
            }
        }
        return $devices;
    }

    public static function findGroup(array $facts): ?array
    {
        foreach ($facts['groups'] ?? [] as $uuid => $group) {
            if (($group['ifname'] ?? '') === Names::GROUP) {
                return array_merge($group, ['uuid' => $uuid]);
            }
        }
        return null;
    }
}
