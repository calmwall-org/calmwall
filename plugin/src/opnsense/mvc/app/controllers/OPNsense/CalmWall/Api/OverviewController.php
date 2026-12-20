<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Api;

use OPNsense\CalmWall\Adapter\Backups;
use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Events;
use OPNsense\CalmWall\Adapter\Facts;
use OPNsense\CalmWall\Adapter\HealthFacts;
use OPNsense\CalmWall\Adapter\ViewFacts;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Health;
use OPNsense\CalmWall\Engine\LiveTraffic;
use OPNsense\CalmWall\Engine\LanMove;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;
use OPNsense\IDS\IDS;
use OPNsense\Unbound\Unbound;

/**
 * GET /api/calmwall/overview/get — data for the Overview page;
 * every card reports real data or a neutral "not set up" state, never fake data
 */
class OverviewController extends ApiControllerBase
{
    use ReadOnlyGuard;

    public function getAction()
    {
        $networks = (new CalmWall())->networksArray();
        $problems = count(array_filter($networks, fn($n) => $n['state'] === 'error'));
        $pending = count(array_filter($networks, fn($n) => in_array($n['state'], ['pending', 'deleting'], true)));
        $checks = HealthFacts::checks();
        $internet = HealthFacts::$internet ?? Health::internet(HealthFacts::internet(), $checks);
        // the traffic light is the summary of the Health screen
        $health = Health::summary($checks);

        if (CalmWall::viewOnly()) {
            $asIs = ViewFacts::networks(Facts::collect());
            return ['status' => $health['text'], 'healthy' => $health['level'] === 'good', 'health' => $health,
                'cards' => ['internet' => $internet], 'counts' => ['networks' => count($asIs), 'problems' => 0, 'pending' => 0],
                'events' => (new Events())->latest(5)];
        }
        return [
            'status' => $health['text'],
            'healthy' => $health['level'] === 'good',
            'health' => $health,
            'cards' => [
                'internet' => $internet,
                'protection' => $this->protection(),
                'dns' => $this->dns(),
                'last_change' => $this->lastChange(),
            ],
            // one way to count networks everywhere: the CalmWall networks + the LAN
            'counts' => ['networks' => self::networkCount($networks), 'problems' => $problems, 'pending' => $pending,
                'intended' => Health::asIntended($checks, $networks)],
            'events' => (new Events())->latest(5),
            // devices take their new addresses: said for a few minutes, so a slow one is not read as a fault
            'just_moved' => LanMove::settling((int)@filemtime(LanMove::MOVED), time()),
        ];
    }

    /** monitoring numbers only, the page words them; never fake data: unknown = null */
    public function statsAction()
    {
        $raw = json_decode(trim((string)(new Backend())->configdRun('calmwall stats', false, 60)), true);
        if (($raw['status'] ?? '') !== 'ok') {
            return ['status' => 'failed', 'message' => Text::t('The monitoring numbers could not be read.')];
        }
        $st = $raw['stats'];
        $mdl = new CalmWall();
        $settings = $mdl->settingsArray();
        $networks = [];
        // "Active Protection ✓" per network: configuration + the watchdog's state
        $watch = json_decode(trim((string)(new Backend())->configdRun('calmwall ids_status', false, 20)), true);
        $idsState = \OPNsense\CalmWall\Engine\IdsStatus::view($settings, $watch['watch'] ?? [], time())['state'];
        $facts = Facts::collect();
        $coverage = array_column(\OPNsense\CalmWall\Engine\Ids::coverage($settings, $mdl->networksArray(),
            $facts, $idsState), null, 'uuid');
        $lan = ['uuid' => '', 'name' => Text::t('LAN'), 'interface' => 'lan', 'tag' => null, 'access' => 'trusted',
            'filter' => (string)\OPNsense\CalmWall\Engine\Filters::lan($settings)['dns_filter']];
        foreach (array_merge([$lan], array_values(array_map(fn($u, $n) => ['uuid' => $u, 'name' => $n['name'],
            'interface' => (string)$n['interface'], 'tag' => $n['tag'], 'access' => $n['access_level'],
            'filter' => (string)\OPNsense\CalmWall\Engine\Filters::effective($n, $settings)['dns_filter'], 'state' => $n['state']],
            array_keys($mdl->networksArray()), $mdl->networksArray()))) as $n) {
            if (($n['state'] ?? '') === 'deleting') {
                continue;
            }
            $if = $n['interface'];
            $networks[] = [
                'uuid' => $n['uuid'], 'name' => $n['name'], 'tag' => $n['tag'], 'access' => $n['access'],
                'filter' => $n['filter'] === 'off' ? '' : \OPNsense\CalmWall\Engine\Filters::levelName($n['filter']),
                'bytes_today' => $if !== '' && isset($st['networks'][$if]) ? (int)$st['networks'][$if] : null,
                'devices' => $if !== '' ? (int)($st['devices']['per'][$if] ?? 0) : null,
                'ids' => isset($coverage[$n['uuid']]) ? array_intersect_key($coverage[$n['uuid']], array_flip(['tone', 'checked', 'line', 'short'])) : null,
            ];
        }
        if (CalmWall::viewOnly()) {
            $networks = array_map(fn($n) => ['uuid' => $n['key'], 'name' => $n['name'], 'tag' => $n['vlan']['tag'] ?? null,
                'access' => '', 'filter' => '', 'ids' => null,
                'bytes_today' => isset($st['networks'][$n['key']]) ? (int)$st['networks'][$n['key']] : null,
                'devices' => (int)($st['devices']['per'][$n['key']] ?? 0)], ViewFacts::networks($facts));
        }
        $info = is_readable('/usr/local/opnsense/version/calmwall')
            ? (json_decode((string)file_get_contents('/usr/local/opnsense/version/calmwall'), true) ?? []) : [];
        $opn = is_readable('/usr/local/opnsense/version/core')
            ? (json_decode((string)file_get_contents('/usr/local/opnsense/version/core'), true) ?? []) : [];
        return [
            'status' => 'ok',
            'now' => $st['now'],
            'header' => [
                'boot' => $st['boot'],
                'opnsense' => (string)($opn['CORE_VERSION'] ?? $opn['product_version'] ?? ''),
                'calmwall' => (string)($info['product_version'] ?? ''),
                // what lets connections in, as Health and the Firewall page see it
                'open_inbound' => Health::openToInternet($facts['inbound'] ?? [], $facts),
            ],
            'internet' => [
                'ip' => $st['wan']['ip'],
                'gateway' => $st['gateway'],
                'blocked_today' => $st['wan_blocked_today'],
                'dns_today' => $st['dns_today'],
            ],
            'router' => [
                'cpu' => $st['cpu']['now'], 'cores' => $st['cpu']['cores'],
                'memory' => ['used_mb' => $st['memory']['used_mb'], 'total_mb' => $st['memory']['total_mb']],
                // a sensor or nothing: no temperature line without one
                'temperature' => $st['temperature'],
                'temperature_day' => $st['temperature'] !== null ? ($st['temperature_day'] ?? []) : [],
                'disk' => $st['disk'] ?? null,
                'devices' => $st['devices']['total'],
                'cpu_day' => $st['cpu']['day'],
                'memory_day' => $st['memory']['day'],
                'cpu_high' => \OPNsense\CalmWall\Engine\Stats::cpuStaysHigh($st['cpu']['day'], (int)$st['now']),
            ],
            'traffic' => $st['traffic'] + ['month_start' => $st['month_start'], 'month_from' => (string)($st['month_from'] ?? ''), 'month_day' => (int)($settings['month_start_day'] ?? 1),
                'day_start' => $st['day_start']],
            'networks' => $networks,
            'threats_today' => $st['threats_today'],
            'threats_week' => $st['threats_week'] ?? [],
            // the watchdog's fallback warns too, so its alerts are seen, not blocked
            'threats_mode' => !empty($settings['ids_enabled']) && \OPNsense\CalmWall\Engine\Ids::effectiveMode($settings) === 'alert' ? 'alert' : 'block',
        ];
    }

    /** pf's byte counters now: the browser turns two readings into a rate, nothing is stored or logged */
    public function liveAction()
    {
        // devices come only from the configuration; nothing from the request reaches the command
        $devs = LiveTraffic::counters((string)shell_exec('/usr/bin/timeout -f 3 /sbin/pfctl -vvsI 2>/dev/null'));
        if ($devs === []) {
            return ['status' => 'failed', 'message' => Text::t('The traffic counters could not be read.')];
        }
        $ifs = Config::getInstance()->object()->interfaces;
        $dev = fn(string $key) => $key !== '' && isset($ifs->$key) ? ($devs[(string)$ifs->$key->if] ?? null) : null;
        $networks = [];
        if (CalmWall::viewOnly()) {
            // every network of the router, by its interface (the Overview lists them so)
            foreach (ViewFacts::networks(Facts::collect()) as $n) {
                $networks[$n['key']] = $dev($n['key']);
            }
        } else {
            $networks['lan'] = $dev('lan');
            foreach ((new CalmWall())->networksArray() as $uuid => $n) {
                if (($n['state'] ?? '') === 'applied') {
                    $networks[$uuid] = $dev((string)$n['interface']);
                }
            }
        }
        return ['status' => 'ok', 'time' => (int)round(microtime(true) * 1000), 'wan' => $dev('wan'),
            'networks' => array_filter($networks, fn($c) => $c !== null)];
    }


    /**
     * Protection card: the firewall and the threat lists, never DNS;
     * red for an emergency stop or a paused network, amber when a network is less safe than its type
     */
    private function protection(): array
    {
        $mdl = new \OPNsense\CalmWall\CalmWall();
        $settings = $mdl->settingsArray();
        $live = array_filter($mdl->networksArray(), fn($n) => ($n['state'] ?? '') !== 'deleting');
        $paused = array_values(array_filter($live, fn($n) => !empty($n['paused'])));
        $lessSafe = array_values(array_filter($live, fn($n) => \OPNsense\CalmWall\Engine\Templates::lessSafe($n) !== []));
        $lists = array_values(array_filter(\OPNsense\CalmWall\Engine\Threats::enabled($settings),
            fn($id) => \OPNsense\CalmWall\Engine\Threats::LISTS[$id][5] === 'threat'));

        $parts = [];
        $parts[] = \OPNsense\CalmWall\Engine\Rules::scanLine($live);
        $parts[] = $lists !== [] ? Text::n('%d threat list on', '%d threat lists on', count($lists)) : Text::t('Threat lists off');
        $parts[] = !empty($settings['ids_enabled'])
            ? Text::t('Active Protection: level %d, %s', $settings['ids_level'], \OPNsense\CalmWall\Engine\Ids::effectiveMode($settings) === 'block' ? Text::t('blocks threats') : Text::t('only warns'))
            : ((string)(new IDS())->general->enabled === '1' ? Text::t('Intrusion detection, managed in OPNsense')
                : (!empty($settings['ids_off_ack']) ? Text::t('Active Protection off by your choice') : Text::t('Active Protection off')));
        $detail = implode(' · ', $parts);
        // "verified working" from the watchdog: a dot + one line on the card
        $watch = json_decode(trim((string)(new Backend())->configdRun('calmwall ids_status', false, 20)), true);
        $ids = \OPNsense\CalmWall\Engine\IdsStatus::view($settings, $watch['watch'] ?? [], time());
        if (!empty($settings['emergency_stop'])) {
            return ['ok' => false, 'set_up' => true, 'title' => Text::t('Emergency stop is on'), 'detail' => $detail, 'ids_status' => $ids];
        }
        if ($paused !== []) {
            return ['ok' => false, 'set_up' => true, 'detail' => $detail, 'ids_status' => $ids, 'title' => count($paused) === 1
                ? Text::t('Internet paused in "%s"', $paused[0]['name'])
                : Text::t('Internet paused in %d networks', count($paused))];
        }
        if ($lessSafe !== []) {
            return ['ok' => true, 'warn' => true, 'set_up' => true, 'detail' => $detail, 'ids_status' => $ids, 'title' => count($lessSafe) === 1
                ? Text::t('Firewall: "%s" is less safe than its type', $lessSafe[0]['name'])
                : Text::t('Firewall: %d networks are less safe than their type', count($lessSafe))];
        }
        // amber/red Active Protection makes the card amber/red
        // amber/red: the big line names the problem
        $title = in_array($ids['tone'], ['amber', 'red'], true) ? $ids['line']
            : ($lists === [] ? Text::t('Threat lists are off') : Text::t('Firewall: all networks as intended'));
        $detail = $title === Text::t('Firewall: all networks as intended') ? $detail : Text::t('Firewall: all networks as intended') . ' · ' . $detail;
        return ['ok' => $ids['tone'] !== 'red', 'warn' => $lists === [] || $ids['tone'] === 'amber', 'set_up' => true,
            'ids_status' => $ids, 'title' => $title, 'detail' => $detail];
    }

    /** the CalmWall networks (not being deleted) + the LAN: the one count every card and page uses */
    public static function networkCount(array $networks): int
    {
        return count(array_filter($networks, fn($n) => ($n['state'] ?? '') !== 'deleting')) + 1;
    }

    /** "Filter: Balanced in all 3 networks" / "Filter in 2 of 3 networks" / "Filter off" (on the DNS card) */
    /** the LAN's static address from the configuration: what filterSources needs, without the slow Facts::collect() */
    private static function lanFacts(array $s): array
    {
        $lan = (string)($s['trunk_interface'] ?? '');
        $if = $lan !== '' ? (Config::getInstance()->object()->interfaces->$lan ?? null) : null;
        return ['interfaces' => $if !== null && \OPNsense\CalmWall\Engine\Ip4::isAddress((string)$if->ipaddr)
            ? [$lan => ['ipv4' => [[(string)$if->ipaddr, (int)$if->subnet]]]] : []];
    }

    private function dns(): array
    {
        $running = stripos((new Backend())->configdRun('unbound status'), 'is running') !== false;
        $unbound = new Unbound();
        $forwarding = (string)$unbound->forwarding->enabled === '1';
        $s = (new \OPNsense\CalmWall\CalmWall())->settingsArray();
        $nets = (new \OPNsense\CalmWall\CalmWall())->networksArray();
        $lists = \OPNsense\CalmWall\Adapter\Dnsbl::facts();
        $state = \OPNsense\CalmWall\Engine\Filters::listsState($lists['built'], $lists['loaded'], $lists['broken'], time());
        // the router-wide level's real names, as the DNS page shows them
        $sources = \OPNsense\CalmWall\Engine\Planner::filterSources($s, $nets, self::lanFacts($s));
        $count = $state !== 'ok' ? null
            : \OPNsense\CalmWall\Adapter\Dnsbl::countLines([[\OPNsense\CalmWall\Engine\FilterCount::routerWideSubnet($sources, $s, $nets), '']], $sources)[0];
        [$filterOn, $filter, $off] = \OPNsense\CalmWall\Engine\Filters::summary($s, $nets, $count);
        // the same lists state as Health: never "filter on" while Health says the lists fail
        $fault = $filterOn && in_array($state, ['missing', 'broken', 'stuck'], true);
        if ($filterOn && in_array($state, ['loading', 'first'], true)) {
            $filter = Text::t('The DNS filter is loading (up to a minute)');
        } elseif ($fault) {
            $filter = Text::t('The DNS filter lists do not work right now (see Health)');
        }
        return [
            'ok' => $running,
            'warn' => $running && (!$filterOn || $fault),
            // amber = the problem is the big line; otherwise the headline is the mode
            // in the DNS page's words, "Unbound" only in the small line
            'title' => !$running ? Text::t('Unbound DNS is not running')
                : (!$filterOn ? Text::n('DNS filter off in %d network', 'DNS filter off in %d networks', $off) : \OPNsense\CalmWall\Engine\Dns::modeTitle($s, $forwarding)),
            'detail' => implode(' · ', [Text::t('Unbound'), (string)$unbound->general->dnssec === '1' ? Text::t('DNSSEC on') : Text::t('DNSSEC off'), $filter]),
        ];
    }

    /** the last CalmWall change and its Undo */
    private function lastChange(): array
    {
        $r = Backups::call('snapshots');
        $last = !empty($r['last']) ? Backups::row($r['last']) : null;
        if ($last === null) {
            return ['ok' => true, 'time' => null, 'title' => Text::t('No changes yet'), 'detail' => '', 'undo' => false];
        }
        return ['ok' => true, 'time' => $last['time'], 'title' => '', 'detail' => $last['summary'], 'undo' => true,
            'failed' => $last['failed']];
    }
}
