<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Downgrade guard: settings written by a newer CalmWall make CalmWall read-only. It never migrates
 * down, and writing its model would drop the fields this older code does not know.
 */
final class Versions
{
    /** null, or [stored, code] when the stored settings are newer */
    public static function newer(string $stored, string $code): ?array
    {
        return $stored !== '' && $code !== '' && version_compare($stored, $code, '>') ? [$stored, $code] : null;
    }

    public static function text(array $v): string
    {
        return Text::t('This CalmWall is older than its settings (%s > %s). Update CalmWall or restore a backup.', $v[0], $v[1]);
    }

    /** the model version of the code (CalmWall.xml next to the model) */
    public static function code(?string $xmlFile = null): string
    {
        $xmlFile ??= __DIR__ . '/../../../../models/OPNsense/CalmWall/CalmWall.xml';
        $xml = is_file($xmlFile) ? @simplexml_load_file($xmlFile) : false;
        return $xml !== false ? trim((string)$xml->version) : '';
    }
}
