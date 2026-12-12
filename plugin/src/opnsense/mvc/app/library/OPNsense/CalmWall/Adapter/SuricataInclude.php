<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\Core\Backend;

/**
 * OPNsense's IDS config reads every file in conf.d, so this one is there only while CalmWall
 * manages Active Protection.
 */
final class SuricataInclude
{
    public const FILE = '/usr/local/etc/suricata/conf.d/calmwall.yaml';
    public const YAML = '/usr/local/etc/suricata/suricata.yaml';
    // the command socket lets the watchdog tell a hung Suricata from a working one
    public const TEXT = "%YAML 1.1\n---\n# CalmWall: the command socket for its Active Protection watchdog\nunix-command:\n"
        . "  enabled: yes\n  filename: " . IdsWatch::SOCKET . "\n";

    /** false when the file could not be written or removed */
    public static function sync(bool $managed): bool
    {
        if (!$managed) {
            if (is_file(self::FILE) && !@unlink(self::FILE)) {
                return false;
            }
            // Suricata does not start while its config names a missing file: OPNsense writes the config again
            if (str_contains((string)@file_get_contents(self::YAML), self::FILE)) {
                (new Backend())->configdRun('template reload OPNsense/IDS');
            }
            return true;
        }
        return @file_get_contents(self::FILE) === self::TEXT || self::write(self::FILE);
    }

    /**
     * While Active Protection is on: the file is there and named in suricata.yaml.
     * Returns null (nothing to do), 'written', 'reloaded' or 'failed'.
     */
    public static function restore(string $file = self::FILE, string $yaml = self::YAML, ?callable $reload = null): ?string
    {
        $wrote = is_file($file) ? null : self::write($file);
        if ($wrote === false) {
            return 'failed';
        }
        if (str_contains((string)@file_get_contents($yaml), $file)) {
            return $wrote ? 'written' : null;
        }
        ($reload ?? fn() => (new Backend())->configdRun('template reload OPNsense/IDS'))();
        return str_contains((string)@file_get_contents($yaml), $file) ? 'reloaded' : 'failed';
    }

    private static function write(string $file): bool
    {
        $dir = dirname($file);
        return (is_dir($dir) || @mkdir($dir, 0755, true)) && @file_put_contents($file, self::TEXT) !== false && @chmod($file, 0644);
    }
}
