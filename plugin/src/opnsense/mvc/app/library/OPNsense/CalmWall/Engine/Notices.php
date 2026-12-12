<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Update notices: reminders, not nagging. Pure, `now` passed in.
 * A skipped OPNsense security update still comes back at +3 and +7 days; Health warns from +14.
 */
final class Notices
{
    public const LATER = 3 * 86400;
    public const SECURITY_REMINDERS = [3, 7];
    public const SECURITY_HEALTH = 14;

    /** follow the rows: a new version starts fresh, a row that is gone is forgotten */
    public static function observe(array $state, array $rows, int $now): array
    {
        $out = [];
        foreach (Updates::KEYS as $key) {
            $row = $rows[$key] ?? null;
            if ($row === null) {
                continue;
            }
            $s = $state[$key] ?? null;
            if ($s === null || ($s['version'] ?? '') !== $row['version']) {
                $s = ['version' => $row['version'], 'first_seen' => $now, 'later_until' => 0, 'skipped' => '', 'reminded' => []];
            }
            $out[$key] = $s;
        }
        return $out;
    }

    /** the security reminder that is due and not yet answered (3 or 7), or null */
    private static function dueReminder(array $s, array $row, int $now): ?int
    {
        if (empty($row['security'])) {
            return null;
        }
        $due = null;
        foreach (self::SECURITY_REMINDERS as $days) {
            if ($now >= (int)$s['first_seen'] + $days * 86400 && !in_array($days, $s['reminded'] ?? [], true)) {
                $due = $days;
            }
        }
        return $due;
    }

    /** @return array[] notices for Overview: ['key', 'version', 'security', 'reminder' (days or 0)] */
    public static function visible(array $state, array $rows, int $now): array
    {
        $out = [];
        foreach (Updates::KEYS as $key) {
            $row = $rows[$key] ?? null;
            $s = $state[$key] ?? null;
            if ($row === null || $s === null) {
                continue;
            }
            $reminder = self::dueReminder($s, $row, $now);
            $quiet = $s['skipped'] === $row['version'] || $now < (int)$s['later_until'];
            if ($reminder !== null || !$quiet) {
                $out[] = ['key' => $key, 'version' => $row['version'], 'security' => !empty($row['security']),
                    'reminder' => $reminder ?? 0];
            }
        }
        return $out;
    }

    /** the dot on the Updates item: something available that was not skipped */
    public static function dot(array $state, array $rows): bool
    {
        foreach (Updates::KEYS as $key) {
            $row = $rows[$key] ?? null;
            if ($row !== null && (($state[$key]['skipped'] ?? '') !== $row['version'] || !empty($row['security']))) {
                return true;
            }
        }
        return false;
    }

    /** "Remind me later" / "Skip this version"; both also answer a due security reminder */
    public static function answer(array $state, array $rows, string $key, string $how, int $now): array
    {
        $row = $rows[$key] ?? null;
        if ($row === null || !isset($state[$key])) {
            return $state;
        }
        $s = $state[$key];
        $reminder = self::dueReminder($s, $row, $now);
        if ($reminder !== null) {
            // every reminder up to the due one is answered
            $s['reminded'] = array_values(array_filter(self::SECURITY_REMINDERS, fn($d) => $d <= $reminder));
        }
        if ($how === 'skip') {
            $s['skipped'] = $row['version'];
        } else {
            $s['later_until'] = $now + self::LATER;
        }
        $state[$key] = $s;
        return $state;
    }

    /** days the oldest OPNsense security update has been waiting; -1 when none waits */
    public static function securityWaiting(array $state, array $rows, int $now): int
    {
        $days = -1;
        foreach (['minor', 'major'] as $key) {
            $row = $rows[$key] ?? null;
            if ($row !== null && !empty($row['security'])) {
                $since = (int)($state[$key]['first_seen'] ?? $now);
                $days = max($days, intdiv(max(0, $now - $since), 86400));
            }
        }
        return $days;
    }
}
