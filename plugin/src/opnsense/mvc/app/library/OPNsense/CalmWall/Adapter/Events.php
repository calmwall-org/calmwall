<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\Secrets;
use OPNsense\CalmWall\Engine\Text;

/**
 * Event log as JSON lines outside config.xml, so an event never creates a config revision and is
 * not part of snapshots or rollbacks.
 */
class Events
{
    public const FILE = '/var/db/calmwall/events.log';
    public const MAX_EVENTS = 1000;
    /** events a device on the network can cause in numbers; they make room first when the log is full */
    public const FROM_DEVICES = ['threat.ip_contact', 'threat.blocked'];

    private string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? self::FILE;
    }

    /**
     * @param string $type e.g. network.created, network.changed, network.deleted, config.apply_failed
     * @param string $severity info|warning|error
     */
    public function add(string $type, string $severity, string $source, string $message, string $details = ''): array
    {
        $event = [
            'id' => bin2hex(random_bytes(8)),
            'time' => time(),
            'type' => $type,
            'severity' => $severity,
            'source' => $source,
            'message' => Secrets::mask($message),
            'details' => Secrets::mask($details),
        ];
        // /var may be a RAM disk cleared on reboot; best effort, a failure never fails an apply
        if (!RootFile::privateDir(dirname($this->file))) {
            return $event;
        }
        $old = umask(077);
        $fh = @fopen($this->file, 'c+');
        umask($old);
        @chmod($this->file, 0600); // also a log written before this rule
        if ($fh === false) {
            return $event;
        }
        flock($fh, LOCK_EX);
        $lines = array_filter(explode("\n", stream_get_contents($fh)));
        $lines[] = json_encode($event);
        $lines = self::trim($lines, self::MAX_EVENTS);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, implode("\n", $lines) . "\n");
        flock($fh, LOCK_UN);
        fclose($fh);
        return $event;
    }

    /**
     * A device flooding the log must not push out a failed update, a rollback or a protection change.
     * @param list<string> $lines JSON lines, oldest first
     */
    public static function trim(array $lines, int $max): array
    {
        $lines = array_values($lines);
        $excess = count($lines) - $max;
        if ($excess <= 0) {
            return $lines;
        }
        $isDevice = fn($line) => in_array(json_decode($line, true)['type'] ?? '', self::FROM_DEVICES, true);
        $devices = count(array_filter($lines, $isDevice));
        // only a flood (over half the log) drops device events first; else the oldest lines go
        foreach ($lines as $i => $line) {
            if ($excess === 0 || $devices <= intdiv($max, 2)) {
                break;
            }
            if ($isDevice($line)) {
                unset($lines[$i]);
                $excess--;
                $devices--;
            }
        }
        return array_slice(array_values($lines), -$max);
    }

    /**
     * One event per hour when a log grew faster than it is read and $bytes of it were skipped.
     * @return int the hour of the last such event (kept by the caller)
     */
    public static function skipped(self $log, int $bytes, int $lastHour, string $what): int
    {
        $hour = intdiv(time(), 3600);
        if ($bytes > 0 && $hour !== $lastHour) {
            $log->add('protection.log_skipped', 'warning', 'CalmWall', Text::t(
                'The %s log grew too fast: %d MB were not checked for threats. A device may be flooding the network.',
                $what, max(1, intdiv($bytes, 1048576))));
            return $hour;
        }
        return $lastHour;
    }

    /** newest first */
    public function latest(int $limit = 50): array
    {
        if (!is_readable($this->file)) {
            return [];
        }
        $lines = @file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }
        $events = [];
        foreach (array_reverse($lines) as $line) {
            $event = json_decode($line, true);
            if (is_array($event)) {
                $events[] = $event;
            }
            if (count($events) >= $limit) {
                break;
            }
        }
        return $events;
    }
}
