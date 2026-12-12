<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

/**
 * One apply, restore or Protection step at a time. Close-on-exec, so restarted services do not
 * inherit it; the holder writes "pid time" for Health's stuck-task check.
 */
class EngineLock
{
    public const FILE = '/var/run/calmwall-apply.lock';

    /** @return resource|null the file handle, locked or not */
    public static function handle()
    {
        $lock = @fopen(self::FILE, 'ce');
        return $lock === false ? null : $lock;
    }

    /** @param resource $lock */
    public static function acquire($lock, int $waitSeconds): bool
    {
        $got = flock($lock, LOCK_EX | LOCK_NB);
        for ($i = 0; !$got && $i < $waitSeconds * 2; $i++) {
            usleep(500000);
            $got = flock($lock, LOCK_EX | LOCK_NB);
        }
        if ($got) {
            ftruncate($lock, 0);
            fwrite($lock, getmypid() . ' ' . time());
            fflush($lock);
        }
        return $got;
    }

    /** @return resource|null the locked handle, or null when another holds it after $waitSeconds */
    public static function take(int $waitSeconds = 0)
    {
        $lock = self::handle();
        return $lock !== null && self::acquire($lock, $waitSeconds) ? $lock : null;
    }

    /** @param resource|null $lock */
    public static function release($lock): void
    {
        if ($lock !== null) {
            flock($lock, LOCK_UN);
        }
    }
}
