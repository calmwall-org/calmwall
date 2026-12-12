<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * OPNsense keeps a Suricata log per day for 31 days with no size limit, and one polling a gone
 * device wrote 3.3 GB in a night: this guards the disk. Pure.
 */
final class LogRules
{
    /** today's file is trimmed (the last TRIM_KEEP bytes stay) above this size */
    public const MAX_BYTES = 256 * 1048576;
    public const TRIM_KEEP = 1048576;
    /** more than this in one hour: a Health warning in plain words */
    public const HOUR_WARN = 100 * 1048576;
    /** a disk with less free than this share: a Health warning */
    public const DISK_WARN = 0.15;

    /**
     * Keep the samples of the last 70 minutes and add [time, size, file]; a new file (the next
     * day, or a trim) starts the samples over.
     */
    public static function sample(array $samples, int $now, int $size, string $file): array
    {
        $keep = array_values(array_filter($samples, fn($s) => $now - (int)$s[0] <= 4200 && ($s[2] ?? '') === $file
            && (int)$s[1] <= $size));
        $keep[] = [$now, $size, $file];
        return $keep;
    }

    /** bytes written in the last hour (null: not watched long enough) */
    public static function hourGrowth(array $samples, int $now): ?int
    {
        $old = null;
        foreach ($samples as $s) {
            if ($now - (int)$s[0] >= 3300) {
                $old = $s; // the newest sample at least 55 minutes old
            }
        }
        if ($old === null) {
            return null;
        }
        $last = end($samples);
        return max(0, (int)$last[1] - (int)$old[1]);
    }

    public static function mustTrim(int $size): bool
    {
        return $size > self::MAX_BYTES;
    }
}
