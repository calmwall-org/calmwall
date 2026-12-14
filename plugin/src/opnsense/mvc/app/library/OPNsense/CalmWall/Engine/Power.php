<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/** restart and shut down from the menu: when they are refused, and how long a request is on its way */
class Power
{
    public const ACTIONS = ['restart', 'shutdown'];
    /** seconds the page waits before it says the router did not restart or shut down; until then a new press is refused */
    public const WAIT = ['restart' => 90, 'shutdown' => 120];

    /** the request still on its way: asked in this boot and younger than its wait */
    public static function pending(?array $marker, int $booted, int $now): ?array
    {
        $action = (string)($marker['action'] ?? '');
        if (!isset(self::WAIT[$action])) {
            return null;
        }
        $age = $now - (int)($marker['at'] ?? 0);
        return (int)($marker['booted'] ?? 0) === $booted && $age >= 0 && $age < self::WAIT[$action] ? $marker : null;
    }

    /**
     * null when the action may run, else ['reason', 'message'];
     * $f: setup_new, pending (a request on its way or null), update, window, lock_busy, ids_job
     */
    public static function refusal(string $action, array $f): ?array
    {
        $restart = $action === 'restart';
        if (!empty($f['setup_new'])) {
            return ['setup', Text::t('Finish the setup first.')];
        }
        if (!empty($f['pending'])) {
            return ['pending', ($f['pending']['action'] ?? '') === 'restart'
                ? Text::t('The router is already restarting.') : Text::t('The router is already shutting down.')];
        }
        if (!empty($f['update'])) {
            return ['update', $restart ? Text::t('An update is running. Restart when it is finished.')
                : Text::t('An update is running. Shut down when it is finished.')];
        }
        if (!empty($f['window'])) {
            return ['window', Text::t('Confirm or undo the change first.')];
        }
        // the engine lock covers an apply and a backup restore alike
        if (!empty($f['lock_busy'])) {
            return ['busy', Text::t('A change is being applied right now. Try again in a minute.')];
        }
        if (!empty($f['ids_job'])) {
            return ['ids_job', Text::t('Active Protection is being changed. Try again in a minute.')];
        }
        return null;
    }
}
