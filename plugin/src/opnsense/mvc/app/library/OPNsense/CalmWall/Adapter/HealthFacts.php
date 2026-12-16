<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Health;
use OPNsense\CalmWall\Engine\Planner;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\CalmWall\Engine\Threats;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;

class HealthFacts
{
    /** whether the root helper answered the last checks(): without it, "no new problem" is not known */
    public static bool $rootAnswered = false;
    /** Health::internet() of the last checks(): the Overview card from the same facts as the Health line */
    public static ?array $internet = null;

    public static function checks(): array
    {
        if (!ApiUser::root()) {
            return Health::strictSecurity();
        }
        $mdl = new CalmWall();
        $networks = $mdl->networksArray();
        $facts = Facts::collect();
        $plan = Planner::plan($mdl->settingsArray(), $networks, $facts);
        $trunk = (string)($mdl->settingsArray()['trunk_interface'] ?? '') ?: 'lan';
        $root = json_decode(trim((string)(new Backend())->configdRun('calmwall health', false, 30)), true);
        self::$rootAnswered = is_array($root) && ($root['status'] ?? '') === 'ok';
        $internet = self::internet();
        $checks = Health::checks([
            'internet' => $internet,
            'root' => is_array($root) && ($root['status'] ?? '') === 'ok' ? $root : [],
            'networks' => $networks,
            'ranges' => $facts['dnsmasq']['ranges'] ?? [],
            'rule_drift' => $plan['rule_drift'],
            'network_drift' => array_map(fn($actions) => \OPNsense\CalmWall\Engine\NetworkDrift::what($actions), $plan['drift']),
            'network_lost' => $plan['lost'],
            'protection_gaps' => Planner::protectionGaps($plan, $networks),
            'manual_rules' => $facts['manual_rules'] ?? [],
            'open_inbound' => Health::openToInternet($facts['inbound'] ?? [], $facts),
            'inside_by_hand' => Health::insideByHand($facts['manual_pass'] ?? [], $facts),
            'lan_ipv6' => $facts['interfaces'][$trunk]['ipv6'] ?? '',
            'lan_descr' => (string)($facts['interfaces'][$trunk]['descr'] ?? ''),
            'not_ours' => Planner::notOurs($networks, $facts),
            // only CalmWall's own job records its runs; a user's job is judged by file times
            'rules_ours' => ($facts['ids']['update_cron'] ?? '') !== '' && ($facts['ids']['update_cron'] ?? '') === ($facts['managed']['ids:cron']['ref'] ?? null),
            'rules_at' => self::jobTime($facts['ids']['crons'][$facts['managed']['ids:cron']['ref'] ?? ''] ?? null),
            'settings' => $mdl->settingsArray(),
            'newer_settings' => CalmWall::newerSettings(),
            'interface_api' => Executor::interfaceApi(),
            'filters_used' => self::filtersUsed($mdl->settingsArray(), $networks, $facts),
            'threats_applied' => isset($facts['managed']['alias:threats']) || isset($facts['managed']['alias:threat:doh']),
            'monit_suricata' => Facts::monitSuricata(),
            'force_dns_any' => !empty(array_filter($networks, [Threats::class, 'usesDoh'])),
            'login' => Login::facts(),
            'fw_changes' => count(array_filter($plan['actions'], fn($a) => (strpos($a['op'], 'fw.') === 0 && $a['op'] !== 'fw.apply')
                || $a['op'] === 'dhcp.option_del')),
            'own_dns_left' => Planner::ownDnsLeft($networks, $facts),
        ]);
        self::$internet = Health::internet($internet, $checks);
        if (!CalmWall::viewOnly()) {
            return $checks;
        }
        $ids = ($facts['ids']['general']['enabled'] ?? '') === '1';
        return Health::viewOnly($checks, $ids ? IdsWatch::running() : null);
    }

    /** a CalmWall DNS filter is on somewhere, so its lists matter */
    public static function filtersUsed(array $settings, array $networks, array $facts): bool
    {
        return !empty(array_filter(Planner::filterSources($settings, $networks, $facts), fn($s) => ($s['net']['dns_filter'] ?? '') !== 'off'));
    }

    /** the WAN gateway as OPNsense's gateway monitor sees it */
    public static function internet(): array
    {
        $cfg = Config::getInstance()->object();
        $device = (string)($cfg->interfaces->wan->if ?? '');
        $gateways = json_decode((new Backend())->configdRun('interface gateways status', false, 30), true) ?? [];
        $online = null;
        foreach ($gateways as $gw) {
            if (stripos((string)($gw['name'] ?? ''), 'WAN') === 0) {
                // "none": monitoring is off, nothing was measured
                if (($gw['status'] ?? '') === 'none') {
                    return self::traffic($device);
                }
                $online = ($gw['status'] ?? '') === 'online';
                break;
            }
        }
        if ($online === null) {
            return ['ok' => false, 'title' => Text::t('Unknown'), 'detail' => Text::t('No internet gateway found')];
        }
        return [
            'ok' => $online,
            'title' => $online ? Text::t('Connected') : Text::t('Down'),
            'detail' => $online ? Text::t('Through the internet connection (WAN)') : Text::t('The internet connection (WAN) does not answer'),
            'device' => $device,
        ];
    }

    /** the gateway monitor is off: whether traffic passed the WAN recently (Health::internet decides) */
    private static function traffic(string $device): array
    {
        $now = time();
        return ['ok' => null, 'measured' => false, 'device' => $device,
            'traffic' => Health::wanTraffic(Stats::fetch('wan-traffic', 60, $now - Health::WAN_WINDOW, $now), $now)];
    }

    /** CalmWall's rule update job: its time as HH:MM, or '' */
    private static function jobTime(?array $job): string
    {
        return $job !== null && ctype_digit((string)($job['hours'] ?? '')) && ctype_digit((string)($job['minutes'] ?? ''))
            ? sprintf('%02d:%02d', (int)$job['hours'], (int)$job['minutes']) : '';
    }
}
