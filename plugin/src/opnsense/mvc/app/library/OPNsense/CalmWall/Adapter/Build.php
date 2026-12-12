<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

/**
 * Only test builds ("test" in the version file) honour the test files under /conf/calmwall; a
 * release package ignores them and Health reports them.
 */
final class Build
{
    public const VERSION_FILE = '/usr/local/opnsense/version/calmwall';

    public static function test(string $file = self::VERSION_FILE): bool
    {
        $v = json_decode((string)@file_get_contents($file), true);
        return is_array($v) && ($v['product_build'] ?? '') === 'test';
    }
}
