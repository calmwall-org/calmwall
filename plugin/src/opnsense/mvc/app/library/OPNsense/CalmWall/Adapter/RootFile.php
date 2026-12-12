<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

/**
 * Root-written files in /tmp (firmware status, pf rules, removed VLANs). Anyone can create files
 * there, so they count only when root owns them and they are not links.
 */
final class RootFile
{
    public static function trusted(string $path): bool
    {
        clearstatcache(true, $path);
        return is_file($path) && !is_link($path) && @fileowner($path) === 0;
    }

    public static function read(string $path): ?string
    {
        if (!self::trusted($path)) {
            return null;
        }
        $text = @file_get_contents($path);
        return $text === false ? null : $text;
    }

    /** append as root; a file or link someone else put there is removed first */
    public static function append(string $path, string $text): bool
    {
        clearstatcache(true, $path);
        if ((is_link($path) || file_exists($path)) && !self::trusted($path) && !@unlink($path)) {
            return false;
        }
        return @file_put_contents($path, $text, FILE_APPEND | LOCK_EX) !== false;
    }

    /** CalmWall's own state holds device names and MACs: 0700 dir, 0600 file, whoever writes first */
    public static function writePrivate(string $path, string $data, int $flags = 0): bool
    {
        if (!self::privateDir(dirname($path))) {
            return false;
        }
        $old = umask(077);
        try {
            $ok = @file_put_contents($path, $data, $flags) !== false;
        } finally {
            umask($old);
        }
        @chmod($path, 0600);
        return $ok;
    }

    public static function privateDir(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }
        @chmod($dir, 0700);
        return true;
    }
}
