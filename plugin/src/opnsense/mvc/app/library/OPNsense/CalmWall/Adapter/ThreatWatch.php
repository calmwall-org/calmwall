<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Ip4;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\CalmWall\Engine\Threats;

/**
 * Events "a device tried to reach a known threat address": the threat rules are the only CalmWall
 * rules that log, found in the filter log by their pf label in /tmp/rules.debug.
 */
class ThreatWatch
{
    public const STATE = '/var/db/calmwall/threatwatch.json';
    private const RULES = '/tmp/rules.debug';
    /** read at most this much new log per run (a flood must not stall the cron) */
    private const MAX_BYTES = 4 * 1048576;

    private const LOCK = '/var/db/calmwall/threatwatch.lock';

    public static function watch(): int
    {
        // a slow run must not overlap the next minute's (same offset, same state file)
        $lock = self::lock();
        if ($lock === null) {
            return 0;
        }
        try {
            return self::run();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return resource|null */
    private static function lock()
    {
        $dir = dirname(self::LOCK);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }
        $fh = @fopen(self::LOCK, 'c');
        if ($fh === false) {
            return null;
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return null;
        }
        return $fh;
    }

    private static function run(): int
    {
        $state = self::state();
        $labels = self::labels();
        $file = Logs::today('filter');
        if ($file === '' || $labels === []) {
            self::save(['file' => $file, 'offset' => $file !== '' ? (int)@filesize($file) : 0] + $state);
            return 0;
        }
        $hits = [];
        $skipped = 0;
        $prev = (string)($state['file'] ?? '');
        if ($prev !== '' && $prev !== $file && is_file($prev)) {
            // a new day: first the end of yesterday's file, written after the last run
            self::read($prev, (int)($state['offset'] ?? 0), $labels, $hits, $skipped);
        }
        $offset = self::read($file, $prev === $file ? (int)($state['offset'] ?? 0) : 0, $labels, $hits, $skipped);
        $networks = (new CalmWall())->networksArray();
        foreach ($hits as &$h) {
            $h['network'] = self::networkOf($h['src'], $networks);
        }
        unset($h);
        $tables = [];
        [$events, $seen, $over] = Threats::events($hits, function (string $ip) use (&$tables): array {
            $ids = [];
            foreach (Threats::LISTS as $id => [, , , $alias, , $kind]) {
                if ($kind !== 'threat') {
                    continue;
                }
                $tables[$alias] ??= Ip4::ranges(self::table($alias));
                if (Ip4::inRanges($tables[$alias], $ip)) {
                    $ids[] = $id;
                }
            }
            return $ids;
        }, $state['seen'] ?? [], $hits !== [] ? DeviceNames::byIp() : []);
        $log = new Events();
        foreach ($events as $e) {
            $log->add('threat.ip_contact', 'warning', $e['network'], $e['message']);
        }
        if ($over > 0) {
            $log->add('threat.ip_contact', 'warning', '', Text::n('%d more contact with known threat addresses was blocked and not listed one by one.',
                '%d more contacts with known threat addresses were blocked and not listed one by one.', $over));
        }
        $skippedHour = Events::skipped($log, $skipped, (int)($state['skipped_hour'] ?? 0), Text::t('firewall'));
        self::save(['file' => $file, 'offset' => $offset, 'seen' => $seen, 'skipped_hour' => $skippedHour]);
        return count($events);
    }

    /** threat-rule lines of $file from $offset on (at most MAX_BYTES) into $hits; returns the new offset */
    private static function read(string $file, int $offset, array $labels, array &$hits, int &$skipped): int
    {
        $size = (int)@filesize($file);
        if ($offset > $size) {
            $offset = 0; // rotated or truncated
        }
        if ($size - $offset > self::MAX_BYTES) {
            $skipped += $size - $offset - self::MAX_BYTES;
            $offset = $size - self::MAX_BYTES;
        }
        $fh = @fopen($file, 'r');
        if ($fh === false) {
            return $offset;
        }
        fseek($fh, $offset);
        while (($line = fgets($fh)) !== false) {
            $hit = self::parse($line, $labels);
            if ($hit !== null) {
                $hits[] = $hit;
            }
        }
        $offset = (int)ftell($fh);
        fclose($fh);
        return $offset;
    }

    /** a filterlog line of one of the threat rules -> ['time', 'src', 'dst'] (IPv4; the lists are IPv4) */
    public static function parse(string $line, array $labels): ?array
    {
        if (!preg_match('/^<\d+>1 (\S+) \S+ filterlog \S+ - \[[^\]]*\] (.*)$/', rtrim($line), $m)) {
            return null;
        }
        $f = explode(',', $m[2]);
        if (count($f) < 20 || !isset($labels[$f[3]]) || $f[6] !== 'block' || $f[8] !== '4') {
            return null;
        }
        return ['time' => (int)strtotime($m[1]), 'src' => $f[18], 'dst' => $f[19]];
    }

    /** pf labels of the CalmWall threat rules: label => description */
    public static function labels(string $rulesFile = self::RULES): array
    {
        $out = [];
        $text = $rulesFile === self::RULES ? RootFile::read($rulesFile) : @file_get_contents($rulesFile);
        foreach (explode("\n", (string)$text) as $line) {
            if (preg_match('/label\s+"([^"]+)"\s*#\s*(.*\[CalmWall\].*block known threat addresses.*)$/', $line, $m)) {
                $out[$m[1]] = trim($m[2]);
            }
        }
        return $out;
    }

    private static function table(string $alias): array
    {
        $text = (string)@file_get_contents("/var/db/aliastables/$alias.txt");
        return $text === '' ? [] : explode("\n", trim($text));
    }

    private static function networkOf(string $ip, array $networks): string
    {
        foreach ($networks as $net) {
            $parsed = Ip4::parseCidr((string)$net['subnet']);
            if ($parsed !== null && Ip4::contains($parsed[0], $parsed[1], $ip)) {
                return (string)$net['name'];
            }
        }
        return '';
    }

    private static function state(): array
    {
        $data = @file_get_contents(self::STATE);
        $state = $data !== false ? json_decode($data, true) : null;
        return is_array($state) ? $state : [];
    }

    private static function save(array $state): void
    {
        RootFile::writePrivate(self::STATE, (string)json_encode($state), LOCK_EX);
    }
}
