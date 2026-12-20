<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\Pending;
use OPNsense\Core\Config;

/** the confirm window, root only; its file lives in /conf so the boot hook can still roll back */
class Window
{
    public const FILE = '/conf/calmwall/pending.json';
    /** how the last window ended, for a page that still polls it (never "ok" for an undone change) */
    public const LAST = '/conf/calmwall/last-window.json';
    public const PIDFILE = '/var/run/calmwall-watch.pid';
    private const LOCK = '/var/run/calmwall-window.lock';
    /** off and the watchdog's switch with their time (mark) */
    public const MARKS = '/conf/calmwall/ids-marks.json';
    private const APPLY = '/usr/local/opnsense/scripts/calmwall/apply.php';

    public static function load(): ?array
    {
        $p = is_file(self::FILE) ? json_decode((string)file_get_contents(self::FILE), true) : null;
        return is_array($p) && isset($p['id'], $p['backup']) ? $p : null;
    }

    public static function save(array $p): bool
    {
        // never readable, not even briefly
        return RootFile::writePrivate(self::FILE . '.tmp', (string)json_encode($p), LOCK_EX) && @rename(self::FILE . '.tmp', self::FILE);
    }

    /** written before the setting, so a rollback keeps Off and watchdog switches made after its backup */
    public static function mark(array $fields): void
    {
        self::locked(function () use ($fields) {
            $m = self::marks();
            foreach ($fields as $k => $v) {
                $m[$k] = ['value' => (string)$v, 'at' => time()];
            }
            RootFile::writePrivate(self::MARKS, (string)json_encode($m), LOCK_EX);
        });
    }

    public static function marks(): array
    {
        $m = is_file(self::MARKS) ? json_decode((string)file_get_contents(self::MARKS), true) : null;
        return is_array($m) ? $m : [];
    }

    /** read, change and write the open window (only window $id when given) under one lock */
    public static function update(?string $id, callable $change): ?array
    {
        return self::locked(function () use ($id, $change) {
            $p = self::load();
            if ($p === null || ($id !== null && $p['id'] !== $id)) {
                return null;
            }
            $new = $change($p);
            return self::save($new) ? $new : $p; // not saved: not decided, the window stays as it was
        });
    }

    private static function locked(callable $fn): mixed
    {
        $lock = fopen(self::LOCK, 'c');
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            return $fn();
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    public static function clear(): void
    {
        @unlink(self::FILE);
    }

    /** $outcome: confirmed | rolled_back | rollback_failed */
    public static function close(array $p, string $outcome): void
    {
        // applied: ok, partial (not every open connection ended) or failed (the change worked only partly)
        RootFile::writePrivate(self::LAST, (string)json_encode(['id' => $p['id'], 'outcome' => $outcome, 'applied' => (string)($p['applied'] ?? ''),
            'time' => time()]), LOCK_EX);
        self::clear();
    }

    /** the window closed last, or null */
    public static function last(): ?array
    {
        $last = is_file(self::LAST) ? json_decode((string)file_get_contents(self::LAST), true) : null;
        return is_array($last) ? $last : null;
    }

    public static function outcome(string $id): ?string
    {
        $last = self::last();
        return is_array($last) && hash_equals((string)($last['id'] ?? ''), $id) ? (string)$last['outcome'] : null;
    }

    /** $idsAfter: Suricata's part of the change runs once it is confirmed (IdsJobs "follow"); null when not written */
    public static function open(string $backup, ?string $caller, string $tag, string $summary, ?array $login = null, bool $idsAfter = false): ?array
    {
        $p = Pending::open(bin2hex(random_bytes(16)), $backup, $caller, $tag, $summary, time(), IdsJobs::uptime(), $login);
        $p['ids_after'] = $idsAfter;
        if (!self::save($p)) {
            @unlink(self::FILE . '.tmp');
            return null;
        }
        exec('/usr/sbin/daemon -f -p ' . escapeshellarg(self::PIDFILE) . ' /usr/local/bin/php ' . escapeshellarg(self::APPLY)
            . ' watch ' . escapeshellarg($p['id']));
        return $p;
    }

    public static function watcherAlive(): bool
    {
        if (!is_file(self::PIDFILE)) {
            return false;
        }
        exec('/bin/pgrep -F ' . escapeshellarg(self::PIDFILE) . ' 2>/dev/null', $out, $rc);
        return $rc === 0;
    }

    /** the confirm must come over a new connection that the new rules allow; only GUI ports, SSH stays */
    public static function dropConnections(string $caller): int
    {
        $ports = array_unique(array_filter([443, 80, (int)(string)(Config::getInstance()->object()->system->webgui->port ?? 0)]));
        $n = 0;
        foreach ($ports as $port) {
            exec('/usr/bin/sockstat -46c -P tcp -p ' . (int)$port . ' 2>/dev/null', $lines);
            foreach ($lines as $line) {
                $cols = preg_split('/\s+/', trim($line));
                // USER COMMAND PID FD PROTO LOCAL FOREIGN
                if (count($cols) < 7 || !in_array($cols[4], ['tcp4', 'tcp6', 'tcp46'], true)) {
                    continue;
                }
                [$local, $foreign] = [$cols[5], $cols[6]];
                if (self::host($foreign) === $caller && self::port($local) === $port) {
                    exec('/usr/sbin/tcpdrop ' . escapeshellarg($local) . ' ' . escapeshellarg($foreign) . ' 2>/dev/null');
                    $n++;
                }
            }
            $lines = [];
        }
        exec('/sbin/pfctl -ss 2>/dev/null', $states);
        foreach ($states as $s) {
            // "all tcp 198.51.100.181:443 <- 198.51.100.189:61716   ESTABLISHED:ESTABLISHED"
            if (preg_match('/^\S+\s+tcp\s+(\S+)\s+<-\s+(\S+)\s/', $s, $m) &&
                self::host($m[2]) === $caller && in_array(self::port($m[1]), $ports, true)) {
                exec('/sbin/pfctl -k key -k ' . escapeshellarg("tcp {$m[1]} <- {$m[2]}") . ' 2>/dev/null');
            }
        }
        return $n;
    }

    /** "10.0.0.1:443", "fe80::1%vtnet1:443" (sockstat), "fe80::1[443]" (pfctl) -> address */
    public static function host(string $endpoint): string
    {
        $addr = preg_match('/^(.*)\[\d+\]$/', $endpoint, $m) ? $m[1] : substr($endpoint, 0, max(0, (int)strrpos($endpoint, ':')));
        return explode('%', $addr)[0];
    }

    public static function port(string $endpoint): int
    {
        return preg_match('/(?:\[(\d+)\]|:(\d+))$/', $endpoint, $m) ? (int)($m[1] !== '' ? $m[1] : $m[2]) : 0;
    }

    /** roll the pending change back (watcher at the deadline, cron or boot backstop) */
    public static function rollback(array $p, string $why): array
    {
        // no confirm counts from here: a page polling the restored old address must not keep the change
        $p = self::update((string)$p['id'], fn(array $q) => Pending::markRollback($q, time()));
        if ($p === null) {
            return ['status' => 'ok', 'skipped' => 'closed'];
        }
        if (!empty($p['confirmed'])) {
            self::close($p, 'confirmed'); // confirmed just before: the confirm closes it, unless it was cut off
            return ['status' => 'ok', 'skipped' => 'confirmed'];
        }
        $r = (new Restorer())->restore((string)$p['backup'], $p['caller'] ?? null, 'rollback', (string)$p['summary']);
        $end = Pending::afterRestore($p, $why, $r);
        WizardLease::afterRollback();
        // after a failed restore the setup was not put back, so the wizard must not say it was
        if ($end['outcome'] === 'rolled_back' && !empty($p['setup'])) {
            SetupLast::putBack();
        }
        // closed either way: the watcher, cron and boot must never retry a failed restore
        self::close($p, $end['outcome']);
        if (!empty($r['ids_after'])) {
            IdsJobs::start('', 'follow', [], true);
        }
        (new Events())->add($end['event'], $end['level'], 'CalmWall', $end['text'],
            json_encode(['result' => $r['status'] ?? '', 'steps' => $r['steps'] ?? []]));
        return $r;
    }
}
