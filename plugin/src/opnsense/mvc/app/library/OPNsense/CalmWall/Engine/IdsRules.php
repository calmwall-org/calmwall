<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * The nightly rule update's cron job. Pure. A per-router random time keeps routers from all
 * downloading at the same minute; it avoids the full hour and CalmWall's other night jobs.
 */
final class IdsRules
{
    public const COMMAND = 'calmwall ids_rules_update';
    public const DESCRIPTION = '[CalmWall] Protection rules update';
    /** allowed minutes per hour: never :59-:06 */
    private const WINDOWS = [3 => [17, 58], 4 => [7, 58], 5 => [7, 39]];
    /** amber when the last successful update is older than this while Active Protection is on */
    public const STALE_DAYS = 3;
    /** the fields of OPNsense's own IDS job as its IDS Apply creates it (Cron::newDailyJob) */
    public const DEFAULT_JOB = ['origin' => 'IDS', 'command' => 'ids update', 'description' => 'ids rule updates',
        'minutes' => '0', 'hours' => '0', 'days' => '*', 'months' => '*', 'weekdays' => '*', 'enabled' => '0', 'parameters' => ''];

    /**
     * Every allowed [hour, minute], without the hour of the night install ($updateHour) and of the
     * DNS list update ($updateHour + 2).
     */
    public static function slots(int $updateHour): array
    {
        $busy = [$updateHour % 24, ($updateHour + 2) % 24];
        $out = [];
        foreach (self::WINDOWS as $h => [$from, $to]) {
            if (!in_array($h, $busy, true)) {
                for ($m = $from; $m <= $to; $m++) {
                    $out[] = [$h, $m];
                }
            }
        }
        return $out;
    }

    /** this router's [hour, minute]: $at (the job's time now) while the update hour still allows it */
    public static function time(int $seed, int $updateHour, ?array $at = null): array
    {
        $slots = self::slots($updateHour);
        return $at !== null && in_array($at, $slots, true) ? $at : $slots[abs($seed) % count($slots)];
    }

    /** CalmWall's job, enabled only while Active Protection is on */
    public static function job(bool $on, int $seed, int $updateHour, ?array $at = null): array
    {
        [$h, $m] = self::time($seed, $updateHour, $at);
        return ['enabled' => $on ? '1' : '0', 'minutes' => (string)$m, 'hours' => (string)$h, 'days' => '*', 'months' => '*',
            'weekdays' => '*', 'command' => self::COMMAND, 'parameters' => '', 'description' => self::DESCRIPTION];
    }

    /** OPNsense's untouched default job, which CalmWall takes over once */
    public static function isDefault(?array $job): bool
    {
        if ($job === null) {
            return false;
        }
        foreach (self::DEFAULT_JOB as $k => $v) {
            if ((string)($job[$k] ?? '') !== $v) {
                return false;
            }
        }
        return true;
    }

    /**
     * $files stands in for $last when the person runs their own job, which does not report. Green
     * only after a real update; old means older than STALE_DAYS and than the last turn-on.
     * @return array{status: string, title: string, detail: string}|null
     */
    public static function health(bool $on, bool $ours, array $last, int $files, int $now, string $at = ''): ?array
    {
        if (!$on) {
            return null;
        }
        $ok = $ours ? (int)($last['ok'] ?? 0) : $files;
        $since = max($ok, (int)($last['on'] ?? 0));
        $error = $ours ? (string)($last['error'] ?? '') : '';
        $fresh = $since > 0 && intdiv($now - $since, 86400) < self::STALE_DAYS;
        if ($ours && $ok === 0 && ($fresh || ($since === 0 && $error === ''))) {
            // nothing to judge yet: a plan, never green; a job that stays silent for days turns amber below
            return ['status' => 'info', 'title' => $at !== '' ? Text::t('Protection rules will update tonight at %s', $at)
                : Text::t('Protection rules will update tonight'),
                'detail' => $error !== '' ? Text::t('The last try did not work: %s', $error) : Text::t('The first nightly update has not run yet.')];
        }
        if ($since === 0 && $error === '') {
            return null;
        }
        $title = $ok > 0 ? Text::t('Protection rules last updated %s', Text::time($ok)) : Text::t('Protection rules not updated yet');
        if ($fresh) {
            return ['status' => $ours ? 'ok' : 'info', 'title' => $title,
                'detail' => $ours ? Text::t('Updated every night.') : Text::t('Your own scheduled job updates them.')];
        }
        $days = intdiv($now - $since, 86400);
        return ['status' => 'warn', 'title' => $title, 'detail' => $ours
            ? ($since === 0 ? Text::t('The nightly update did not work: %s', $error)
                : Text::t('The nightly update has not worked for %d days: %s', $days, $error !== '' ? $error : Text::t('no answer')))
            : Text::t('Your own scheduled job has not updated them for %d days.', $days)];
    }
}
