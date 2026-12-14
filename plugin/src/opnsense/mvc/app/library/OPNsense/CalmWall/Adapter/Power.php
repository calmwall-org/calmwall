<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Configd;
use OPNsense\CalmWall\Engine\Power as Rules;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;

/** restart or shut down the router on request, with the checks of Engine\Power */
class Power
{
    public const MARKER = '/var/run/calmwall-power.json';

    /** kern.boottime in seconds (0 when unknown): a restart is proven by a newer one */
    public static function booted(): int
    {
        $out = (string)shell_exec('/sbin/sysctl -n kern.boottime 2>/dev/null');
        return preg_match('/sec = (\d+)/', $out, $m) ? (int)$m[1] : 0;
    }

    /** whether this caller may restart the router at all: the buttons are hidden where it never may */
    public static function allowed(string $user): bool
    {
        return ApiUser::root() && !CalmWall::viewOnly() && CalmWall::newerSettings() === null
            && Login::adminsOnly($user) === null;
    }

    public static function request(string $action): array
    {
        if (!in_array($action, Rules::ACTIONS, true)) {
            return ['status' => 'failed'];
        }
        // the marker file is also the lock: two presses at once cannot both pass
        $fh = @fopen(self::MARKER, 'c+');
        if ($fh === false || !flock($fh, LOCK_EX)) {
            return ['status' => 'failed', 'message' => Text::t('The router could not take the request. Nothing was changed.')];
        }
        try {
            $now = time();
            $booted = self::booted();
            $marker = json_decode((string)stream_get_contents($fh), true);
            $no = Rules::refusal($action, self::facts(is_array($marker) ? $marker : null, $booted, $now));
            if ($no !== null) {
                return ['status' => 'failed', 'reason' => $no[0], 'message' => $no[1]];
            }
            $out = (string)(new Backend())->configdpRun('calmwall power', [$action], false, 20);
            if (($problem = Configd::problem('calmwall power', $out)) !== null) {
                return ['status' => 'failed', 'message' => $problem];
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode(['action' => $action, 'at' => $now, 'booted' => $booted]));
            fflush($fh);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        (new Events())->add('power.' . $action, 'info', 'CalmWall', $action === 'restart'
            ? Text::t('Restart requested from CalmWall.') : Text::t('Shut down requested from CalmWall.'));
        return ['status' => 'ok', 'action' => $action, 'booted' => $booted, 'wait' => Rules::WAIT[$action]];
    }

    private static function facts(?array $marker, int $booted, int $now): array
    {
        $lock = EngineLock::take();
        EngineLock::release($lock);
        return [
            'setup_new' => (new CalmWall())->settingsArray()['setup_state'] !== 'done',
            'pending' => Rules::pending($marker, $booted, $now),
            'update' => Updater::running(),
            'window' => Window::load() !== null,
            'lock_busy' => $lock === null,
            'ids_job' => IdsJobs::active(),
        ];
    }
}
