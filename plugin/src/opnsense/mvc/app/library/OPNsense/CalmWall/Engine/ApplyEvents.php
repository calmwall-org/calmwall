<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

use OPNsense\CalmWall\Adapter\Events;

/**
 * The events of one apply: one per network it changed, one for the router-wide steps, and the
 * failed router-wide step, which is written first so "Applied" never follows a failure.
 */
final class ApplyEvents
{
    /**
     * @param array $failed uuid => message (pre-flight and failed networks)
     * @param array $log Executor log ([op, network, result, message])
     * @return string|null the failure line of a failed router-wide step
     */
    public static function write(Events $events, array $before, array $actions, array $failed, array $details, array $log,
        array $by = ['', '']): ?string
    {
        $global = self::globalFailure($actions, $log);
        if ($global !== null) {
            $events->add('config.apply_failed', 'error', 'CalmWall', $global, (string)json_encode(self::globalFails($log)));
        }
        [$who, $where] = $by;
        $sign = fn(string $m) => $who === '' ? $m : "$m $who";
        // the tab and the address are technical details, under the event
        $more = fn(string $d) => implode("\n", array_filter([$d, $where]));
        $router = Changes::eventSteps($actions);
        if ($router !== [] && $global === null) {
            $events->add('config.applied', 'info', 'CalmWall', $sign(Changes::stepsLine($router)), $more(implode("\n", $router)));
        }
        $touched = [];
        foreach ($actions as $a) {
            $uuid = $a['network'] ?? null;
            if ($uuid === null || $a['op'] === 'network.state') {
                continue;
            }
            // rules of an unchanged network that follow another network (its protection from a new
            // or deleted network) are not a change of that network
            if (strpos($a['op'], 'fw.') === 0 && ($before[$uuid]['state'] ?? '') === 'applied') {
                continue;
            }
            $touched[$uuid][] = $a['op'];
        }
        foreach ($touched as $uuid => $ops) {
            $name = $before[$uuid]['name'] ?? '?';
            if (isset($failed[$uuid])) {
                $events->add('config.apply_failed', 'error', $name,
                    Text::t('Changes to network "%s" could not be applied.', $name) . ' ' . $failed[$uuid],
                    $details[$uuid] ?? '');
            } elseif (in_array('network.remove', $ops, true)) {
                $events->add('network.deleted', 'info', $name, $sign(Text::t('Network "%s" was deleted.', $name)), $more(''));
            } elseif (($before[$uuid]['vlan_uuid'] ?? '') === '' && ($before[$uuid]['interface'] ?? '') === '') {
                $events->add('network.created', 'info', $name, $sign(Text::t('Network "%s" was created: VLAN %d, addresses %s.',
                    $name, $before[$uuid]['tag'] ?? 0, $before[$uuid]['subnet'] ?? '')), $more(''));
            } else {
                $events->add('network.changed', 'info', $name, $sign(Text::t('Network "%s" was changed.', $name)), $more(''));
            }
        }
        foreach ($failed as $uuid => $message) {
            if (!isset($touched[$uuid])) {
                // blocked by pre-flight before anything happened
                $name = $before[$uuid]['name'] ?? '?';
                $events->add('config.apply_failed', 'warning', $name,
                    Text::t('Network "%s" was not changed: %s', $name, $message));
            }
        }
        return $global;
    }

    /** "Some changes could not be applied: <step>. <what OPNsense said>", or null when every router-wide step worked */
    public static function globalFailure(array $actions, array $log): ?string
    {
        $fails = self::globalFails($log);
        if ($fails === []) {
            return null;
        }
        $message = (string)($fails[0]['message'] ?? '');
        $step = self::stepOf($actions, (string)$fails[0]['op']);
        return $step === '' ? Text::t('Some changes could not be applied: %s', $message)
            : Text::t('Some changes could not be applied: %s. %s', $step, $message);
    }

    /**
     * The step in plain words that a failed action belongs to: its own step text, or the one of the
     * action before it that it puts into effect ("gw.apply" after "gw.set"). '' when none.
     */
    public static function stepOf(array $actions, string $op): string
    {
        $area = strstr($op, '.', true) ?: $op;
        $step = '';
        foreach ($actions as $a) {
            $text = trim((string)($a['step'] ?? ''));
            if (($a['network'] ?? null) === null && $text !== '' && str_starts_with((string)$a['op'], "$area.")) {
                $step = $text;
            }
            if ($a['op'] === $op) {
                break;
            }
        }
        return $step === '' ? '' : mb_strtoupper(mb_substr($step, 0, 1)) . mb_substr($step, 1);
    }

    /** what the confirm window names as failed: the router-wide step, else the first failed network */
    public static function failedStep(array $actions, array $log, array $before): string
    {
        foreach (self::globalFails($log) as $f) {
            $step = self::stepOf($actions, (string)$f['op']);
            return $step !== '' ? $step : (string)$f['op'];
        }
        foreach ($log as $l) {
            if (($l['result'] ?? '') === 'failed' && ($l['network'] ?? null) !== null) {
                return Text::t('Changes to network "%s"', (string)($before[$l['network']]['name'] ?? '?'));
            }
        }
        return '';
    }

    private static function globalFails(array $log): array
    {
        return array_values(array_filter($log, fn($l) => ($l['network'] ?? null) === null && ($l['result'] ?? '') === 'failed'));
    }
}
