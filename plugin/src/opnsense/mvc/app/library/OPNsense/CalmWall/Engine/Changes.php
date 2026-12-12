<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Plain words for one apply, kept with the backup taken before it ("Undo: change "Main"").
 * Pure: $before = networks before the apply, $actions = the actions that ran.
 */
final class Changes
{
    /**
     * Every network and router-wide step of an apply, by name: "firewall exceptions" only for
     * exception rules, "other router settings" for what has no name of its own.
     * @return string[]
     */
    public static function summary(array $before, array $actions, bool $repair = false): array
    {
        $touched = [];
        $loose = [];
        $dns = false;
        foreach ($actions as $a) {
            // a removed rule names its network only in "about"
            $uuid = $a['network'] ?? (count($a['about'] ?? []) === 1 ? $a['about'][0] : null);
            // these only put the steps before them into effect
            if ($a['op'] === 'network.state' || preg_match('/\.(apply|configure)$/', $a['op']) === 1) {
                continue;
            }
            // DNS settings, filters and the encrypted DNS block (Strict) are not "firewall exceptions"
            if (preg_match('/^(fw\.(dot|dnsbl)_|dns\.)/', $a['op'])
                || (str_starts_with($a['op'], 'fw.') && preg_match('/(^alias:doh_|:doh(_exempt|_own_\d+)?$)/', (string)($a['key'] ?? '')) === 1
                    // a network's own DoH rules belong to that network's change, unless it was applied
                    && ($uuid === null || ($before[$uuid]['state'] ?? '') === 'applied'))) {
                $dns = $dns || empty($a['quiet']);
                continue;
            }
            if ($uuid === null || !isset($before[$uuid]) ||
                (strpos($a['op'], 'fw.') === 0 && ($before[$uuid]['state'] ?? '') === 'applied')) {
                $loose[] = $a + ['follows' => $uuid !== null];
                continue;
            }
            $touched[$uuid][] = $a['op'];
        }
        $out = [];
        foreach ($touched as $uuid => $ops) {
            $net = $before[$uuid];
            $name = (string)($net['name'] ?? '?');
            if (in_array('network.remove', $ops, true)) {
                $out[] = Text::t('delete network "%s"', $name);
            } elseif (($net['vlan_uuid'] ?? '') === '' && ($net['interface'] ?? '') === '') {
                $out[] = Text::t('new network "%s"', $name);
            } else {
                $out[] = Text::t('change network "%s"', $name);
            }
        }
        if ($repair) {
            $out[] = Text::t('repair CalmWall firewall rules');
        } else {
            $steps = [];
            $exceptions = false;
            $other = false;
            foreach ($loose as $a) {
                $step = trim((string)($a['step'] ?? ''));
                if (str_starts_with((string)($a['key'] ?? ''), 'exc:')) {
                    $exceptions = true;
                } elseif (!empty($a['quiet']) || (($a['follows'] || $step === '') && $touched !== [])) {
                    continue; // CalmWall's own bookkeeping, or what follows a network changed here (its rules, aliases)
                } elseif ($step !== '') {
                    $steps[$step] = true;
                } else {
                    $other = true;
                }
            }
            $steps = array_keys($steps);
            $out = array_merge($out, array_slice($steps, 0, 3));
            if (count($steps) > 3) {
                $out[] = Text::n('%d more router step', '%d more router steps', count($steps) - 3);
            }
            if ($exceptions) {
                $out[] = Text::t('firewall exceptions');
            }
            if ($other) {
                $out[] = Text::t('other router settings');
            }
        }
        if ($dns && empty($touched)) {
            $out[] = Text::t('DNS settings');
        }
        return $out;
    }

    /**
     * [event line "(by root on the CalmWall page)", detail "Tab 3fa2c1d0, from 10.57.1.20"] for a
     * ConfigdArgs source; ['', ''] when nobody asked (a script, the watchdog)
     */
    public static function by(string $source, ?string $ip = null): array
    {
        $p = explode(':', $source);
        if (count($p) < 2 || $p[1] === '') {
            return ['', ''];
        }
        $line = $p[0] === 'key' ? Text::t('(by %s through an API key)', $p[1]) : Text::t('(by %s on the CalmWall page)', $p[1]);
        $where = array_filter([isset($p[2]) && $p[0] !== 'key' ? Text::t('tab %s', $p[2]) : '',
            $ip !== null && $ip !== '' ? Text::t('from %s', $ip) : '']);
        $detail = implode(', ', $where);
        return [$line, $detail === '' ? '' : mb_strtoupper(mb_substr($detail, 0, 1)) . mb_substr($detail, 1)];
    }

    /** the step lines of what an apply did for the whole router (not one network), as the person saw them */
    public static function routerSteps(array $actions): array
    {
        $out = [];
        foreach ($actions as $a) {
            $step = trim((string)($a['step'] ?? ''));
            if (($a['network'] ?? null) === null && $step !== '' && empty($a['quiet'])) {
                $out[] = mb_strtoupper(mb_substr($step, 0, 1)) . mb_substr($step, 1);
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Exceptions are listed because they open access between networks; what only follows from a
     * network this apply changed stays in that network's event.
     */
    public static function eventSteps(array $actions): array
    {
        $networks = [];
        foreach ($actions as $a) {
            if (($a['network'] ?? null) !== null && !str_starts_with((string)$a['op'], 'fw.') && $a['op'] !== 'network.state') {
                $networks[] = $a['network'];
            }
        }
        $out = self::routerSteps($actions);
        foreach ($actions as $a) {
            $key = (string)($a['key'] ?? '');
            if ($key === '' || array_intersect($a['about'] ?? [], $networks) !== []) {
                continue;
            }
            $what = trim(str_replace(Names::MARKER, '', (string)($a['what'] ?? '')));
            $line = match (true) {
                str_starts_with($key, 'exc:') && in_array($a['op'], ['fw.rule_add', 'fw.rule_set'], true) => (string)($a['step'] ?? ''),
                str_starts_with($key, 'exc:') && $a['op'] === 'fw.rule_del' => Text::t('remove the firewall rule "%s"', $what),
                $a['op'] === 'fw.dot_del' => Text::t('stop sending DNS questions to "%s"', $what),
                $a['op'] === 'fw.dnsbl_del' => Text::t('remove the filter list "%s"', $what),
                default => '',
            };
            if ($line !== '') {
                $out[] = mb_strtoupper(mb_substr($line, 0, 1)) . mb_substr($line, 1);
            }
        }
        return array_values(array_unique($out));
    }

    public static function stepsLine(array $steps): string
    {
        $shown = array_slice($steps, 0, 3);
        return count($steps) > 3
            ? Text::t('Applied: %s, and %d more.', implode('; ', $shown), count($steps) - 3)
            : Text::t('Applied: %s.', implode('; ', $shown));
    }

    public static function text(array $summary): string
    {
        if (empty($summary)) {
            return Text::t('CalmWall settings');
        }
        $s = implode(', ', $summary);
        return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }
}
