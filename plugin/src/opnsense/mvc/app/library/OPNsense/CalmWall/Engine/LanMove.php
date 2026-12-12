<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * The LAN's move to new addresses (setup wizard), with no confirm window and no rollback: it runs
 * after the apply answered, as the last step. Pure: the caller runs the actions.
 */
final class LanMove
{
    /** when the LAN got its new address (written by the move's runner) */
    public const MOVED = '/conf/calmwall/lan-moved';
    /** devices that were connected take their new address within minutes */
    public const SETTLE = 600;
    /** the reloads after the address: the config is written, a second try is cheap */
    private const RETRY = ['if.apply', 'dhcp.apply'];
    /** a move that has not ended after this long is not waited for any more (its runner died) */
    private const STUCK = 900;

    /** the move of the last apply has not run yet: other changes wait for it */
    public static function busy(?array $m, int $now): bool
    {
        return $m !== null && in_array($m['state'] ?? '', ['waiting', 'running'], true) && $now - (int)($m['since'] ?? 0) < self::STUCK;
    }

    /**
     * $plan() plans again with the moved LAN: what follows its addresses, e.g. the DNS filter's networks.
     * @return array{status: string, moved: bool, written: bool, step: string, message: string, ids_after: bool}
     *   written: the new address is in the config (active at the latest after a restart)
     */
    public static function run(array $deferred, callable $exec, callable $plan): array
    {
        $moved = false;
        $written = false;
        $done = [];
        foreach ($deferred as $a) {
            $error = $exec([$a]);
            if ($error !== null && in_array($a['op'], self::RETRY, true)) {
                $error = $exec([$a]);
            }
            if ($error !== null) {
                if (!$written) {
                    // the old address stays: so does the DHCP range that fits it
                    foreach (array_filter($done, fn($d) => $d['op'] === 'dhcp.range_set' && isset($d['old'])) as $d) {
                        $exec([['fields' => $d['old']] + $d]);
                    }
                }
                return ['status' => 'failed', 'moved' => $moved, 'written' => $written, 'step' => self::step($a), 'message' => $error, 'ids_after' => false];
            }
            $done[] = $a;
            $written = $written || $a['op'] === 'if.set';
            $moved = $moved || $a['op'] === 'if.apply';
        }
        // Suricata's part runs as its own job afterwards, as after any confirmed change
        $again = $plan();
        $ids = array_filter($again, fn($a) => str_starts_with((string)$a['op'], 'ids.')) !== [];
        $rest = array_values(array_filter($again, fn($a) => !str_starts_with((string)$a['op'], 'ids.')));
        if ($rest !== [] && ($error = $exec($rest)) !== null) {
            return ['status' => 'failed', 'moved' => true, 'written' => true, 'step' => Text::t('Update what uses the LAN\'s addresses'), 'message' => $error,
                'ids_after' => $ids];
        }
        return ['status' => 'ok', 'moved' => true, 'written' => true, 'step' => '', 'message' => '', 'ids_after' => $ids];
    }

    /** devices take their new addresses: said for a few minutes, so a slow one is not read as a fault */
    public static function settling(int $movedAt, int $now): bool
    {
        return $movedAt > 0 && $now - $movedAt < self::SETTLE;
    }

    /** the event of a move that did not finish */
    public static function eventText(array $r): string
    {
        if ($r['moved']) {
            return Text::t('The LAN has its new address, but this step did not work: %s (%s).', $r['step'], $r['message']);
        }
        return !empty($r['written'])
            ? Text::t('The LAN\'s new address is saved but not in use yet: %s (%s). It is used after the next restart of the router.', $r['step'], $r['message'])
            : Text::t('The LAN address was not changed: %s (%s). The old address stays.', $r['step'], $r['message']);
    }

    private static function step(array $a): string
    {
        return match ((string)$a['op']) {
            'dhcp.range_set' => Text::t('Change the LAN\'s DHCP range'),
            'if.set' => Text::t('Write the LAN\'s new address'),
            'if.apply' => Text::t('Give the LAN its new address'),
            'dhcp.apply' => Text::t('Restart the DHCP server'),
            default => (string)$a['op'],
        };
    }
}
