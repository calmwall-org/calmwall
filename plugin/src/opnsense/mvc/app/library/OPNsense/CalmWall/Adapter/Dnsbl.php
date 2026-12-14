<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\FilterCount;
use OPNsense\CalmWall\Engine\Filters;

/**
 * the DNS filter lists as Unbound has them; Unbound loads a new file lazily, so only its own log
 * line says the lists are in use; the file time alone does not
 */
final class Dnsbl
{
    public const FILE = '/var/unbound/data/dnsbl.json';
    private const COUNT_CACHE = '/var/run/calmwall-dnsbl-count';
    private const POLICY_CACHE = '/var/run/calmwall-dnsbl-policies';
    private const APPLIED = '/var/run/calmwall-dnsbl-applied';
    /** names per policy, streamed: each name opens a "[", and one list of a policy is enough to count it */
    private const POLICY_COUNT = "/usr/bin/tr -d '{}\"]' < %s | /usr/bin/tr ',' '\\n'"
        . " | /usr/bin/awk -F: '/\\[/ {i++} $1 == \"idx\" && s[$2] != i {s[$2] = i; n[$2]++} END {for (k in n) print n[k], k}'";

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

    /**
     * the count lines (FilterCount::line) for the levels these networks use; null subnet = no line;
     * 'pending' is true while a line waits for the new list or its count
     */
    public static function countLines(array $wanted, array $sources): array
    {
        if (array_filter(array_column($wanted, 0)) === []) {
            return array_map(fn() => null, $wanted) + ['pending' => false];
        }
        $f = self::facts();
        $state = Filters::listsState($f['built'], $f['loaded'], $f['broken'], time());
        $cache = json_decode((string)@file_get_contents(self::POLICY_CACHE), true);
        $key = self::fileKey();
        $saved = [];
        foreach (Filters::desired($sources) as $k => $p) {
            if (!str_starts_with($k, 'dnsbl:block:')) {
                $saved[] = ['nets' => explode(',', $p['fields']['source_nets']), 'from' => Filters::builtFrom($p['fields'])];
            }
        }
        $out = ['pending' => false];
        foreach ($wanted as $k => [$subnet, $with]) {
            if ($subnet === null) {
                $out[$k] = null;
                continue;
            }
            [$out[$k], $wait] = FilterCount::line($state, is_array($cache) ? $cache : null, $key, $subnet,
                FilterCount::forSubnet($saved, $subnet)['from'] ?? null, $f['built'], $with);
            $out['pending'] = $out['pending'] || $wait;
        }
        return $out;
    }

    /** Executor: an apply rebuilds the list file; a file older than this was built from earlier settings */
    public static function markApply(): void
    {
        @touch(self::APPLIED);
    }

    /** the minute job (root): counts the names per policy once per list file; the page only reads the result */
    public static function countPolicies(): string
    {
        $key = self::fileKey();
        if ($key === '') {
            return 'none';
        }
        if (time() - (int)$key < 10) {
            return 'wait'; // the file may still be written
        }
        $cache = json_decode((string)@file_get_contents(self::POLICY_CACHE), true);
        if (($cache['key'] ?? '') === $key && ($cache['v'] ?? 0) === 2) {
            return 'cached';
        }
        $policies = self::countFile(self::FILE);
        if (self::fileKey() !== $key) {
            return 'changed';
        }
        if ($policies !== null) {
            // the settings each policy has now; unknown when an apply came after this file was built
            clearstatcache(true, self::APPLIED);
            $stale = (int)@filemtime(self::APPLIED) > (int)$key;
            $mdl = new \OPNsense\Unbound\Unbound();
            foreach ($policies as $uuid => $p) {
                $node = $stale ? null : $mdl->getNodeByReference('dnsbl.blocklist.' . $uuid);
                $policies[$uuid]['from'] = $node !== null ? Filters::builtFrom(Facts::dnsblFields($node)) : null;
            }
        }
        $tmp = self::POLICY_CACHE . '.tmp';
        if (@file_put_contents($tmp, json_encode(['v' => 2, 'key' => $key, 'policies' => $policies])) === false || !@rename($tmp, self::POLICY_CACHE)) {
            return 'error';
        }
        return $policies === null ? 'failed' : 'counted';
    }

    /** "mtime size" of the list file; '' without one */
    private static function fileKey(): string
    {
        clearstatcache(true, self::FILE);
        $st = @stat(self::FILE);
        return $st !== false && $st['size'] > 0 ? $st['mtime'] . ' ' . $st['size'] : '';
    }

    /** CalmWall's filter policies in a list file with their names; null when it cannot be counted */
    public static function countFile(string $file): ?array
    {
        exec('/usr/bin/timeout 300 /bin/sh -c ' . escapeshellarg(sprintf(self::POLICY_COUNT, escapeshellarg($file))) . ' 2>/dev/null', $out, $rc);
        return $rc === 0 ? FilterCount::policies(implode("\n", $out), self::config($file)) : null;
    }

    /** the file's policies part, written after the names */
    private static function config(string $file): ?array
    {
        $f = @fopen($file, 'rb');
        if ($f === false) {
            return null;
        }
        fseek($f, -min(1 << 20, (int)fstat($f)['size']), SEEK_END);
        $tail = rtrim((string)stream_get_contents($f));
        fclose($f);
        $at = strrpos($tail, '},"config":');
        $config = $at === false ? null : json_decode(substr($tail, $at + 11, -1), true);
        return is_array($config) ? $config : null;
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
