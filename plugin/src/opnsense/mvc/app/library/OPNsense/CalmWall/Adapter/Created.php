<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

/**
 * Every OPNsense object CalmWall creates, by uuid. An interrupted apply can leave an object behind
 * before its link is stored; the next apply deletes it only when it is listed here.
 */
final class Created
{
    public const FILE = '/conf/calmwall/created.json';

    public static function all(string $file = self::FILE): array
    {
        $list = json_decode((string)@file_get_contents($file), true);
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    public static function add(string $uuid, string $file = self::FILE): void
    {
        $list = self::all($file);
        if ($uuid !== '' && !in_array($uuid, $list, true)) {
            $list[] = $uuid;
            RootFile::writePrivate($file, (string)json_encode($list), LOCK_EX);
        }
    }

    public static function forget(string $uuid, string $file = self::FILE): void
    {
        $list = self::all($file);
        if (in_array($uuid, $list, true)) {
            RootFile::writePrivate($file, (string)json_encode(array_values(array_diff($list, [$uuid]))), LOCK_EX);
        }
    }
}
