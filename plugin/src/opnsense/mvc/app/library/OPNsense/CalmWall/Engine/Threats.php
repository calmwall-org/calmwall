<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * threat IP lists: "[CalmWall]" URL table aliases that OPNsense downloads and refreshes itself;
 * pure; the DoH list is part of Force DNS; the person's own public DNS servers stay allowed
 */
final class Threats
{
    /** threat events per run: a device hitting many listed addresses must not flood the event log */
    public const MAX_EVENTS = 50;
    public const GROUP = 'calmwall_threats';
    public const DOH_ALIAS = 'calmwall_doh_ips';
    public const DOH_PORTS = 'calmwall_doh_ports';
    /** right after emergency stop (100) and pause (110), before scan protection (150) */
    public const SEQ_THREAT = 120;
    /** Force DNS block of DoH addresses: before the DoT block (390), own servers just before */
    public const SEQ_DOH_PASS = 388;
    public const SEQ_DOH = 389;
    /**
     * Apple's 17.0.0.0/8 serves many Apple services; an alias exclusion ("!17.0.0.0/8") does not work:
     * pf prefers the list's longer /32 entries, so a pass rule comes first instead
     */
    public const APPLE_NET = '17.0.0.0/8';
    /**
     * shared CDN edges serve many normal websites; Strict blocks them anyway; this pass (388) comes
     * after the threat block (120), so a CDN address on a threat list stays blocked
     */
    public const DOH_EXEMPT = 'calmwall_doh_exempt';
    public const CDN_NETS = [
        'Cloudflare' => ['104.16.0.0/13', '104.24.0.0/14', '162.158.0.0/15', '172.64.0.0/13'],
        'Google' => ['74.125.0.0/16', '142.250.0.0/15', '172.217.0.0/16', '216.58.192.0/19'],
        'Akamai' => ['2.16.0.0/13', '23.0.0.0/12', '104.64.0.0/10'],
        'Fastly' => ['151.101.0.0/16', '199.232.0.0/16'],
        'Amazon CloudFront' => ['13.32.0.0/15', '13.224.0.0/14', '18.64.0.0/14', '54.230.0.0/16', '99.84.0.0/16'],
    ];

    /** the addresses passed before the DoH block: Apple always, the CDN ranges unless Strict */
    public static function dohExempt(array $settings): array
    {
        return array_merge([self::APPLE_NET], !empty($settings['doh_strict']) ? [] : array_merge(...array_values(self::CDN_NETS)));
    }
    /** OPNsense's refresh in days: every 6 hours; Spamhaus asks for at most once a day */
    public const REFRESH_DAYS = '0.25';
    private const REFRESH_DAYS_OF = ['spamhaus_drop' => '1'];
    /** an empty list is "loading" this long after its last download attempt */
    public const LOADING_SECONDS = 1800;
    /** the one retry of lists whose download failed: this long after the router started */
    public const RETRY_AFTER_START = 1800;
    /** a list older than this is "not updated" on Health */
    public const STALE_SECONDS = 2 * 86400;
    /** at most one download in this time after the last good one: Spamhaus asks for once an hour, ET answers 429 */
    public const REFETCH_FLOOR = ['spamhaus_drop' => 3600, 'et_compromised' => 1800];
    /** "Update lists now" runs until its lists were tried again, at most this long */
    public const REFRESH_SECONDS = 300;
    /** the button asks a list again only this long after a failed attempt: a source that refuses is not pressed */
    public const FAILED_FLOOR = 300;

    /**
     * id => [name, what it blocks, URL, alias name, source page, kind, may be empty]
     * kind "threat": all networks; "doh": part of Force DNS. Only a list marked "may be empty" is loaded with 0 addresses
     */
    public const LISTS = [
        'spamhaus_drop' => ['Spamhaus DROP', 'networks run by criminals (hijacked address ranges)',
            'https://www.spamhaus.org/drop/drop.txt', 'calmwall_threat_drop', 'https://www.spamhaus.org/drop/', 'threat', false],
        'feodo' => ['abuse.ch Feodo Tracker', 'servers that control botnets',
            'https://feodotracker.abuse.ch/downloads/ipblocklist.txt', 'calmwall_threat_feodo', 'https://feodotracker.abuse.ch/', 'threat', true],
        // real content next to the almost empty Feodo list
        'hagezi_tif' => ['HaGeZi Threat Intelligence', 'addresses of malware, phishing and scam servers',
            'https://raw.githubusercontent.com/hagezi/dns-blocklists/main/ips/tif.txt', 'calmwall_threat_tif',
            'https://github.com/hagezi/dns-blocklists', 'threat', false],
        'et_compromised' => ['ET Open compromised hosts', 'known compromised computers',
            'https://rules.emergingthreats.net/blockrules/compromised-ips.txt', 'calmwall_threat_et', 'https://rules.emergingthreats.net/', 'threat', false],
        'doh' => ['HaGeZi DoH servers', 'encrypted DNS servers used to go around your DNS settings (only networks with "Force router DNS")',
            'https://raw.githubusercontent.com/hagezi/dns-blocklists/main/ips/doh.txt', self::DOH_ALIAS,
            'https://github.com/hagezi/dns-blocklists', 'doh', false],
    ];
    /** credit (Spamhaus asks for it when used in a product) */
    public const CREDIT = 'Threat lists: The Spamhaus Project, abuse.ch, Emerging Threats (Proofpoint), HaGeZi.';

    /** stored setting "threat_lists_off" (comma list of ids) -> ids that are on */
    public static function enabled(array $settings): array
    {
        $off = array_filter(array_map('trim', explode(',', (string)($settings['threat_lists_off'] ?? ''))));
        return array_values(array_diff(array_keys(self::LISTS), $off));
    }

    public static function name(string $id): string
    {
        return self::LISTS[$id][0] ?? $id;
    }

    /** aliases and rules CalmWall wants for the threat lists, added to Rules::desired */
    public static function desired(array $settings, array $sources, callable $rule): array
    {
        $out = ['aliases' => [], 'rules' => []];
        if ($sources === []) {
            return $out;
        }
        $on = self::enabled($settings);
        $threats = array_values(array_filter($on, fn($id) => self::LISTS[$id][5] === 'threat'));
        foreach ($on as $id) {
            [$name, , $url, $alias] = self::LISTS[$id];
            if (self::LISTS[$id][5] === 'doh' && !self::anyDoh($sources)) {
                continue;
            }
            $out['aliases']["alias:threat:$id"] = ['fields' => [
                'enabled' => '1', 'name' => $alias, 'type' => 'urltable', 'content' => $url, 'expire' => '',
                'updatefreq' => self::REFRESH_DAYS_OF[$id] ?? self::REFRESH_DAYS, 'description' => Names::MARKER . ' threat list: ' . $name,
            ]];
        }
        if ($threats !== []) {
            $out['aliases']['alias:threats'] = ['fields' => [
                'enabled' => '1', 'name' => self::GROUP, 'type' => 'network',
                'content' => implode("\n", array_map(fn($id) => self::LISTS[$id][3], $threats)), 'expire' => '', 'updatefreq' => '',
                'description' => Names::MARKER . ' known threat addresses (all threat lists)',
            ]];
            // one floating rule on the CalmWall interface groups (never WAN): no exception can apply to
            // public threat addresses, so it may run before every interface rule
            $groups = array_merge(array_filter($sources, fn($s) => $s['owner'] !== null) !== [] ? [Names::GROUP] : [],
                isset($sources['lan']) ? [Rules::LAN_GROUP] : []);
            $out['rules']['threats'] = $rule(null, [],
                Text::t('block known threat addresses (%s)', implode(', ', array_map([self::class, 'name'], $threats))), [
                    'action' => 'block', 'interface' => implode(',', $groups), 'destination_net' => self::GROUP,
                    'sequence' => (string)self::SEQ_THREAT, 'log' => '1',
                    'description' => Rules::descr('All networks', 'block known threat addresses'),
                ]);
        }
        if (in_array('doh', $on, true) && self::anyDoh($sources)) {
            $out['aliases']['alias:doh_ports'] = ['fields' => [
                'enabled' => '1', 'name' => self::DOH_PORTS, 'type' => 'port', 'content' => "443\n853", 'expire' => '',
                'updatefreq' => '', 'description' => Names::MARKER . ' encrypted DNS ports (DoH 443, DoT/DoQ 853)',
            ]];
            $strict = !empty($settings['doh_strict']);
            // Strict changes only this list: its step names the setting (events, waiting changes, backups)
            $out['aliases']['alias:doh_exempt'] = ['step' => $strict
                ? Text::t('Strict: block encrypted DNS also on shared CDN addresses (Apple stays reachable)')
                : Text::t('leave Apple and shared CDN addresses out of the encrypted DNS block'), 'fields' => [
                'enabled' => '1', 'name' => self::DOH_EXEMPT, 'type' => 'network', 'content' => implode("\n", self::dohExempt($settings)),
                'expire' => '', 'updatefreq' => '',
                'description' => Names::MARKER . ($strict ? ' not DoH: Apple' : ' not DoH: Apple and shared CDN addresses'),
            ]];
            foreach ($sources as $key => $src) {
                $net = $src['net'] ?? null;
                if ($net === null || !self::usesDoh($net)) {
                    continue;
                }
                // public DNS servers the person set for this network stay usable
                $own = array_values(array_filter(array_slice(Rules::allowedDns($net), 1), fn($ip) => !Rules::isPrivate($ip)));
                foreach ($own as $i => $ip) {
                    $out['rules']["$key:doh_own_$i"] = $rule($src['owner'], [$src['owner']],
                        Text::t('allow encrypted DNS to %s, which you set', $ip), [
                            'action' => 'pass', 'interface' => $src['iface'], 'protocol' => 'TCP/UDP',
                            'destination_net' => $ip, 'destination_port' => self::DOH_PORTS, 'ipprotocol' => 'inet',
                            'sequence' => (string)self::SEQ_DOH_PASS,
                            'description' => Rules::descr($src['name'], "Force DNS: encrypted DNS to $ip"),
                        ]);
                }
                $out['rules']["$key:doh_exempt"] = $rule($src['owner'], [$src['owner']], $strict
                    ? Text::t('keep Apple services working (Apple addresses are left out of the DoH block)')
                    : Text::t('keep Apple services and websites on shared CDN addresses working (left out of the DoH block)'), [
                        'action' => 'pass', 'interface' => $src['iface'], 'protocol' => 'TCP/UDP',
                        'destination_net' => self::DOH_EXEMPT, 'destination_port' => self::DOH_PORTS, 'ipprotocol' => 'inet',
                        'sequence' => (string)self::SEQ_DOH_PASS,
                        'description' => Rules::descr($src['name'], 'Force DNS: Apple and CDN addresses are not DoH'),
                    ]);
                $out['rules']["$key:doh"] = $rule($src['owner'], [$src['owner']],
                    Text::t('block encrypted DNS servers (DNS over HTTPS)'), [
                        'action' => 'block', 'interface' => $src['iface'], 'protocol' => 'TCP/UDP',
                        'destination_net' => self::DOH_ALIAS, 'destination_port' => self::DOH_PORTS,
                        'sequence' => (string)self::SEQ_DOH,
                        'description' => Rules::descr($src['name'], 'Force DNS: block DNS over HTTPS servers'),
                    ]);
            }
        }
        return $out;
    }

    /**
     * Force DNS on a network with internet; an Offline network gets no DoH rules: its passes to
     * Apple and the CDN ranges would come before its "no internet" block
     */
    public static function usesDoh(array $net): bool
    {
        return !empty($net['force_dns']) && ($net['access_level'] ?? '') !== 'offline' && ($net['state'] ?? '') !== 'deleting';
    }

    private static function anyDoh(array $sources): bool
    {
        foreach ($sources as $src) {
            if (self::usesDoh($src['net'] ?? [])) {
                return true;
            }
        }
        return false;
    }

    public static function status(array $settings, array $tables, int $now, bool $forceDnsAnywhere, array $refreshing = []): array
    {
        $on = self::enabled($settings);
        $out = [];
        foreach (self::LISTS as $id => [$name, $what, $url, $alias, $page, $kind, $mayBeEmpty]) {
            $t = $tables[$alias] ?? [];
            $enabled = in_array($id, $on, true);
            $count = (int)($t['count'] ?? 0);
            $attempt = (int)($t['attempt'] ?? 0);
            $error = (int)($t['error'] ?? 0);
            $state = match (true) {
                !$enabled => 'off',
                $kind === 'doh' && !$forceDnsAnywhere => 'unused',
                empty($t['exists']) || $attempt === 0 => 'not_loaded',
                // no address: never "up to date", unless the source may list none and its download worked
                $count === 0 && $mayBeEmpty && (int)($t['fetched'] ?? 0) >= $attempt - 120 => 'source_empty',
                $count === 0 => $attempt <= $now && $now - $attempt < self::LOADING_SECONDS ? 'loading' : 'empty',
                // OPNsense touches the hash file on every attempt, also a failed one
                $error > 0 && $error >= $attempt - 120 && $error > (int)($t['fetched'] ?? 0) => 'failing',
                $now - $attempt > self::STALE_SECONDS => 'stale',
                default => 'ok',
            };
            // a running refresh removed the hash file: a healthy list is "updating", any other keeps its state
            if ($state === 'not_loaded' && isset($refreshing[$alias])) {
                $state = in_array($refreshing[$alias], ['ok', 'stale', 'source_empty'], true) ? 'updating' : $refreshing[$alias];
            }
            $out[] = ['id' => $id, 'name' => $name, 'what' => Text::t($what), 'page' => $page, 'kind' => $kind,
                'enabled' => $enabled, 'state' => $state, 'entries' => $count, 'checked' => $attempt ?: null,
                'line' => self::line($state, $count, $attempt, $now)];
        }
        return $out;
    }

    /** the states the retry after the start loads again: no address, or the last download failed */
    public const RETRY_STATES = ['loading', 'empty', 'failing'];

    /**
     * what a refresh fetches, and from when each held-back list may be asked again (good-download floor;
     * for the button also the floor after a failed attempt); $only limits it to lists in these states
     */
    public static function refreshPlan(array $status, array $tables, int $now, ?array $only = null): array
    {
        $start = $skip = $wait = [];
        foreach ($status as $l) {
            if (in_array($l['state'], ['off', 'unused'], true) || ($only !== null && !in_array($l['state'], $only, true))) {
                continue;
            }
            $alias = self::LISTS[$l['id']][3];
            $floor = self::REFETCH_FLOOR[$l['id']] ?? 0;
            $fetched = (int)($tables[$alias]['fetched'] ?? 0);
            if ($floor > 0 && $fetched > 0 && $fetched <= $now && $now - $fetched < $floor) {
                $skip[$l['id']] = $fetched + $floor;
                continue;
            }
            $error = (int)($tables[$alias]['error'] ?? 0);
            if ($only === null && $error > $fetched && $error <= $now && $now - $error < self::FAILED_FLOOR) {
                $wait[$l['id']] = $error + self::FAILED_FLOOR;
                continue;
            }
            $start[$alias] = $l['state'];
        }
        return ['start' => $start, 'skip' => $skip, 'wait' => $wait];
    }

    /** Simple mode's one line, from the list checked longest ago; null when no list is in use */
    public static function summary(array $status, int $now): ?string
    {
        $used = array_values(array_filter($status, fn($l) => !in_array($l['state'], ['off', 'unused'], true)));
        $checked = array_filter(array_column($used, 'checked'));
        return match (true) {
            $used === [] => null,
            in_array('updating', array_column($used, 'state'), true) => Text::t('Threat lists: updating'),
            $checked === [] => Text::t('Threat lists: not loaded yet'),
            default => Text::t('Threat lists: checked %s ago', self::ago(max(0, $now - min($checked)))),
        };
    }

    /** "Spamhaus DROP was downloaded at 14:05. It can be fetched again from 15:05." (times in the browser's zone) */
    public static function skippedLine(string $id, int $next): string
    {
        return Text::t('%s was downloaded at %s. It can be fetched again from %s.', self::name($id),
            Text::time($next - (self::REFETCH_FLOOR[$id] ?? 0)), Text::time($next));
    }

    /** "abuse.ch Feodo Tracker could not be downloaded at 14:05. It can be tried again from 14:10." */
    public static function waitLine(string $id, int $next): string
    {
        return Text::t('%s could not be downloaded at %s. It can be tried again from %s.', self::name($id),
            Text::time($next - self::FAILED_FLOOR), Text::time($next));
    }

    /**
     * the lists of a running refresh (alias => state before it): until each was tried again, at most
     * REFRESH_SECONDS. A list turned off meanwhile (not in $settings' lists) is never tried again: left out
     */
    public static function refreshing(?array $mark, array $tables, int $now, array $settings): array
    {
        $at = (int)($mark['at'] ?? 0);
        $inUse = array_map(fn($id) => self::LISTS[$id][3], self::enabled($settings));
        $lists = array_intersect_key(is_array($mark['lists'] ?? null) ? $mark['lists'] : [], array_flip($inUse));
        if ($at <= 0 || $at > $now || $now - $at >= self::REFRESH_SECONDS) {
            return [];
        }
        foreach (array_keys($lists) as $alias) {
            if ((int)($tables[$alias]['attempt'] ?? 0) < $at) {
                return $lists;
            }
        }
        return [];
    }

    /** "1,234 addresses · checked 2 hours ago" / "Not loaded yet" / "Update failed …" */
    public static function line(string $state, int $count, int $attempt, int $now): string
    {
        $addresses = Text::n('%2$s address', '%2$s addresses', $count, number_format($count));
        return match ($state) {
            'off' => Text::t('Off'),
            'unused' => Text::t('Used only in networks with "Force router DNS"'),
            'not_loaded' => Text::t('Not loaded yet: the router downloads it shortly.'),
            'updating' => $count === 0 ? Text::t('Updating: the router is downloading it now.')
                : Text::t('Updating: the router is downloading it now. The last copy (%s) stays in use.', $addresses),
            'loading' => Text::t('Loading: the router is downloading it.'),
            'empty' => Text::t('Not up to date: it could not be downloaded yet. The router tries again by itself; check the internet connection.'),
            'source_empty' => Text::t('0 addresses: the list has none right now') . ' · ' . Text::t('checked %s ago', self::ago($now - $attempt)),
            'failing' => Text::t('The last update failed. OPNsense keeps the last copy (%s) and tries again.', $addresses),
            'stale' => Text::t('Not checked for %s. OPNsense keeps the last copy (%s).', self::ago($now - $attempt), $addresses),
            default => $addresses . ' · ' . Text::t('checked %s ago', self::ago($now - $attempt)),
        };
    }

    public static function ago(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds < 60) {
            return Text::n('%d second', '%d seconds', $seconds);
        }
        if ($seconds < 3600) {
            return Text::n('%d minute', '%d minutes', max(1, intdiv($seconds, 60)));
        }
        if ($seconds < 2 * 86400) {
            return Text::n('%d hour', '%d hours', intdiv($seconds, 3600));
        }
        return Text::n('%d day', '%d days', intdiv($seconds, 86400));
    }

    /** Firewall log lines of the threat rules -> one event per device, list and hour */
    public static function events(array $hits, callable $listsOf, array $seen, array $names = [], int $max = self::MAX_EVENTS): array
    {
        $events = [];
        $pairs = [];
        $lookup = [];
        $over = 0;
        foreach ($hits as $h) {
            $hour = intdiv((int)$h['time'], 3600);
            // a device repeating the same address costs one lookup, not one per log line
            $pair = $h['src'] . '|' . $h['dst'] . '|' . $hour;
            if (isset($pairs[$pair])) {
                continue;
            }
            $pairs[$pair] = true;
            $lists = $lookup[(string)$h['dst']] ??= ($listsOf((string)$h['dst']) ?: ['unknown']);
            $key = $h['src'] . '|' . $lists[0] . '|' . $hour;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true; // also when left out: the summary event covers it, the next run must not repeat it
            if (count($events) >= $max) {
                $over++;
                continue;
            }
            $which = implode(', ', array_map(fn($id) => $id === 'unknown' ? Text::t('a threat list') : self::name($id), $lists));
            $where = $h['network'] !== '' ? $h['network'] : 'LAN';
            $events[] = ['network' => $where, 'message' => Text::t('%s tried to reach %s, a known threat address (%s). Blocked.',
                Devices::who((string)$h['src'], $where, $names), $h['dst'], $which)];
        }
        // keep a day of keys
        $minHour = intdiv(time(), 3600) - 24;
        $seen = array_filter($seen, fn($k) => (int)substr(strrchr($k, '|'), 1) >= $minHour, ARRAY_FILTER_USE_KEY);
        return [$events, $seen, $over];
    }
}
