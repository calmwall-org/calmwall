<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Devices choose their own names (attacker-controlled), so every name CalmWall shows goes through clean().
 * HTML is not escaped here: the UI only ever inserts names as text.
 */
final class DeviceName
{
    public const MAX = 64;

    public static function clean(string $name): string
    {
        if (!mb_check_encoding($name, 'UTF-8')) {
            $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
        }
        $name = (string)preg_replace('/[\s\p{Zs}\p{Zl}\p{Zp}]+/u', ' ', $name);
        $name = trim((string)preg_replace('/[\p{Cc}\p{Cf}\p{Co}\p{Cs}]+/u', '', $name));
        if (mb_strlen($name, 'UTF-8') > self::MAX) {
            $name = rtrim(mb_substr($name, 0, self::MAX - 1, 'UTF-8')) . '…';
        }
        return $name;
    }

    /**
     * A name that goes into an OPNsense object (a DHCP host's description): clean, and none of the
     * characters OPNsense's own pages might not escape.
     */
    public static function stored(string $name): string
    {
        return self::clean(str_replace(['<', '>', '"', '&', '\\'], '', $name));
    }
}
