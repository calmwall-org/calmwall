<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * A change of Active Protection, run on the router as a job (Adapter\IdsJobs). Pure. A "change" job
 * restores its settings on failure; a "follow" job (after a network change or restore) has none.
 */
final class IdsJob
{
    public const RUNNING = ['queued', 'applying', 'restoring'];
    /** the settings a job changes and restores */
    public const FIELDS = ['ids_enabled', 'ids_level', 'ids_mode', 'ids_where', 'ids_fallback', 'ids_allowed'];
    /** uptime seconds a queued job may wait for its process before the cron ends it */
    public const QUEUED_FOR = 30;
    /** after the watchdog's start grace its verdict is final; it checks once a minute */
    public const LIMIT = 600 + 120;
    /** a queued Off waits this long for the engine lock, then runs anyway */
    public const OFF_WAIT = 600;

    /**
     * The queue's runner after a wait for the engine lock: run what is wanted now? Stop and Pause
     * run even beside a stuck apply; Off waits longer, its config write would race.
     * @param array{protection: bool, off: bool} $w
     */
    public static function runNow(array $w, bool $locked, int $waited): bool
    {
        return $locked || $w['protection'] || $waited >= self::OFF_WAIT;
    }

    public static function create(string $id, string $nonce, string $kind, array $want, array $settings, float $up, bool $force = false,
        bool $repair = false): array
    {
        return ['id' => $id, 'nonce' => $nonce, 'kind' => $kind, 'force' => $force, 'repair' => $repair, 'state' => 'queued', 'step' => 0,
            'want' => array_intersect_key($want, array_flip(self::FIELDS)),
            'before' => array_map('strval', array_intersect_key($settings, array_flip(self::FIELDS))),
            'created' => $up, 'cancel' => false, 'reason' => '', 'restore_reason' => '', 'seen' => false, 'now' => '',
            'summary' => self::summary($settings, $want)];
    }

    public static function running(?array $job): bool
    {
        return $job !== null && in_array($job['state'] ?? '', self::RUNNING, true);
    }

    /**
     * What the cron or the boot hook does with a job whose process is gone.
     * @return string none | expire (queued, never started: nothing changed) | recover
     */
    public static function orphan(?array $job, bool $alive, float $up, bool $boot): string
    {
        if (!self::running($job) || $alive) {
            return 'none';
        }
        if ($job['state'] === 'queued') {
            return $boot || $up < (float)$job['created'] || $up - (float)$job['created'] > self::QUEUED_FOR ? 'expire' : 'none';
        }
        return 'recover';
    }

    /**
     * The watchdog's verdict on the Suricata the change step started.
     * @param array $watch IdsWatch::facts(): result, checked
     * @param int $stepEnd wall clock at the end of the change step: older stamps do not count
     * @param bool $fallbackOn warnings only was on when the step ended: the watchdog then says
     *   "fallback" for a healthy Suricata
     * @return string wait | ok | the reason of a failure
     */
    public static function verdict(array $watch, int $stepEnd, float $waited, bool $fallbackOn = false): string
    {
        $fresh = (int)($watch['checked'] ?? 0) > $stepEnd;
        $result = (string)($watch['result'] ?? '');
        if ($fresh && ($result === 'working' || ($result === 'fallback' && $fallbackOn))) {
            return 'ok';
        }
        if ($fresh && $result === 'fallback') {
            return Text::t('Active Protection kept stopping, so the watchdog switched it to warnings only.');
        }
        if ($fresh && $result === 'given_up') {
            return Text::t('Active Protection keeps stopping.');
        }
        if ($fresh && $result === 'restarted') {
            return Text::t('Active Protection stopped while it was starting.');
        }
        if ($waited > self::LIMIT) {
            return Text::t('Active Protection did not start within %d minutes.', intdiv(self::LIMIT, 60));
        }
        return 'wait';
    }

    /** "Active Protection: Level 3 → Level 4, Block threats → Only warn me" */
    public static function summary(array $before, array $want): string
    {
        $parts = [];
        $on = fn(array $s) => in_array((string)($s['ids_enabled'] ?? '0'), ['1', 'true'], true);
        if (isset($want['ids_enabled']) && $on($want) !== $on($before)) {
            $parts[] = $on($want) ? Text::t('turned on') : Text::t('turned off');
        }
        if (isset($want['ids_level']) && (string)$want['ids_level'] !== (string)($before['ids_level'] ?? '')) {
            $parts[] = Text::t('Level %s → Level %s', (string)($before['ids_level'] ?? ''), (string)$want['ids_level']);
        }
        $mode = fn($m) => $m === 'alert' ? Text::t('Only warn me') : Text::t('Block threats');
        if (isset($want['ids_mode']) && $want['ids_mode'] !== ($before['ids_mode'] ?? '')) {
            $parts[] = $mode((string)($before['ids_mode'] ?? '')) . ' → ' . $mode((string)$want['ids_mode']);
        }
        $where = fn($w) => $w === 'wan' ? Text::t('Internet connection only') : Text::t('Home networks');
        if (isset($want['ids_where']) && $want['ids_where'] !== ($before['ids_where'] ?? '')) {
            $parts[] = $where((string)($before['ids_where'] ?? '')) . ' → ' . $where((string)$want['ids_where']);
        }
        if (isset($want['ids_allowed']) && $want['ids_allowed'] !== ($before['ids_allowed'] ?? '')) {
            $parts[] = Text::t('exceptions changed');
        }
        if (isset($want['ids_fallback']) && $want['ids_fallback'] === '0' && ($before['ids_fallback'] ?? '0') === '1') {
            $parts[] = Text::t('block threats again');
        }
        return Text::t('Active Protection: %s', $parts !== [] ? implode(', ', $parts) : Text::t('apply again'));
    }

    /**
     * The page's view of a job: the progress steps while it runs, the result with OK at the end.
     * $now: IdsStatus::view()['line'], the watchdog's line for a failure that left it not working.
     */
    public static function view(?array $job): ?array
    {
        if ($job === null) {
            return null;
        }
        $state = (string)$job['state'];
        $reason = (string)($job['reason'] ?? '');
        $now = (string)($job['now'] ?? '');
        $text = match ($state) {
            'applied' => match ((string)($job['outcome'] ?? '')) {
                'working' => Text::t('All changes are applied. Active Protection is working.'),
                'off' => Text::t('Your changes are saved. Active Protection is off.'),
                'nothing' => Text::t('Nothing needed to change.'),
                default => Text::t('All changes are applied.'),
            },
            'failed_restored' => Text::t('Sorry, your changes were not applied. The previous settings are back. Try again later.'),
            'restore_failed' => Text::t('Sorry, your changes were not applied, and the previous settings could not be put back: %s', (string)($job['restore_reason'] ?? '')),
            'follow_failed' => Text::t('The network is set up, but Active Protection did not start on it: %s', $reason),
            'cancelled' => Text::t('Active Protection is off. Your networks keep working.'),
            'restoring' => Text::t('Putting the previous settings back'),
            default => '',
        };
        $tone = match ($state) {
            'applied', 'cancelled' => 'green',
            'failed_restored' => 'amber',
            'restore_failed', 'follow_failed' => 'red',
            default => 'blue',
        };
        return ['id' => (string)$job['id'], 'kind' => (string)$job['kind'], 'state' => $state, 'step' => (int)($job['step'] ?? 0),
            'running' => self::running($job), 'seen' => !empty($job['seen']), 'tone' => $tone, 'text' => $text,
            'reason' => in_array($state, ['failed_restored', 'restore_failed'], true) ? $reason : '',
            'now' => in_array($state, ['restore_failed', 'follow_failed'], true) && $now !== '' ? Text::t('Active Protection now: %s.', $now) : '',
            'summary' => (string)($job['summary'] ?? '')];
    }

    /** a follow job that fails for the same reason as the last one the person saw: said once only */
    public static function sameFailure(?array $last, string $reason): bool
    {
        return $last !== null && ($last['kind'] ?? '') === 'follow' && ($last['state'] ?? '') === 'follow_failed'
            && !empty($last['seen']) && (string)($last['reason'] ?? '') === $reason;
    }

    /**
     * The settings a Protection page action asks for, from the current ones.
     * @param string $op set ({enabled, level, mode, where}) | allow ({sid, device, name}) | unallow ({sid}) | try_block
     * @return array|null null when the request is not valid
     */
    public static function want(string $op, array $in, array $s, int $now): ?array
    {
        $sid = (string)($in['sid'] ?? '');
        switch ($op) {
            case 'set':
                $map = ['enabled' => 'ids_enabled', 'level' => 'ids_level', 'mode' => 'ids_mode', 'where' => 'ids_where'];
                $want = [];
                foreach ($map as $from => $to) {
                    if (isset($in[$from])) {
                        $want[$to] = $from === 'enabled' ? (in_array($in[$from], [true, 1, '1', 'true'], true) ? '1' : '0') : (string)$in[$from];
                    }
                }
                return $want !== [] ? self::clean($want) : null;
            case 'allow':
            case 'unallow':
                if (!ctype_digit($sid)) {
                    return null;
                }
                $allowed = Ids::allowed($s);
                if ($op === 'allow') {
                    $allowed[(int)$sid] = ['device' => (string)preg_replace('/[^0-9a-fA-F.:]/', '', (string)($in['device'] ?? '')),
                        'time' => $now, 'name' => trim((string)($in['name'] ?? ''))];
                } else {
                    unset($allowed[(int)$sid]);
                }
                return self::clean(['ids_allowed' => Ids::storeAllowed($allowed)]);
            case 'try_block':
                return ['ids_fallback' => '0'];
        }
        return null;
    }

    /**
     * Settings written to the config for a job: only the known fields with valid values.
     * @return array|null null when a value is not valid
     */
    public static function clean(array $want): ?array
    {
        $out = [];
        foreach (array_intersect_key($want, array_flip(self::FIELDS)) as $k => $v) {
            $v = is_scalar($v) ? (string)$v : '';
            $ok = match ($k) {
                'ids_enabled', 'ids_fallback' => in_array($v, ['0', '1'], true),
                'ids_level' => in_array((int)$v, Ids::LEVELS, true) && ctype_digit($v),
                'ids_mode' => in_array($v, ['block', 'alert'], true),
                'ids_where' => in_array($v, Ids::WHERE, true),
                default => preg_match('/^[0-9A-Za-z|.:_\-\n]{0,20000}$/', $v) === 1,
            };
            if (!$ok) {
                return null;
            }
            $out[$k] = $v;
        }
        return $out;
    }
}
