<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

/**
 * The DNS filter lists as Unbound has them. Unbound loads a new file lazily, so only its own log
 * line says the lists are in use; the file time alone does not.
 */
final class Dnsbl
{
    public const FILE = '/var/unbound/data/dnsbl.json';
    private const COUNT_CACHE = '/var/run/calmwall-dnsbl-count';

    /** @return array{built: int, loaded: int, broken: bool, entries: int} (entries: names in the lists Unbound loaded last) */
    public static function facts(): array
    {
        $built = @filesize(self::FILE) > 0 ? (int)filemtime(self::FILE) : 0;
        $pid = (int)trim((string)@file_get_contents('/var/run/unbound.pid'));
        $files = Logs::recent('resolver', 2);
        $loaded = $failed = $entries = 0;
        if ($pid > 0 && $files !== []) {
            $out = (string)shell_exec('/usr/bin/timeout -f 5 /usr/bin/grep -hE '
                . escapeshellarg("unbound $pid - .*dnsbl_module: (blocklist loaded|unable to parse)") . ' '
                . implode(' ', array_map('escapeshellarg', $files)) . ' 2>/dev/null');
            foreach (preg_split('/\n/', trim($out), -1, PREG_SPLIT_NO_EMPTY) as $line) {
                $t = preg_match('/^<\d+>1 (\S+) /', $line, $m) ? strtotime($m[1]) : false;
                if ($t === false) {
                    continue;
                }
                if (str_contains($line, 'blocklist loaded')) {
                    if ($t >= $loaded) {
                        $loaded = $t;
                        $entries = preg_match('/length is (\d+)/', $line, $n) ? (int)$n[1] : 0;
                    }
                } else {
                    $failed = max($failed, $t);
                }
            }
        }
        // the load line may be in an older log file: a list file older than the running Unbound,
        // with dnsbl.size written after its start (only a good load writes it), is the one in use
        $size = dirname(self::FILE) . '/dnsbl.size';
        $age = $pid > 0 ? trim((string)shell_exec('/bin/ps -o etimes= -p ' . $pid . ' 2>/dev/null')) : '';
        $started = ctype_digit($age) ? time() - (int)$age : 0;
        if ($loaded === 0 && $built > 0 && $started >= $built && (int)@filemtime($size) >= $started - 5) {
            $loaded = $started;
            $entries = (int)trim((string)@file_get_contents($size));
        }
        // a future file time proves nothing: unless the loaded count matches, this file still waits
        // for its load, so date it now (loading, not "no list")
        if ($loaded > 0 && $built > time() + 60 && self::fileEntries($built) !== (int)trim((string)@file_get_contents($size))) {
            $built = time();
        }
        return ['built' => $built, 'loaded' => $loaded, 'broken' => $failed > $loaded, 'entries' => $entries];
    }

    /** names in the list file: one "name":[{"bl": per name in its data part; counted once per file */
    private static function fileEntries(int $built): int
    {
        $key = $built . ' ' . (int)@filesize(self::FILE);
        $cache = explode("\n", (string)@file_get_contents(self::COUNT_CACHE));
        if (($cache[0] ?? '') === $key && ctype_digit($cache[1] ?? '')) {
            return (int)$cache[1];
        }
        $n = (int)trim((string)shell_exec('/usr/bin/timeout -f 20 /usr/bin/grep -oF ' . escapeshellarg('":[{"bl":') . ' '
            . escapeshellarg(self::FILE) . ' 2>/dev/null | /usr/bin/wc -l'));
        @file_put_contents(self::COUNT_CACHE, "$key\n$n");
        return $n;
    }
}
