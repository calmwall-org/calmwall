<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * The confirm window after a change. Pure. The caller confirms over a new connection;
 * no confirm before the deadline restores the backup, and at boot it always rolls back.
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
    public static function open(string $id, string $backup, ?string $caller, string $tag, string $summary, int $now, ?array $login = null): array
    {
        return ['id' => $id, 'backup' => $backup, 'caller' => $caller, 'tag' => $tag, 'summary' => $summary,
            'opened' => $now, 'deadline' => $now + self::length($login), 'watcher' => null,
            'dropped' => null, 'login' => $login];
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

    /**
     * @return string ok | wait (the old connections are not dropped yet: a confirm now could come
     *   over one of them) | not_pending | not_yours
     */
    public static function confirm(?array $pending, string $id, ?string $caller, string $tag, string $userTag = ''): string
    {
        if ($pending === null || !hash_equals((string)$pending['id'], $id)) {
            return 'not_pending';
        }
        if (!empty($pending['rolling_back'])) {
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

    /** may the backstop roll back now? */
    public static function due(?array $pending, int $now, bool $atBoot, bool $watcherAlive): bool
    {
        if ($pending === null) {
            return false;
        }
        if ($atBoot) {
            return true; // not confirmed before the reboot; the clock may be wrong until NTP syncs
        }
        return !$watcherAlive && $now > (int)$pending['deadline'] + self::GRACE;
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
     * Why a change cannot run now and for how long: the confirm window of the
     * last change, Active Protection starting, or another apply.
     * @param ?array $view view() of the open window
     * @param string $idsState IdsStatus state ('starting' while Suricata loads its rules)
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
