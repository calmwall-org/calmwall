<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\Configd;
use OPNsense\CalmWall\Engine\IdsRules;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;

/** the nightly rule update of Active Protection (Engine\IdsRules decides); root only */
class RuleUpdates
{
    /** this router's random number for the update time, chosen once */
    public const SEED = '/conf/calmwall/ids-time';
    /** the last runs of CalmWall's job: {"ok": time, "tried": time, "error": text, "on": since when Suricata runs} */
    public const LAST = '/conf/calmwall/ids-rules.json';
    private const RULES = '/usr/local/etc/suricata/opnsense.rules';
    // the nightly job runs as nobody, so any local user can start it: at most one download in this time
    private const GAP = 12 * 3600;
    private const LOCK = '/var/run/calmwall-rules.lock';

    public static function seed(): int
    {
        $v = @file_get_contents(self::SEED);
        if ($v === false || !ctype_digit(trim($v))) {
            $v = (string)random_int(0, 1000000);
            RootFile::writePrivate(self::SEED, $v);
        }
        return (int)$v;
    }

    public static function last(): array
    {
        $last = is_file(self::LAST) ? json_decode((string)file_get_contents(self::LAST), true) : null;
        return is_array($last) ? $last : [];
    }

    /** newest rule file: the only trace of an update by a user's own job */
    public static function filesTime(): int
    {
        $newest = 0;
        foreach (glob(self::RULES . '/*.rules') ?: [] as $f) {
            $newest = max($newest, (int)@filemtime($f));
        }
        return $newest;
    }

    /** skipped while CalmWall changes or updates something: the next night tries again */
    public static function update(bool $busy): array
    {
        $lock = $busy ? false : @fopen(self::LOCK, 'c');
        // a call while a download runs, or within the gap, is skipped; the try is written before the download
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['status' => 'ok', 'skipped' => true];
        }
        try {
            $last = self::last();
            $since = time() - (int)($last['tried'] ?? 0);
            if ($since >= 0 && $since < self::GAP) {
                return ['status' => 'ok', 'skipped' => true];
            }
            RootFile::writePrivate(self::LAST, (string)json_encode(['tried' => time()] + $last), LOCK_EX);
            return self::download();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function download(): array
    {
        $answer = (string)(new Backend())->configdRun('ids update', false, 1800);
        $problem = Configd::problem('ids update', $answer);
        self::record($problem);
        if ($problem !== null) {
            (new Events())->add('protection.ids_rules_failed', 'warning', 'CalmWall',
                Text::t('The nightly update of the Active Protection rules did not work: %s', $problem));
        }
        return ['status' => $problem === null ? 'ok' : 'failed', 'message' => $problem ?? ''];
    }

    /** a download of the rules ran: the nightly one, or the one of an apply that added rule sets */
    public static function record(?string $problem): void
    {
        $last = self::last();
        $last['tried'] = time();
        $last['error'] = $problem ?? '';
        if ($problem === null) {
            $last['ok'] = time();
        }
        RootFile::writePrivate(self::LAST, (string)json_encode($last), LOCK_EX);
    }

    /** since when Suricata runs: rules are not called old on the day it is turned on again */
    public static function running(bool $on): void
    {
        $last = self::last();
        if ($on !== !empty($last['on'])) {
            $last['on'] = $on ? time() : 0;
            RootFile::writePrivate(self::LAST, (string)json_encode($last), LOCK_EX);
        }
    }

    /** on removal the job runs OPNsense's own "ids update" again: CalmWall's command goes too */
    public static function giveBack(): void
    {
        $changed = false;
        $config = Config::getInstance();
        $config->lock();
        try {
            $cron = new \OPNsense\Cron\Cron();
            foreach ($cron->jobs->job->iterateItems() as $node) {
                if ((string)$node->command === IdsRules::COMMAND) {
                    $node->command = IdsRules::DEFAULT_JOB['command'];
                    $node->description = IdsRules::DEFAULT_JOB['description'];
                    $node->origin = IdsRules::DEFAULT_JOB['origin'];
                    $changed = true;
                }
            }
            if ($changed) {
                $cron->serializeToConfig(false, true);
                $config->save();
            }
        } finally {
            $config->unlock();
        }
        if ($changed) {
            $b = new Backend();
            $b->configdRun('template reload OPNsense/Cron');
            $b->configdRun('cron restart');
        }
    }
}
