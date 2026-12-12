<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\LogRules;
use OPNsense\CalmWall\Engine\Text;

/**
 * Trims today's Suricata log above LogRules::MAX_BYTES in place, so syslog-ng keeps writing to the
 * same file; one event per day.
 */
class LogGuard
{
    public const STATE = '/var/db/calmwall/logguard.json';

    public static function tick(): array
    {
        $file = Logs::today('suricata');
        $state = self::state();
        if ($file === '' || !is_file($file)) {
            return ['status' => 'ok', 'action' => 'none'];
        }
        clearstatcache();
        $size = (int)filesize($file);
        $now = time();
        $action = 'none';
        if (LogRules::mustTrim($size)) {
            $tmp = $file . '.calmwall-keep';
            exec('/usr/bin/tail -c ' . LogRules::TRIM_KEEP . ' ' . escapeshellarg($file) . ' > ' . escapeshellarg($tmp)
                . ' && /bin/cat ' . escapeshellarg($tmp) . ' > ' . escapeshellarg($file) . '; /bin/rm -f ' . escapeshellarg($tmp));
            clearstatcache();
            $mb = (int)round($size / 1048576);
            if ((int)($state['trimmed_day'] ?? 0) !== (int)strtotime('today', $now)) {
                (new Events())->add('protection.ids_log_trimmed', 'warning', 'CalmWall',
                    Text::t('The Active Protection log had grown to %d MB today; CalmWall shortened it so the disk does not fill up.', $mb));
            }
            $state['trimmed_day'] = (int)strtotime('today', $now);
            $state['trimmed_at'] = $now;
            $state['trimmed_mb'] = $mb;
            $size = (int)filesize($file);
            $action = 'trimmed';
            $state['samples'] = [];
        }
        $state['samples'] = LogRules::sample($state['samples'] ?? [], $now, $size, $file);
        self::save($state);
        return ['status' => 'ok', 'action' => $action];
    }

    /** for Health: growth in the last hour, the last trim, free disk of /var/log and / */
    public static function facts(): array
    {
        $state = self::state();
        $samples = $state['samples'] ?? [];
        $disks = [];
        foreach (['/var/log', '/'] as $path) {
            $total = (float)@disk_total_space($path);
            $disks[$path] = ['free' => (int)@disk_free_space($path), 'total' => (int)$total];
        }
        return ['hour_growth' => LogRules::hourGrowth($samples, time()), 'trimmed_at' => (int)($state['trimmed_at'] ?? 0),
            'trimmed_mb' => (int)($state['trimmed_mb'] ?? 0), 'disks' => $disks];
    }

    private static function state(): array
    {
        $s = json_decode((string)@file_get_contents(self::STATE), true);
        return is_array($s) ? $s : [];
    }

    private static function save(array $state): void
    {
        @mkdir(dirname(self::STATE), 0750, true);
        @file_put_contents(self::STATE, json_encode($state), LOCK_EX);
    }
}
