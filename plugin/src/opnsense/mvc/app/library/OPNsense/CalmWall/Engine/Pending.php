<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * the confirm window after a change; pure; the caller confirms over a new connection;
 * no confirm before the deadline restores the backup, and at boot it always rolls back
 */
final class Pending
{
    public const WINDOW = 120;
    /** the router login changed: a new login of the same user confirms */
    public const LOGIN_WINDOW = 300;
    /** the watcher drops the caller's GUI connections this long after the window opened */
    public const DROP_AFTER = 3;
    /** the cron backstop acts when the watcher is gone and the deadline passed by this much */
    public const GRACE = 20;
    /** $login ['user' => hash]: the router login changed, so only a new login of that user confirms */
    public static function open(string $id, string $backup, ?string $caller, string $tag, string $summary, int $now, float $up, ?array $login = null): array
    {
        return ['id' => $id, 'backup' => $backup, 'caller' => $caller, 'tag' => $tag, 'summary' => $summary,
            'opened' => $now, 'deadline' => $now + self::length($login), 'up_deadline' => $up + self::length($login),
            'watcher' => null, 'dropped' => null, 'login' => $login];
    }

    /** seconds left, counted on uptime so a clock step neither ends nor stretches the window */
    public static function left(array $pending, float $up, int $now): float
    {
        // uptime below the opening's means a restart in between: only the wall clock still counts
        $sameBoot = isset($pending['up_deadline']) && $up >= (float)$pending['up_deadline'] - self::length($pending['login'] ?? null);
        return $sameBoot ? (float)$pending['up_deadline'] - $up : (float)((int)$pending['deadline'] - $now);
    }

    public static function length(?array $login): int
    {
        return $login !== null ? self::LOGIN_WINDOW : self::WINDOW;
    }

    /** the same OPNsense user in a new session (a new login), after the old sessions were ended */
    public static function newLogin(?array $pending, string $tag, string $userTag): bool
    {
        $login = $pending['login'] ?? null;
        return is_array($login) && $userTag !== '' && !empty($pending['dropped'])
            && hash_equals((string)($login['user'] ?? ''), $userTag) && !hash_equals((string)$pending['tag'], $tag);
    }

    /** $left: seconds of the window left; a confirm after the deadline waits for the rollback */
    public static function confirm(?array $pending, string $id, ?string $caller, string $tag, string $userTag = '', float $left = 1.0): string
    {
        if ($pending === null || !hash_equals((string)$pending['id'], $id)) {
            return 'not_pending';
        }
        if (!empty($pending['rolling_back']) || $left <= 0) {
            return 'wait'; // the old state is coming back: the old address answers again, but proves nothing
        }
        if (!empty($pending['login'])) {
            // only a new login proves the new login works; the old session cannot confirm
            return self::newLogin($pending, $tag, $userTag) ? 'ok' : (empty($pending['dropped']) ? 'wait' : 'not_yours');
        }
        if ((string)$pending['caller'] !== (string)$caller || !hash_equals((string)$pending['tag'], $tag)) {
            return 'not_yours';
        }
        if (empty($pending['dropped'])) {
            return 'wait';
        }
        return 'ok';
    }

    /** the event of a rollback: neutral, it cannot know why nobody confirmed */
    public static function rollbackText(array $pending, string $why): string
    {
        $summary = (string)$pending['summary'];
        if ($why === 'boot') {
            return Text::t('Undone after a restart: %s. The change was not confirmed before the router restarted.', $summary);
        }
        return Text::t('Undone automatically: %s. It was not confirmed within %d minutes.', $summary,
            intdiv(self::length($pending['login'] ?? null), 60));
    }

    /** how a rollback ends after its restore: the window's outcome and its event */
    public static function afterRestore(array $pending, string $why, array $restore): array
    {
        if (($restore['status'] ?? '') === 'ok') {
            return ['outcome' => 'rolled_back', 'event' => 'config.rolled_back', 'level' => 'warning',
                'text' => self::rollbackText($pending, $why)];
        }
        return ['outcome' => 'rollback_failed', 'event' => 'config.rollback_failed', 'level' => 'error',
            'text' => self::rollbackFailedText($pending, $why)];
    }

    /** the change may still be in place */
    private static function rollbackFailedText(array $pending, string $why): string
    {
        $summary = rtrim((string)$pending['summary'], '.');
        if ($why === 'boot') {
            return Text::t('Not undone after a restart: %s. It was not confirmed before the router restarted, but putting back the backup failed. Restore the last backup on the Backups page. If that fails too, restart the router.', $summary);
        }
        return Text::t('Not undone: %s. It was not confirmed within %d minutes, but putting back the backup failed. Restore the last backup on the Backups page. If that fails too, restart the router.', $summary,
            intdiv(self::length($pending['login'] ?? null), 60));
    }

    /** the window could not be written, so the change was undone at once instead of waiting */
    public static function notWritten(string $summary, bool $undone): string
    {
        return $undone
            ? Text::t('Undone at once: %s. The router could not save its confirm window, so the change could not wait for your confirm. Check that the router has free disk space, then try again.', $summary)
            : Text::t('Not confirmed and not undone: %s. The router could not save its confirm window, and putting back the backup failed too. Restore the last backup on the Backups page.', $summary);
    }

    /** may the backstop roll back now? */
    public static function due(?array $pending, float $left, bool $atBoot, bool $watcherAlive): bool
    {
        if ($pending === null) {
            return false;
        }
        if ($atBoot) {
            return true; // not confirmed before the reboot; the clock may be wrong until NTP syncs
        }
        return !$watcherAlive && $left < -self::GRACE;
    }

    /** under the window's lock: a confirmed window is never rolled back, one rolling back is never confirmed */
    public static function markRollback(array $pending, int $now): array
    {
        return empty($pending['confirmed']) ? $pending + ['rolling_back' => $now] : $pending;
    }

    /** what a reloaded page of the same caller needs to keep checking; others only see that one runs */
    public static function view(?array $pending, ?string $caller, string $tag, int $now, string $userTag = ''): ?array
    {
        if ($pending === null) {
            return null;
        }
        $mine = ((string)$pending['caller'] === (string)$caller && hash_equals((string)$pending['tag'], $tag))
            || (is_array($pending['login'] ?? null) && $userTag !== '' && hash_equals((string)$pending['login']['user'], $userTag));
        return ['id' => $mine ? $pending['id'] : null, 'mine' => $mine, 'summary' => $pending['summary'],
            'failed_step' => $mine ? (string)($pending['failed_step'] ?? '') : '', 'warning' => $mine ? (string)($pending['warning'] ?? '') : '',
            'deadline' => (int)$pending['deadline'], 'left' => max(0, (int)$pending['deadline'] - $now),
            'login' => !empty($pending['login']) ? ['new' => self::newLogin($pending, $tag, $userTag), 'code' => !empty($pending['login']['code'])] : null];
    }

    /**
     * why a change cannot run now and for how long: the confirm window of the
     * last change, Active Protection starting, or another apply
     */
    public static function busyText(?array $view, string $idsState = ''): string
    {
        if ($view !== null) {
            $left = (int)$view['left'];
            return Text::t('A change is waiting for your confirmation (%s left). Try again after that.',
                sprintf('%d:%02d', intdiv($left, 60), $left % 60));
        }
        if ($idsState === 'starting') {
            return Text::t('Active Protection is restarting (usually up to 3 minutes). Your internet keeps working; try again after that.');
        }
        return Text::t('Another change is being applied right now (usually under a minute). Try again after that.');
    }
}
