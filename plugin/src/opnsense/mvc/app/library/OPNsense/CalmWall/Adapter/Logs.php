<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

/**
 * Daily logs /var/log/<name>/<name>_YYYYMMDD.log, read by date: latest.log moves only after a
 * nightly job (up to 01:01), so in the first hour of a day it is still yesterday's file.
 */
final class Logs
{
    /** the newest files of a log, newest first (at most $count) */
    public static function recent(string $name, int $count = 2, string $root = '/var/log'): array
    {
        $files = glob("$root/$name/{$name}_*.log") ?: [];
        rsort($files, SORT_STRING); // the date is in the name
        if ($files === []) {
            $latest = (string)@realpath("$root/$name/latest.log");
            return $latest !== '' ? [$latest] : [];
        }
        return array_slice($files, 0, $count);
    }

    /** today's file of a log ('' without one) */
    public static function today(string $name, string $root = '/var/log'): string
    {
        return self::recent($name, 1, $root)[0] ?? '';
    }
}
