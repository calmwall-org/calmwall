<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

/**
 * Root-written files in /tmp (firmware status, pf rules, removed VLANs); anyone can create files
 * there, so they count only when root owns them and they are not links
 */
final class RootFile
{
    public static function trusted(string $path): bool
    {
        return self::plain($path, 0);
    }

    public static function read(string $path): ?string
    {
        if (!self::trusted($path) || ($fh = @fopen($path, 'r')) === false) {
            return null;
        }
        try {
            $text = self::same($fh, $path) ? stream_get_contents($fh) : false;
        } finally {
            fclose($fh);
        }
        return $text === false ? null : $text;
    }

    /** append only to a plain file of this uid; anything else at the path is removed and made anew, never through a link */
    public static function append(string $path, string $text): bool
    {
        if (self::plain($path, self::uid())) {
            $fh = @fopen($path, 'a');
        } else {
            clearstatcache(true, $path);
            // x (O_EXCL) creates a new file only and never follows a link
            $fh = @lstat($path) !== false && !@unlink($path) ? false : @fopen($path, 'x');
        }
        if ($fh === false) {
            return false;
        }
        try {
            $ok = self::same($fh, $path) && flock($fh, LOCK_EX) && fwrite($fh, $text) === strlen($text);
        } finally {
            fclose($fh);
        }
        return $ok;
    }

    /** the uid this process writes files as (OPNsense's PHP has no posix extension) */
    private static function uid(): int
    {
        static $uid = null;
        if ($uid === null) {
            $t = tmpfile();
            $uid = $t === false ? 0 : (int)fstat($t)['uid'];
            if ($t !== false) {
                fclose($t);
            }
        }
        return $uid;
    }

    /** a regular file with one name, owned by uid: in sticky /tmp no one else can swap it */
    private static function plain(string $path, int $uid): bool
    {
        clearstatcache(true, $path);
        $s = @lstat($path);
        return $s !== false && ($s['mode'] & 0170000) === 0100000 && $s['uid'] === $uid && $s['nlink'] === 1;
    }

    /** the open file is the one the path names now */
    private static function same($fh, string $path): bool
    {
        clearstatcache(true, $path);
        $f = fstat($fh);
        $l = @lstat($path);
        return $f !== false && $l !== false && $f['ino'] === $l['ino'] && $f['dev'] === $l['dev']
            && ($f['mode'] & 0170000) === 0100000 && $f['nlink'] === 1;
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
