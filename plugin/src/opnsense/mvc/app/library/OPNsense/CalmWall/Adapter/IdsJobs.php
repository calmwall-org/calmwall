<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\IdsJob;
use OPNsense\CalmWall\Engine\IdsStatus;
use OPNsense\CalmWall\Engine\Pending;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Config;

/**
 * The Protection job and the queue of Off / Stop / Pause waiting for the engine lock. The job holds
 * that lock only while it changes something, never while it waits for the watchdog's verdict.
 */
class IdsJobs
{
    public const FILE = '/conf/calmwall/ids-job.json';
    public const ALIVE = '/var/run/calmwall-ids-job.lock';
    /** what waits for the engine lock: {"protection": bool, "off": bool}; survives a restart */
    public const WANTED = '/conf/calmwall/wanted.json';
    /** Suricata's part of a confirmed change waits for the running job or window; the cron starts it */
    private const FOLLOW = '/conf/calmwall/ids-follow-wanted';
    /** around the job file and the settings it writes, so Off always wins over a job's write */
    private const GUARD = '/var/run/calmwall-ids-job-file.lock';
    private const RUNNER = '/var/run/calmwall-protection-wait.lock';
    private const APPLY = '/usr/local/opnsense/scripts/calmwall/apply.php';
    private const POLL = 5;
    /** a restore waits this long for the engine lock, then runs anyway (a restore beats a lock) */
    private const RESTORE_WAIT = 900;

    public static function load(): ?array
    {
        $job = is_file(self::FILE) ? json_decode((string)file_get_contents(self::FILE), true) : null;
        return is_array($job) && isset($job['id'], $job['state']) ? $job : null;
    }

    private static function save(array $job): void
    {
        RootFile::writePrivate(self::FILE . '.tmp', (string)json_encode($job), LOCK_EX);
        rename(self::FILE . '.tmp', self::FILE);
    }

    /** seconds since boot: never jumps with the clock */
    public static function uptime(): float
    {
        return hrtime(true) / 1e9;
    }

    private static function guarded(callable $fn)
    {
        $h = fopen(self::GUARD, 'ce');
        flock($h, LOCK_EX);
        try {
            return $fn();
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** the job's process holds ALIVE */
    public static function alive(): bool
    {
        $h = @fopen(self::ALIVE, 'ce');
        if ($h === false) {
            return false;
        }
        $free = flock($h, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($h, LOCK_UN);
        }
        fclose($h);
        return !$free;
    }

    public static function active(): bool
    {
        return IdsJob::running(self::load());
    }

    /** the page's view: the job and what waits for the engine lock */
    public static function view(): array
    {
        return ['job' => IdsJob::view(self::load()), 'queued' => self::wanted()];
    }

    /** one job at a time, the same nonce gives the same job, never while a confirm is pending */
    public static function start(string $nonce, string $kind, array $want, bool $force = false, bool $repair = false): array
    {
        return self::guarded(function () use ($nonce, $kind, $want, $force, $repair) {
            $job = self::load();
            if ($job !== null && $nonce !== '' && hash_equals((string)($job['nonce'] ?? ''), $nonce)) {
                return ['status' => 'started', 'job' => IdsJob::view($job)];
            }
            $later = IdsJob::running($job) ? ['status' => 'running', 'job' => IdsJob::view($job)]
                : (($p = Window::load()) !== null ? ['status' => 'pending', 'message' => Pending::busyText(Pending::view($p, null, '', time()))] : null);
            if ($later !== null) {
                if ($kind === 'follow') {
                    // a later follow keeps what an earlier one still owed
                    $owed = self::owedFollow();
                    RootFile::writePrivate(self::FOLLOW, (string)json_encode(['force' => $force || $owed['force'],
                        'repair' => $repair || $owed['repair']]));
                }
                return $later;
            }
            if ($kind === 'follow') {
                $owed = self::owedFollow();
                $force = $force || $owed['force'];
                $repair = $repair || $owed['repair'];
                @unlink(self::FOLLOW);
            }
            $settings = (new CalmWall())->settingsArray();
            $new = IdsJob::create(bin2hex(random_bytes(8)), $nonce, $kind, $want, $settings, self::uptime(), $force, $repair);
            if ($kind === 'follow') {
                $new['last'] = $job; // "said once": the follow failure the person saw last
            }
            self::save($new);
            self::spawn('ids_job', $new['id'], 'run');
            return ['status' => 'started', 'job' => IdsJob::view($new)];
        });
    }

    /** @return array{force: bool, repair: bool} what a follow that had to wait was started with */
    private static function owedFollow(): array
    {
        $f = is_file(self::FOLLOW) ? json_decode((string)file_get_contents(self::FOLLOW), true) : null;
        return is_array($f) ? ['force' => !empty($f['force']), 'repair' => !empty($f['repair'])] : ['force' => false, 'repair' => false];
    }

    public static function seen(string $id): bool
    {
        return self::guarded(function () use ($id) {
            $job = self::load();
            if ($job === null || !hash_equals((string)$job['id'], $id) || IdsJob::running($job)) {
                return false;
            }
            $job['seen'] = true;
            self::save($job);
            return true;
        });
    }

    /** the running job stops before its next change; Off is saved first and never waits */
    public static function off(): void
    {
        // its own backup, closed at once: the open one belongs to a saved change and stays its backup
        try {
            (new Snapshots())->create('auto', 'before a change', 'done',
                ['summary' => IdsJob::summary(['ids_enabled' => '1'], ['ids_enabled' => '0'])]);
        } catch (\Throwable $e) {
            // Off is never refused, not even without a backup
        }
        self::guarded(function () {
            $job = self::load();
            if (IdsJob::running($job)) {
                $job['cancel'] = true;
                self::save($job);
            }
            self::writeSettings(['ids_enabled' => '0']);
        });
    }

    /**
     * seq counts the wants: the runner clears only what it ran, never a want that came meanwhile.
     * @return array{protection: bool, off: bool}
     */
    public static function wanted(bool $withSeq = false): array
    {
        $w = is_file(self::WANTED) ? json_decode((string)file_get_contents(self::WANTED), true) : null;
        return ['protection' => !empty($w['protection']), 'off' => !empty($w['off'])] + ($withSeq ? ['seq' => (int)($w['seq'] ?? 0)] : []);
    }

    /** $what: protection (Stop, Pause, Restore internet, Resume) | off; the runner does it */
    public static function want(string $what): void
    {
        self::guarded(function () use ($what) {
            $w = self::wanted(true);
            $w[$what] = true;
            $w['seq']++;
            RootFile::writePrivate(self::WANTED, (string)json_encode($w), LOCK_EX);
        });
        self::spawn('protection_wait');
    }

    /** the runner ran $w: done, unless something was wanted meanwhile (then it runs again) */
    private static function done(array $w): void
    {
        self::guarded(function () use ($w) {
            if (self::wanted(true)['seq'] === $w['seq']) {
                @unlink(self::WANTED);
            }
        });
    }

    /**
     * One protection run covers every Stop / Pause saved so far: it plans from the saved settings.
     * @param callable $protection runs Engine::applyProtection (with its events)
     */
    public static function runWanted(callable $protection): void
    {
        $single = fopen(self::RUNNER, 'ce');
        if (!flock($single, LOCK_EX | LOCK_NB)) {
            return;
        }
        $waited = 0;
        while (($w = self::wanted()) !== ['protection' => false, 'off' => false]) {
            $lock = EngineLock::take(120);
            $waited += 120;
            if (!IdsJob::runNow($w, $lock !== null, $waited)) {
                continue;
            }
            $w = self::wanted(true);
            try {
                if ($w['protection']) {
                    $protection();
                }
                if ($w['off']) {
                    (new Engine())->applyIds();
                }
            } finally {
                EngineLock::release($lock);
            }
            // after an exception the flags stay: the cron starts the runner again
            self::done($w);
            $waited = 0;
        }
        flock($single, LOCK_UN);
        // a want() that came while this runner was leaving found it still running
        if (self::wanted() !== ['protection' => false, 'off' => false]) {
            self::spawn('protection_wait');
        }
    }

    /** cron and boot: a job whose process is gone is finished by a new one (a restore can take minutes) */
    public static function check(bool $boot): string
    {
        if (self::wanted() !== ['protection' => false, 'off' => false]) {
            self::spawn('protection_wait');
        }
        $job = self::load();
        $what = IdsJob::orphan($job, self::alive(), self::uptime(), $boot);
        if ($what !== 'none') {
            self::spawn('ids_job', (string)$job['id'], $boot ? 'boot' : 'recover');
        } elseif (is_file(self::FOLLOW) && !IdsJob::running($job) && Window::load() === null) {
            self::start('', 'follow', []);
            $what = 'follow';
        }
        return $what;
    }

    /** apply.php ids_job <id> run|recover|boot */
    public static function run(string $id, string $how): void
    {
        $alive = fopen(self::ALIVE, 'ce');
        // alive() holds it for a moment to look: a short wait, never two job processes
        for ($i = 0; !($got = flock($alive, LOCK_EX | LOCK_NB)) && $i < 10; $i++) {
            usleep(200000);
        }
        if (!$got) {
            return;
        }
        $job = self::load();
        if ($job === null || !hash_equals((string)$job['id'], $id) || !IdsJob::running($job)
            || ($how === 'run' && $job['state'] !== 'queued')) {
            return;
        }
        if ($job['state'] === 'queued' && $how !== 'run') {
            self::finish($job, $job['kind'] === 'follow' ? 'follow_failed' : 'failed_restored', Text::t('The change did not start.'));
            return;
        }
        if ($how !== 'run') {
            $reason = $how === 'boot' ? Text::t('The router restarted during the change.') : Text::t('The change stopped before it ended.');
            if ($job['kind'] === 'follow') {
                self::follow(self::update($job, ['state' => 'applying', 'step' => 0]));
            } else {
                self::restore($job, $reason);
            }
            return;
        }
        $job = self::update($job, ['state' => 'applying', 'step' => 0]);
        $job['kind'] === 'follow' ? self::follow($job) : self::change($job);
    }

    private static function change(array $job): void
    {
        $lock = EngineLock::take(120);
        if ($lock === null) {
            self::finish($job, 'failed_restored', Text::t('Another change is being applied right now.'));
            return;
        }
        $snap = null;
        $went = self::guarded(function () use (&$job, &$snap) {
            $job = self::load() ?? $job;
            if (!empty($job['cancel'])) {
                return 'cancelled';
            }
            if (Window::load() !== null) {
                return 'window';
            }
            // its own backup, never the open one of a saved network change
            try {
                $snap = (new Snapshots())->create('auto', 'before a change', 'done', ['summary' => (string)$job['summary']]);
            } catch (\Throwable $e) {
                return 'no_backup';
            }
            self::writeSettings($job['want']);
            return 'go';
        });
        if ($went !== 'go') {
            EngineLock::release($lock);
            match ($went) {
                'cancelled' => self::finish($job, 'cancelled'),
                'no_backup' => self::finish($job, 'failed_restored', Text::t('No backup could be made, so nothing was saved.')),
                default => self::finish($job, 'failed_restored', Text::t('A change is waiting for your confirmation.')),
            };
            return;
        }
        $job = self::update($job, ['step' => 1, 'backup' => $snap['id'] ?? null]);
        IdsWatch::startOver();
        $r = (new Engine())->applyIds();
        $stepEnd = time();
        self::closeBackup($job, $r['status'] === 'ok');
        EngineLock::release($lock);
        if ($r['status'] !== 'ok') {
            self::restore($job, self::reasonOf($r), !empty($r['untouched']));
            return;
        }
        if (empty($r['restarts'])) {
            // Off came during the step, or nothing started: never "working"
            $on = (string)(new CalmWall())->settings->ids_enabled === '1';
            !empty(self::load()['cancel']) ? self::finish($job, 'cancelled')
                : self::finish(self::update($job, ['outcome' => !$on ? 'off' : ($r['actions'] > 0 ? 'applied' : 'nothing')]), 'applied');
            return;
        }
        $verdict = self::await($job, $stepEnd);
        if ($verdict === 'cancelled') {
            self::finish($job, 'cancelled');
        } elseif ($verdict === 'ok') {
            self::finish(self::update($job, ['outcome' => 'working']), 'applied');
        } else {
            self::restore($job, $verdict);
        }
    }

    /** Suricata's part of a confirmed network change: nothing to restore, the network stays */
    private static function follow(array $job): void
    {
        $lock = EngineLock::take(self::RESTORE_WAIT);
        $job = self::update($job, ['step' => 1]);
        IdsWatch::startOver();
        $r = (new Engine())->applyIds(!empty($job['force']), !empty($job['repair']));
        $stepEnd = time();
        EngineLock::release($lock);
        $verdict = $r['status'] !== 'ok' ? self::reasonOf($r) : (empty($r['restarts']) ? 'ok' : self::await($job, $stepEnd));
        if ($verdict === 'ok' || $verdict === 'cancelled') {
            if ($verdict === 'ok' && !empty($job['repair']) && $r['actions'] > 0) {
                (new Events())->add('rules.repaired', 'info', 'CalmWall',
                    Text::t('Repair put back the Active Protection settings that were changed outside CalmWall.'));
            }
            self::finish($job, $verdict === 'ok' ? 'applied' : 'cancelled', '', true);
            return;
        }
        self::finish($job, 'follow_failed', $verdict, IdsJob::sameFailure($job['last'] ?? null, $verdict));
    }

    /** the settings from before the job, applied and checked again; never says "back" when they are not */
    private static function restore(array $job, string $reason, bool $untouched = false): void
    {
        $job = self::update($job, ['state' => 'restoring', 'reason' => $reason]);
        $lock = EngineLock::take(self::RESTORE_WAIT);
        $went = self::guarded(function () use (&$job) {
            $job = self::load() ?? $job;
            if (!empty($job['cancel'])) {
                return false;
            }
            self::writeSettings($job['before']);
            return true;
        });
        if (!$went) {
            EngineLock::release($lock);
            self::finish($job, 'cancelled');
            return;
        }
        if ($untouched) {
            // the router still runs the previous settings: applying them again would hit the same refusal
            EngineLock::release($lock);
            self::finish($job, 'failed_restored', $reason);
            return;
        }
        IdsWatch::startOver();
        $r = (new Engine())->applyIds(true);
        $stepEnd = time();
        EngineLock::release($lock);
        if ($r['status'] !== 'ok') {
            self::finish($job, 'restore_failed', $reason, false, self::reasonOf($r));
            return;
        }
        $verdict = ($job['before']['ids_enabled'] ?? '0') === '1' ? self::await($job, $stepEnd) : 'ok';
        if ($verdict === 'cancelled') {
            self::finish($job, 'cancelled');
        } else {
            $verdict === 'ok' ? self::finish($job, 'failed_restored', $reason)
                : self::finish($job, 'restore_failed', $reason, false, $verdict);
        }
    }

    /** waits for the watchdog's verdict on the Suricata the step started: ok | cancelled | reason */
    private static function await(array $job, int $stepEnd): string
    {
        $from = self::uptime();
        $fallbackOn = (string)(new CalmWall())->settings->ids_fallback === '1';
        self::update($job, ['step' => 2]);
        while (true) {
            sleep(self::POLL);
            if (!empty(self::load()['cancel'])) {
                return 'cancelled';
            }
            $v = IdsJob::verdict(IdsWatch::facts(), $stepEnd, self::uptime() - $from, $fallbackOn);
            if ($v !== 'wait') {
                return $v;
            }
        }
    }

    private static function finish(array $job, string $state, string $reason = '', bool $seen = false, string $restoreReason = ''): void
    {
        $s = (new CalmWall())->settingsArray();
        $now = IdsStatus::view($s, IdsWatch::facts(), time())['line'];
        $job = self::update($job, ['state' => $state, 'reason' => $reason !== '' ? $reason : (string)($job['reason'] ?? ''),
            'restore_reason' => $restoreReason, 'seen' => $seen, 'now' => $now, 'ended' => time()]);
        unset($job['last']);
        self::save($job);
        $events = new Events();
        $summary = (string)$job['summary'];
        match ($state) {
            'applied' => $job['kind'] === 'change' ? $events->add('protection.ids_applied', 'info', 'CalmWall', Text::t('Applied: %s.', $summary)) : null,
            'failed_restored' => $events->add('protection.ids_not_applied', 'warning', 'CalmWall',
                Text::t('Not applied: %s. The previous settings are back. %s', $summary, $job['reason'])),
            'restore_failed' => $events->add('protection.ids_restore_failed', 'error', 'CalmWall',
                Text::t('Not applied: %s, and the previous settings could not be put back: %s', $summary, $restoreReason), $job['reason']),
            'follow_failed' => $seen ? null : $events->add('protection.ids_follow_failed', 'error', 'CalmWall',
                Text::t('Active Protection did not start after the network change: %s', $job['reason'])),
            default => null,
        };
    }

    /** the job's backup is closed with its summary, so the next change does not take it as its own */
    private static function closeBackup(array $job, bool $ok): void
    {
        if (!empty($job['backup'])) {
            (new Snapshots())->update((string)$job['backup'], ['status' => $ok ? 'done' : 'failed', 'summary' => (string)$job['summary']]);
        }
    }

    private static function update(array $job, array $fields): array
    {
        return self::guarded(function () use ($job, $fields) {
            $cur = self::load();
            // the cancel flag is Off's, never overwritten by the job
            $job = array_merge($job, $fields, ['cancel' => !empty($cur['cancel']) || !empty($job['cancel'])]);
            self::save($job);
            return $job;
        });
    }

    private static function reasonOf(array $r): string
    {
        $reason = (string)($r['reason'] ?? '') ?: (string)($r['message'] ?? '');
        return $reason !== '' ? $reason : Text::t('The change could not be applied.');
    }

    /** the caller holds GUARD, or nothing else writes these fields */
    private static function writeSettings(array $fields): void
    {
        // first: a rollback reads the marks after its load, so a write it loaded over is written again
        if (($marked = array_intersect_key($fields, array_flip(['ids_enabled', 'ids_fallback']))) !== []) {
            Window::mark($marked);
        }
        $config = Config::getInstance();
        $config->lock();
        try {
            Executor::resetFieldCaches();
            $mdl = new CalmWall();
            foreach ($fields as $k => $v) {
                $mdl->settings->$k = (string)$v;
            }
            $mdl->serializeToConfig(false, true);
            $config->save();
        } finally {
            $config->unlock();
        }
    }

    private static function spawn(string $mode, string $id = '', string $how = ''): void
    {
        exec('/usr/sbin/daemon -f /usr/local/bin/php ' . escapeshellarg(self::APPLY) . ' ' . escapeshellarg($mode)
            . ' ' . escapeshellarg($id) . ' ' . escapeshellarg($how));
    }
}
