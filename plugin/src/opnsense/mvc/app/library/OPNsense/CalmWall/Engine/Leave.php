<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * leaving CalmWall: what blocks the removal, what stays active, and the desired state without
 * anything CalmWall made (the Planner turns it into the delete list); pure
 */
final class Leave
{
    /** what the user types before everything CalmWall made is deleted */
    public const WORD = 'remove';
    /** the package goes only this soon after the removal was started on the page */
    public const RUN_VALID = 600;

    public static function typed(string $word): bool
    {
        return trim($word) === self::WORD;
    }

    /**
     * whether the package may go now (null) or why not. $run: what leave/run recorded (mode, time,
     * confirm = a change waits for its confirm window); $last: how the last confirm window ended
     */
    public static function mayRemove(?array $run, ?array $last, int $now): ?string
    {
        $time = (int)($run['time'] ?? 0);
        if ($run === null || $now - $time > self::RUN_VALID || $now < $time) {
            return Text::t('Start the removal on the Remove CalmWall page first.');
        }
        if (($run['mode'] ?? '') !== 'everything' || empty($run['confirm'])) {
            return null;
        }
        if ($last === null || (int)($last['time'] ?? 0) < $time) {
            return Text::t('Confirm the change first; CalmWall is removed after that.');
        }
        if (($last['outcome'] ?? '') === 'rollback_failed') {
            return Text::t('The change was not confirmed, and undoing it failed, so CalmWall stays. Look at Events and the Backups page first.');
        }
        if (($last['outcome'] ?? '') !== 'confirmed') {
            return Text::t('The change was not confirmed and everything went back, so CalmWall stays.');
        }
        // a partly failed removal leaves objects behind: CalmWall stays to manage or remove them
        return ($last['applied'] ?? '') === 'ok' ? null
            : Text::t('Not everything CalmWall made could be removed, so CalmWall stays. Look at Events, then try again.');
    }

    /** kinds of planned deletes, in the order the preview lists them */
    private const KINDS = [
        'fw.rule_del' => ['%d firewall rule', '%d firewall rules'],
        'fw.nat_del' => ['%d DNS redirect', '%d DNS redirects'],
        'fw.alias_del' => ['%d address list', '%d address lists'],
        'fw.group_del' => ['%d interface group', '%d interface groups'],
        'fw.host_del' => ['%d DHCP reservation', '%d DHCP reservations'],
        'fw.dnsbl_del' => ['%d DNS filter list', '%d DNS filter lists'],
    ];

    /** a removal now would leave a half-done change behind: the reasons, empty when it may go on */
    public static function blockers(bool $windowOpen, bool $updateRuns, bool $applyRuns = false): array
    {
        $out = [];
        if ($applyRuns) {
            $out[] = Text::t('A change is being applied right now. Wait a moment.');
        }
        if ($windowOpen) {
            $out[] = Text::t('A change is waiting for its confirmation. Confirm it or let it go back first.');
        }
        if ($updateRuns) {
            $out[] = Text::t('An update is running. Wait until it is finished.');
        }
        return $out;
    }

    /** what blocks access now and stays after the removal unless the user lifts it */
    public static function traps(array $settings, array $networks): array
    {
        $paused = [];
        foreach ($networks as $uuid => $n) {
            if (!empty($n['paused']) && ($n['state'] ?? '') !== 'deleting') {
                $paused[$uuid] = (string)$n['name'];
            }
        }
        return ['stop' => !empty($settings['emergency_stop']), 'paused' => $paused];
    }

    /**
     * the DNS upstream stays, as going back can break names; the Emergency stop stays unless lifted
     * on purpose, as lifting opens access
     */
    public static function nothing(array $settings, array $networks, bool $lift): array
    {
        foreach ($networks as $uuid => $n) {
            $networks[$uuid]['state'] = 'deleting';
        }
        $settings = array_merge($settings, [
            'dns_filter' => 'off', 'lan_dns_filter' => 'off', 'lan_dns_own' => '0', 'ids_enabled' => '0', 'doh_strict' => '0',
            'threat_lists_off' => implode(',', array_keys(Threats::LISTS)),
        ]);
        if ($lift) {
            $settings['emergency_stop'] = '0';
        }
        return [$settings, $networks];
    }

    /**
     * the preview of "remove everything": one line per network and per kind of object, from the
     * planned actions; a pre-flight error is a reason to refuse, never a silent skip
     */
    public static function preview(array $plan, array $networks): array
    {
        $lines = [];
        $count = [];
        $idsOff = false;
        foreach ($plan['actions'] as $a) {
            if ($a['op'] === 'network.remove') {
                $n = $networks[$a['network']] ?? [];
                $lines[] = Text::t('Network "%s" (VLAN %s, %s): its interface, VLAN, DHCP range and firewall rules',
                    (string)($n['name'] ?? '?'), (string)($n['tag'] ?? '?'), (string)($n['subnet'] ?? '?'));
            } elseif (isset(self::KINDS[$a['op']])) {
                $count[$a['op']] = ($count[$a['op']] ?? 0) + 1;
            } elseif ($a['op'] === 'ids.apply' && empty($a['enabled'])) {
                $idsOff = true;
            }
        }
        foreach (self::KINDS as $op => [$one, $many]) {
            if (!empty($count[$op])) {
                $lines[] = Text::n($one, $many, $count[$op], $count[$op]);
            }
        }
        if ($idsOff) {
            $lines[] = Text::t('Active Protection is switched off. Its settings in OPNsense (ports, home networks, mode) stay as CalmWall set them, switched off.');
        }
        $errors = [];
        foreach ($plan['errors'] as $uuid => $err) {
            $errors[] = sprintf('%s: %s', (string)($networks[$uuid]['name'] ?? '?'), implode(' ', (array)$err));
        }
        return ['lines' => $lines, 'errors' => $errors];
    }

    /**
     * what "run" must find again: the same actions as the preview showed; volatile parts (the
     * order of equal steps aside) are left out, so a preview a minute old still counts
     */
    public static function digest(array $plan): string
    {
        $keys = array_map(fn($a) => implode('|', [$a['op'], (string)($a['key'] ?? ''), (string)($a['uuid'] ?? ''), (string)($a['network'] ?? '')]),
            array_merge($plan['actions'], $plan['deferred'] ?? []));
        sort($keys);
        return hash('sha256', implode("\n", $keys));
    }

    /** the Active Protection that stays after "keep my network": '' (off), block or alert */
    public static function idsMode(array $s): string
    {
        return empty($s['ids_enabled']) ? '' : Ids::effectiveMode($s);
    }

    /** the preview's "keep my network" lists: as it runs now, and with "warn only" ticked */
    public static function previewStays(array $traps, array $s): array
    {
        return ['stays' => self::stays($traps, false, self::idsMode($s)),
            'stays_alert' => self::stays($traps, false, empty($s['ids_enabled']) ? '' : 'alert')];
    }

    /** what stays after "keep my network", in plain words; the console removal prints it too */
    public static function stays(array $traps, bool $lifting, string $ids): array
    {
        $out = [Text::t('Your networks, firewall rules, DHCP, DNS and protection stay as normal OPNsense settings and keep working.')];
        if ($ids === 'block') {
            $out[] = Text::t('Active Protection keeps running as OPNsense\'s Intrusion Detection and keeps blocking, with CalmWall\'s rules and settings. CalmWall\'s watchdog goes away: if blocking stops traffic, nothing switches it back by itself.');
        } elseif ($ids !== '') {
            $out[] = Text::t('Active Protection keeps running as OPNsense\'s Intrusion Detection and only warns, with CalmWall\'s rules and settings. CalmWall\'s watchdog goes away.');
        }
        if (!$lifting && $traps['stop']) {
            $out[] = Text::t('The Emergency stop stays on as an OPNsense firewall rule: no internet until you remove the rules "emergency stop" in OPNsense: Firewall › Rules.');
        }
        if (!$lifting && $traps['paused'] !== []) {
            $out[] = Text::t('The internet stays paused for %s as an OPNsense firewall rule, until you remove the rules "internet paused" in OPNsense: Firewall › Rules.',
                implode(', ', $traps['paused']));
        }
        return $out;
    }
}
