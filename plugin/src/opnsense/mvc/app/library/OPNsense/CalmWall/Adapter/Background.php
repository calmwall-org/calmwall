<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

/**
 * Facts for the Health check "CalmWall background tasks are stuck". Root only (health.php); read
 * only, it never takes a lock.
 */
class Background
{
    public const LOCKS = ['engine' => '/var/run/calmwall-apply.lock', 'updates' => '/var/run/calmwall-updates.lock'];
    private const SCRIPTS = '/usr/local/opnsense/scripts/calmwall/';

    /** ['processes' => CalmWall scripts running (this one not counted), 'locks' => [name => held seconds]] */
    public static function facts(): array
    {
        exec('/usr/bin/timeout -f 10 /bin/pgrep -f ' . escapeshellarg(self::SCRIPTS), $pids);
        $self = getmypid();
        // OPNsense's PHP has no posix extension
        $parent = (int)trim((string)shell_exec('/bin/ps -o ppid= -p ' . (int)$self));
        $count = count(array_filter($pids, fn($p) => (int)$p !== $self && (int)$p !== $parent));
        $locks = [];
        foreach (self::LOCKS as $name => $file) {
            if (!is_file($file) || ($fh = @fopen($file, 're')) === false) {
                continue;
            }
            if (flock($fh, LOCK_SH | LOCK_NB)) {
                flock($fh, LOCK_UN);
            } else {
                // held: the holder wrote "pid time" when it took the lock
                [, $since] = array_pad(explode(' ', trim((string)stream_get_contents($fh))), 2, '0');
                $locks[$name] = (int)$since > 0 ? max(0, time() - (int)$since) : 0;
            }
            fclose($fh);
        }
        return ['processes' => $count, 'locks' => $locks];
    }
}
