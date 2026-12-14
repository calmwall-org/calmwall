<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\Compat;
use OPNsense\CalmWall\Engine\Configd;
use OPNsense\CalmWall\Engine\Notices;
use OPNsense\CalmWall\Engine\Repository;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\CalmWall\Engine\Updates;

/**
 * Updates on the router, root only; the install runs in a worker under OPNsense's firmware lock, so
 * its own firmware page shows it busy, and never inside the PHP request it replaces
 */
class Updater
{
    public const STATE = '/conf/calmwall/updates.json';
    public const PACKAGES = '/conf/calmwall/packages';
    /** test switch: replaces the firmware check and the audit (Health fails while it exists) */
    public const TEST_FIRMWARE = '/conf/calmwall/test-firmware.json';
    public const FIRMWARE = '/tmp/pkg_upgrade.json';
    public const FIRMWARE_LOCK = '/tmp/pkg_upgrade.progress';
    public const COMPAT_SHIPPED = '/usr/local/opnsense/version/calmwall-compat.json';
    private const LAUNCHER = '/usr/local/opnsense/scripts/firmware/launcher.sh';
    private const WORKER = '/usr/local/opnsense/scripts/calmwall/update.sh';
    private const APPLY = '/usr/local/opnsense/scripts/calmwall/apply.php';
    private const BECTL = '/usr/local/opnsense/scripts/system/bectl.py';
    public const BE_PREFIX = 'calmwall-before-';
    public const KEEP = 2;

    private const LOCK = '/var/run/calmwall-updates.lock';
    /** Health judges an update only this long after a start: services come up one after another */
    private const SETTLE = 180;
    /** a line that fails after an update counts only when it still fails this much later */
    private const RECHECK = 60;
    /** a verdict on an update is looked at again this often */
    private const REJUDGE = 300;
    /** how long after an update a good verdict is looked at again; a problem is watched until it ends */
    private const LOOKING = 3600;
    /** a Health that cannot be read this long after an update is a problem of that update */
    private const UNREAD = 600;
    private static $lock = null;
    private static bool $locked = false;

    /**
     * never wait long: configd threads all waiting here would starve the holder's own configd calls
     * (Health), a deadlock; without the lock a process only reads
     */
    public static function lock(int $wait = 5): bool
    {
        if (self::$locked) {
            return true;
        }
        if (self::$lock === null) {
            // close-on-exec: services a child restarts must never inherit the lock
            self::$lock = fopen(self::LOCK, 'ce');
            register_shutdown_function([self::class, 'unlock']);
        }
        if (self::$lock === false) {
            return false;
        }
        $end = microtime(true) + $wait;
        do {
            if (flock(self::$lock, LOCK_EX | LOCK_NB)) {
                // "pid time": the Health check of stuck background tasks reads it
                ftruncate(self::$lock, 0);
                fwrite(self::$lock, getmypid() . ' ' . time());
                fflush(self::$lock);
                return self::$locked = true;
            }
            usleep(200000);
        } while (microtime(true) < $end);
        return false;
    }

    /** before starting a detached process: a child inherits the open lock and would keep it */
    public static function unlock(): void
    {
        if (self::$lock) {
            flock(self::$lock, LOCK_UN);
            fclose(self::$lock);
        }
        self::$lock = null;
        self::$locked = false;
    }

    public static function loadState(): array
    {
        $s = is_file(self::STATE) ? json_decode((string)file_get_contents(self::STATE), true) : null;
        return is_array($s) ? $s : [];
    }

    public static function saveState(array $s): void
    {
        if (!self::$locked) {
            return; // read-only process (see lock())
        }
        if (!is_dir(dirname(self::STATE))) {
            mkdir(dirname(self::STATE), 0700, true);
        }
        file_put_contents(self::STATE . '.tmp', json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        chmod(self::STATE . '.tmp', 0600);
        rename(self::STATE . '.tmp', self::STATE);
    }

    private static function test(): ?array
    {
        if (!Build::test()) {
            return null;
        }
        $t = is_file(self::TEST_FIRMWARE) ? json_decode((string)file_get_contents(self::TEST_FIRMWARE), true) : null;
        return is_array($t) ? $t : null;
    }

    public static function firmware(): array
    {
        if (($t = self::test()) !== null) {
            return (array)($t['firmware'] ?? []);
        }
        $f = json_decode((string)RootFile::read(self::FIRMWARE), true);
        return is_array($f) ? $f : [];
    }

    /** os-calmwall as CalmWall's own check found it: only the signed CalmWall repository offers it */
    private static function withCalmWall(array $firmware, array $state): array
    {
        if ($firmware === []) {
            return $firmware;
        }
        $up = array_values(array_filter((array)($firmware['upgrade_packages'] ?? []), fn($p) => ($p['name'] ?? '') !== Updates::CALMWALL));
        if (($state['repo_version'] ?? '') !== '') {
            $up[] = ['name' => Updates::CALMWALL, 'current_version' => Snapshots::calmwallVersion(),
                'new_version' => (string)$state['repo_version'], 'repository' => Repository::NAME];
        }
        $firmware['upgrade_packages'] = $up;
        return $firmware;
    }

    public static function product(): string
    {
        $info = json_decode((string)@file_get_contents('/usr/local/opnsense/version/core'), true);
        return (string)($info['product_id'] ?? 'opnsense');
    }

    public static function firmwareBusy(): bool
    {
        if (!RootFile::trusted(self::FIRMWARE_LOCK)) {
            return false; // a lock someone else created must not block updates for good
        }
        $fh = fopen(self::FIRMWARE_LOCK, 'r');
        if ($fh === false) {
            return false;
        }
        $free = flock($fh, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($fh, LOCK_UN);
        }
        fclose($fh);
        return !$free;
    }

    public static function bootEnvironments(): bool
    {
        if (($t = self::test()) !== null && isset($t['boot_environments'])) {
            return (bool)$t['boot_environments'];
        }
        $r = json_decode((string)shell_exec('/usr/bin/timeout -f 30 ' . self::BECTL . ' is_supported 2>/dev/null'), true);
        return strtolower((string)($r['status'] ?? '')) === 'ok';
    }

    /** compat data: the signed catalogue from CalmWall's own check (RepositoryFacts::refresh), else the shipped file */
    public static function compat(array $firmware): array
    {
        $repo = null;
        foreach ((array)($firmware['upgrade_packages'] ?? []) as $p) {
            if (($p['name'] ?? '') === Updates::CALMWALL && ($p['repository'] ?? '') === Repository::NAME) {
                foreach (explode("\n", RepositoryFacts::query('%At %Av')) as $line) {
                    if (str_starts_with($line, 'calmwall_compat ')) {
                        $repo = substr($line, strlen('calmwall_compat '));
                    }
                }
            }
        }
        if (($t = self::test()) !== null && isset($t['compat'])) {
            $repo = $t['compat'];
        }
        return Compat::pick($repo, @file_get_contents(self::COMPAT_SHIPPED));
    }

    /** the three rows, the notices and what the Updates page needs */
    public static function status(): array
    {
        if (self::lock(5)) {
            self::finishOpnsense(false);
        }
        $state = self::loadState();
        $firmware = self::withCalmWall(self::firmware(), $state);
        $test = self::test();
        $vulnerable = $test !== null ? (array)($test['vulnerable'] ?? []) : (array)($state['audit']['names'] ?? []);
        $repository = RepositoryFacts::summary((string)($state['repo_verify'] ?? ''), (int)($state['repo_ok_at'] ?? 0));
        $r = Updates::rows($firmware, $vulnerable, self::product(), Snapshots::opnsenseVersion(),
            Snapshots::calmwallVersion(), self::compat($firmware), self::bootEnvironments(), $repository['state']);
        if ($r['rows']['calmwall'] !== null) {
            $r['rows']['calmwall']['notes'] = self::notes($firmware, $r['rows']['calmwall']['version']);
        }
        foreach (['minor', 'major'] as $key) {
            if ($r['rows'][$key] !== null) {
                $r['rows'][$key]['security_note'] = $r['rows'][$key]['security']
                    ? Updates::securityNote(self::changelog($r['rows'][$key]['version']), Snapshots::opnsenseVersion(), $r['rows'][$key]['version'])
                    : '';
            }
        }
        $notices = Notices::observe($state['notices'] ?? [], $r['rows'], time());
        if ($notices !== ($state['notices'] ?? [])) {
            $state['notices'] = $notices;
            self::saveState($state);
        }
        foreach ($r['rows'] as $key => $row) {
            if ($row !== null) {
                $r['rows'][$key]['skipped'] = ($notices[$key]['skipped'] ?? '') === $row['version'];
            }
        }
        $last = $state['last'] ?? null;
        $undo = false;
        $changes = [];
        if (($last['kind'] ?? '') === 'calmwall') {
            $undo = ($last['result'] ?? '') !== 'undone' && self::savedPackage((string)$last['from']) !== null;
        } elseif (($last['kind'] ?? '') === 'opnsense') {
            $undo = in_array($last['result'] ?? '', ['installed', 'checking', 'problem'], true)
                && Snapshots::opnsenseVersion() === (string)($last['installed'] ?? '')
                && self::bootEnvironmentExists((string)($last['boot_environment'] ?? ''));
            if ($undo) {
                $changes = Updates::changesSince((new Events())->latest(200), (int)$last['time']);
            }
        }
        return [
            'status' => 'ok',
            'checked' => $r['checked'],
            'last_check' => (int)($state['last_check'] ?? 0),
            'last_ok_check' => (int)($state['last_ok_check'] ?? 0),
            'problem' => $r['problem'],
            'rows' => $r['rows'],
            'notices' => Notices::visible($notices, $r['rows'], time()),
            'dot' => Notices::dot($notices, $r['rows']),
            'security_waiting' => Notices::securityWaiting($notices, $r['rows'], time()),
            'busy' => self::firmwareBusy(),
            'job' => $state['job'] ?? null,
            'settling' => Updates::settling($state['job'] ?? null, self::booted(...), time(), self::SETTLE),
            'last' => $state['last'] ?? null,
            'undo' => $undo,
            'changes_since' => $changes,
            'installed' => ['calmwall' => Snapshots::calmwallVersion(), 'opnsense' => Snapshots::opnsenseVersion()],
            'repository' => $repository,
            'test' => $test !== null,
        ];
    }

    /** for Health: an update process may hold the lock and wait for Health, so no lock, no writes */
    public static function peek(): array
    {
        $state = json_decode((string)@file_get_contents(self::STATE), true) ?: [];
        $test = self::test();
        $vulnerable = $test !== null ? (array)($test['vulnerable'] ?? []) : (array)($state['audit']['names'] ?? []);
        $firmware = self::withCalmWall(self::firmware(), $state);
        $repository = Repository::state(RepositoryFacts::facts((string)($state['repo_verify'] ?? '')));
        $r = Updates::rows($firmware, $vulnerable, self::product(), Snapshots::opnsenseVersion(),
            Snapshots::calmwallVersion(), Compat::pick(null, @file_get_contents(self::COMPAT_SHIPPED)), true, $repository);
        return [
            'repository' => $repository,
            'security_waiting' => Notices::securityWaiting(Notices::observe($state['notices'] ?? [], $r['rows'], time()), $r['rows'], time()),
            'problem' => (string)($r['problem'] ?? ''),
            'last_ok' => (int)($state['last_ok_check'] ?? 0),
            'repo_verify' => (string)($state['repo_verify'] ?? ''),
            'repo_ok_at' => (int)($state['repo_ok_at'] ?? 0),
            'repo_first_at' => (int)($state['repo_first_at'] ?? 0),
            'last_check' => (int)($state['last_check'] ?? 0),
        ];
    }

    /** "what's new" of an available CalmWall: its block in the package description */
    public static function notes(array $firmware, string $version): array
    {
        if (($t = self::test()) !== null && isset($t['notes'])) {
            $descr = (string)$t['notes'];
        } else {
            $descr = '';
            foreach ((array)($firmware['upgrade_packages'] ?? []) as $p) {
                if (($p['name'] ?? '') === Updates::CALMWALL && ($p['repository'] ?? '') === Repository::NAME) {
                    $descr = RepositoryFacts::query('%e');
                }
            }
        }
        return Updates::notes($descr, $version);
    }

    public static function answer(string $key, string $how): array
    {
        if (!self::lock(10)) {
            return ['status' => 'busy'];
        }

        if (!in_array($key, Updates::KEYS, true) || !in_array($how, ['later', 'skip'], true)) {
            return ['status' => 'failed'];
        }
        $st = self::status();
        $state = self::loadState();
        $state['notices'] = Notices::answer($state['notices'] ?? [], $st['rows'], $key, $how, time());
        self::saveState($state);
        return ['status' => 'ok'];
    }

    /** OPNsense's own firmware check (no new outbound service), then the audit when it has an update */
    public static function check(): array
    {
        if (!self::lock(10)) {
            return ['status' => 'busy'];
        }

        $state = self::loadState();
        if (self::firmwareBusy()) {
            return ['status' => 'busy'];
        }
        // the CalmWall repository, also under a test switch (its repository is a local file one)
        $offer = RepositoryFacts::refresh();
        $state['repo_verify'] = $offer['verify'];
        $state['repo_version'] = $offer['version'];
        if ($offer['verify'] === 'ok') {
            // "up to date" stands only on a catalogue that was fetched and verified
            $state['repo_ok_at'] = time();
        }
        $trust = Repository::state(RepositoryFacts::facts($state['repo_verify']));
        if ($trust !== ($state['repo_state'] ?? 'ok') && ($line = Repository::health($trust)) !== null) {
            (new Events())->add('update.unverified', 'warning', 'CalmWall', $line[0] . ': ' . $line[1]);
        }
        $state['repo_state'] = $trust;
        if ($trust !== 'none' && empty($state['repo_first_at'])) {
            $state['repo_first_at'] = time();
        }
        if (self::test() === null) {
            exec('/usr/bin/timeout -f 900 ' . self::LAUNCHER . ' check 2>/dev/null', $out, $rc);
            $fw = self::firmware();
            $names = [];
            foreach ((array)($fw['upgrade_packages'] ?? []) as $p) {
                $names[] = (string)($p['name'] ?? '');
            }
            if (in_array(self::product(), $names, true) || trim((string)($fw['upgrade_major_version'] ?? '')) !== '') {
                // pkg audit -F: OPNsense's own vulnerability check ("Run an audit" in its firmware page)
                exec('/usr/bin/timeout -f 300 /usr/local/sbin/pkg audit -F -q 2>/dev/null', $vuln);
                $state['audit'] = ['time' => time(), 'names' => array_values(array_unique(array_map(
                    fn($v) => preg_replace('/-[^-]+$/', '', trim($v)), array_filter($vuln))))];
            }
        }
        $state['last_check'] = time();
        $fw = self::firmware();
        if (self::test() !== null || (($fw['connection'] ?? '') === 'ok' && ($fw['repository'] ?? '') === 'ok')) {
            $state['last_ok_check'] = $state['last_check'];
        }
        self::saveState($state);
        $st = self::status();
        if (self::lock(5)) { // status() may have finished a job and released the lock for Health
            foreach ($st['notices'] as $n) {
                $state = self::loadState();
                if (($state['announced'][$n['key']] ?? '') !== $n['version']) {
                    $state['announced'][$n['key']] = $n['version'];
                    self::saveState($state);
                    (new Events())->add('update.available', 'info', 'CalmWall', self::availableText($n['key'], $n['version']));
                }
            }
        }
        self::noticeOpnsenseVersion(); // last: it releases the lock for Health
        return ['status' => 'ok'];
    }

    public static function availableText(string $key, string $version): string
    {
        return $key === 'calmwall' ? Text::t('CalmWall %s is available', $version) : Text::t('OPNsense %s is available', $version);
    }

    /** OPNsense updated directly (or through CalmWall): event, Health, remember the version */
    public static function noticeOpnsenseVersion(): ?string
    {
        // a version seen while services still start is judged by the cron once the router settled
        if (self::settleWait() > 0 || !self::lock(0)) {
            return null;
        }

        $now = Snapshots::opnsenseVersion();
        $state = self::loadState();
        $was = (string)($state['opnsense_version'] ?? '');
        if ($now === '' || $was === $now) {
            return null;
        }
        $state['opnsense_version'] = $now;
        self::saveState($state);
        if ($was === '') {
            return null; // first run: nothing to compare with
        }
        self::unlock(); // the state is saved; Health needs configd
        $health = self::healthSummary();
        (new Events())->add('opnsense.updated', $health['fail'] > 0 ? 'warning' : 'info', 'CalmWall',
            Text::t('OPNsense was updated from %s to %s. Health: %s', $was, $now, $health['text']));
        return $now;
    }

    /** ['fail' => n, 'text' => traffic light text, 'ids' => fail ids] */
    public static function healthSummary(): array
    {
        // Health calls configd: never while this process holds the update lock (no re-entrancy
        // into configd under a CalmWall lock)
        if (self::$locked) {
            throw new \LogicException('healthSummary() under the update lock');
        }
        try {
            $checks = HealthFacts::checks();
        } catch (\Throwable $e) {
            return ['fail' => 1, 'text' => Text::t('the check could not run'), 'ids' => ['health'], 'read' => false];
        }
        $failing = array_filter($checks, fn($c) => $c['status'] === 'fail');
        $fails = array_values(array_map(fn($c) => $c['id'], $failing));
        return ['fail' => count($fails), 'text' => \OPNsense\CalmWall\Engine\Health::summary($checks)['text'], 'ids' => $fails,
            'titles' => array_column($failing, 'title', 'id'), 'read' => HealthFacts::$rootAnswered];
    }

    private static function savedPackage(string $version): ?string
    {
        if (!preg_match('/^[\w.]+$/', $version)) {
            return null;
        }
        $f = self::PACKAGES . "/os-calmwall-$version.pkg";
        return is_file($f) ? $f : null;
    }

    /** pkg create of the installed package: the pkg cache is empty on OPNsense */
    public static function savePackage(): ?string
    {
        if (!is_dir(self::PACKAGES)) {
            mkdir(self::PACKAGES, 0700, true);
        }
        exec('/usr/bin/timeout -f 300 /usr/local/sbin/pkg create -o ' . escapeshellarg(self::PACKAGES) . ' os-calmwall 2>&1', $out, $rc);
        $file = self::savedPackage(Snapshots::calmwallVersion());
        if ($rc !== 0 || $file === null) {
            return null;
        }
        chmod($file, 0600);
        $all = glob(self::PACKAGES . '/os-calmwall-*.pkg') ?: [];
        usort($all, fn($a, $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($all, self::KEEP) as $old) {
            @unlink($old);
        }
        return $file;
    }

    /** ZFS boot environment before an update; the 2 newest CalmWall ones are kept */
    public static function bootEnvironment(string $what): ?string
    {
        if (!self::bootEnvironments()) {
            return null;
        }
        $name = self::BE_PREFIX . preg_replace('/[^\w.-]/', '_', $what) . '-' . date('Ymd-His');
        $r = json_decode((string)shell_exec('/usr/bin/timeout -f 120 ' . self::BECTL . ' create --beName=' . escapeshellarg($name) . ' 2>/dev/null'), true);
        if (strtolower((string)($r['status'] ?? '')) !== 'ok') {
            return null;
        }
        $list = json_decode((string)shell_exec('/usr/bin/timeout -f 30 ' . self::BECTL . ' list 2>/dev/null'), true) ?: [];
        // kept per kind (cw- / os-): CalmWall updates never push out the one an OPNsense Undo needs
        $kind = self::BE_PREFIX . explode('-', $what)[0] . '-';
        $ours = array_values(array_filter($list, fn($be) => str_starts_with((string)($be['name'] ?? ''), $kind)
            && !str_contains((string)($be['active'] ?? ''), 'N') && !str_contains((string)($be['active'] ?? ''), 'R')));
        usort($ours, fn($a, $b) => ($b['created'] ?? 0) <=> ($a['created'] ?? 0));
        foreach (array_slice($ours, self::KEEP) as $old) {
            shell_exec('/usr/bin/timeout -f 120 ' . self::BECTL . ' destroy --beName=' . escapeshellarg((string)$old['name']) . ' 2>/dev/null');
        }
        return $name;
    }

    /** "Update CalmWall": pre-checks, backup, boot environment, package copy, then the worker */
    public static function installCalmWall(bool $night = false): array
    {
        // cheap first: an update that already runs answers "busy" at once, before the slow Health
        if (self::running()) {
            return ['status' => 'busy', 'message' => Text::t('An update is already running.')];
        }
        self::unlock();
        $healthBefore = self::healthSummary()['ids']; // configd: before the lock
        if (!self::lock(10)) {
            return ['status' => 'busy', 'message' => Text::t('An update is already running.')];
        }

        $st = self::status();
        $row = $st['rows']['calmwall'];
        if ($st['busy'] || !empty($st['job'])) {
            return ['status' => 'busy', 'message' => Text::t('An update is already running.')];
        }
        if ($row === null) {
            return ['status' => 'failed', 'message' => Text::t('There is no CalmWall update.')];
        }
        if (empty($row['through_calmwall'])) {
            return ['status' => 'failed', 'message' => $row['why_not']];
        }
        if (Window::load() !== null) {
            return ['status' => 'pending', 'message' => \OPNsense\CalmWall\Engine\Pending::busyText(\OPNsense\CalmWall\Engine\Pending::view(Window::load(), null, '', time()))];
        }
        $from = Snapshots::calmwallVersion();
        $repo = Repository::NAME; // the row is installable only from there (Repository::whyNot)
        try {
            $backup = (new Snapshots())->create('update', 'CalmWall ' . $row['version'], 'done');
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was changed.')];
        }
        $package = self::savePackage();
        if ($package === null) {
            return ['status' => 'failed', 'message' => Text::t('A copy of the installed CalmWall could not be made, so nothing was changed.')];
        }
        $be = self::bootEnvironment('cw-' . $from);
        $job = ['kind' => 'calmwall', 'action' => 'install', 'from' => $from, 'to' => $row['version'], 'repo' => $repo,
            'backup' => $backup['id'], 'boot_environment' => $be, 'started' => time(), 'night' => $night,
            'health_before' => $healthBefore];
        $state = self::loadState();
        $state['job'] = $job;
        self::saveState($state);
        // exactly the version that was checked, not whatever the catalogue offers when the worker runs
        self::startWorker('install', (string)$row['version']);
        return ['status' => 'ok', 'job' => $job];
    }

    /** "Undo update": the saved package back, then the backup from before the update */
    public static function undoCalmWall(): array
    {
        if (!self::lock(10)) {
            return ['status' => 'busy', 'message' => Text::t('An update is already running.')];
        }

        $st = self::status();
        $last = $st['last'];
        if (!$st['undo'] || $last === null) {
            return ['status' => 'failed', 'message' => Text::t('There is no CalmWall update to undo.')];
        }
        if ($st['busy'] || !empty($st['job'])) {
            return ['status' => 'busy', 'message' => Text::t('An update is already running.')];
        }
        if (Window::load() !== null) {
            return ['status' => 'pending', 'message' => \OPNsense\CalmWall\Engine\Pending::busyText(\OPNsense\CalmWall\Engine\Pending::view(Window::load(), null, '', time()))];
        }
        $package = self::savedPackage((string)$last['from']);
        $job = ['kind' => 'calmwall', 'action' => 'undo', 'from' => Snapshots::calmwallVersion(), 'to' => $last['from'],
            'backup' => $last['backup'], 'package' => $package, 'started' => time(), 'night' => false,
            'health_before' => []];
        $state = self::loadState();
        $state['job'] = $job;
        self::saveState($state);
        self::startWorker('undo', $package);
        return ['status' => 'ok', 'job' => $job];
    }

    private static function startWorker(string $action, string $arg): void
    {
        self::unlock();
        // OPNsense's launcher takes the firmware lock and runs CalmWall's script in its output framework
        exec('/usr/sbin/daemon -f ' . self::LAUNCHER . ' -s ' . escapeshellarg(self::WORKER) . ' '
            . escapeshellarg($action) . ' ' . escapeshellarg($arg));
    }

    /** only one process finishes a job, while the slow part runs without the lock */
    private static function claim(string $kind, int $wait): ?array
    {
        if (!self::lock($wait)) {
            return null;
        }
        $state = self::loadState();
        $job = $state['job'] ?? null;
        if ($job === null || ($kind !== '' && ($job['kind'] ?? '') !== $kind)) {
            return null;
        }
        if (!empty($job['finishing']) && time() - (int)$job['finishing'] < 1200) {
            return null; // another process is finishing it
        }
        $job['finishing'] = time();
        $state['job'] = $job;
        self::saveState($state);
        return $job;
    }

    /** write the result of a claimed job (under the lock again) */
    private static function settle(array $job, array $last, int $wait, ?string $osVersion = null): bool
    {
        if (!self::lock($wait)) {
            return false; // the claim expires after 20 minutes and another process tries again
        }
        $state = self::loadState();
        if ((int)($state['job']['finishing'] ?? 0) !== (int)$job['finishing']) {
            return false;
        }
        $state['last'] = $last;
        if ($osVersion !== null) {
            $state['opnsense_version'] = $osVersion; // not a "direct" update
        }
        unset($state['job']);
        self::saveState($state);
        return true;
    }

    /**
     * runs in the NEW CalmWall after an install, or for a job whose worker died; Health and the
     * restore call configd, so they run without the update lock
     */
    public static function finish(bool $pkgOk, int $wait = 300): array
    {
        $job = self::claim('calmwall', $wait);
        if ($job === null) {
            return ['status' => 'ok'];
        }
        self::unlock();
        $now = Snapshots::calmwallVersion();
        $events = new Events();
        $prev = self::loadState()['last'] ?? [];
        if ($job['action'] === 'undo') {
            // through apply.php: it takes the engine lock like every other restore
            $r = $pkgOk && $now === $job['to']
                ? (json_decode((string)shell_exec('/usr/bin/timeout -f 900 ' . self::APPLY . ' restore ' . escapeshellarg((string)$job['backup']) . ' - 2>/dev/null'), true) ?: [])
                : ['status' => 'failed'];
            $ok = ($r['status'] ?? '') === 'ok';
            $last = array_merge($prev, ['result' => $ok ? 'undone' : 'undo_failed', 'undone' => time()]);
            if (!self::settle($job, $last, $wait)) {
                return ['status' => 'busy'];
            }
            $events->add('update.undone', $ok ? 'info' : 'error', 'CalmWall', $ok
                ? Text::t('CalmWall update undone: back to %s with the settings from before the update.', $job['to'])
                : Text::t('CalmWall update could not be undone completely. Open Backups and restore "Before the update to CalmWall %s".', $job['from']));
            return ['status' => 'ok', 'last' => $last];
        }
        $ok = $pkgOk && $now === $job['to'];
        $health = self::healthSummary();
        $look = self::look(['time' => time(), 'health_before' => (array)$job['health_before']], $health);
        $result = $ok ? $look['result'] : 'failed';
        $last = array_merge(['kind' => 'calmwall', 'from' => $job['from'], 'to' => $job['to'], 'backup' => $job['backup'],
            'boot_environment' => $job['boot_environment'], 'night' => !empty($job['night'])], $look, ['result' => $result]);
        if (!self::settle($job, $last, $wait)) {
            return ['status' => 'busy'];
        }
        if ($result === 'failed') {
            $events->add('update.failed', 'error', 'CalmWall', Text::t('CalmWall %s could not be installed. CalmWall %s is still installed.', $job['to'], $now));
        }
        // otherwise the event follows the verdict of the looks (recheck)
        return ['status' => 'ok', 'last' => $last];
    }

    /** OPNsense's own release notes of a version, downloaded by its update check (no extra fetch) */
    public static function changelog(string $version): string
    {
        if (($t = self::test()) !== null && isset($t['changelog'])) {
            return (string)$t['changelog'];
        }
        $plain = explode('_', $version)[0];
        if (!preg_match('/^\d+\.\d+(\.\d+)?$/', $plain)) {
            return '';
        }
        return (string)@file_get_contents("/usr/local/opnsense/changelog/$plain.txt");
    }

    public static function bootEnvironmentExists(string $name): bool
    {
        if ($name === '') {
            return false;
        }
        foreach (json_decode((string)shell_exec('/usr/bin/timeout -f 30 ' . self::BECTL . ' list 2>/dev/null'), true) ?: [] as $be) {
            if (($be['name'] ?? '') === $name) {
                return true;
            }
        }
        return false;
    }

    /** OPNsense's own update process; a boot environment before it is required on this route */
    public static function installOpnsense(string $key): array
    {
        if (\OPNsense\CalmWall\CalmWall::viewOnly()) {
            return Engine::refusal();
        }
        // cheap first: an update that already runs answers "busy" at once, before the slow Health
        if (self::running()) {
            return ['status' => 'busy', 'message' => Text::t('An update is already running.')];
        }
        self::unlock();
        $healthBefore = self::healthSummary()['ids']; // configd: before the lock
        if (!self::lock(10)) {
            return ['status' => 'busy', 'message' => Text::t('An update is already running.')];
        }

        $st = self::status();
        $row = $st['rows'][$key] ?? null;
        if (!in_array($key, ['minor', 'major'], true) || $row === null) {
            return ['status' => 'failed', 'message' => Text::t('There is no OPNsense update.')];
        }
        if ($st['busy'] || !empty($st['job'])) {
            return ['status' => 'busy', 'message' => Text::t('An update is already running.')];
        }
        if (Window::load() !== null) {
            return ['status' => 'pending', 'message' => \OPNsense\CalmWall\Engine\Pending::busyText(\OPNsense\CalmWall\Engine\Pending::view(Window::load(), null, '', time()))];
        }
        if (!$row['through_calmwall']) {
            return ['status' => 'failed', 'message' => $row['why_not'] ?: Text::t('This update can only be installed directly in OPNsense.')];
        }
        if (self::test() !== null) {
            return ['status' => 'failed', 'message' => Text::t('Test data: a CalmWall test switch is on.')];
        }
        $from = Snapshots::opnsenseVersion();
        try {
            $backup = (new Snapshots())->create('update', 'OPNsense ' . $row['version'], 'done');
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was changed.')];
        }
        $be = self::bootEnvironment('os-' . $from);
        if ($be === null) {
            return ['status' => 'failed', 'message' => Text::t('No ZFS boot environment could be made, so nothing was changed.')];
        }
        // the job is written after the boot environment, so that one never contains it
        $job = ['kind' => 'opnsense', 'action' => 'install', 'key' => $key, 'from' => $from, 'to' => $row['version'],
            'backup' => $backup['id'], 'boot_environment' => $be, 'started' => time(), 'reboot' => (bool)$row['reboot'],
            'health_before' => $healthBefore];
        $state = self::loadState();
        $state['job'] = $job;
        self::saveState($state);
        // OPNsense's own process, detached, under its firmware lock
        self::unlock();
        exec('/usr/bin/timeout -f 60 /usr/local/sbin/configctl firmware ' . ($key === 'major' ? 'upgrade' : 'update') . ' 2>&1', $out);
        $problem = Configd::problem('firmware ' . ($key === 'major' ? 'upgrade' : 'update'), implode("\n", $out));
        if ($problem !== null) {
            // never judged later from an old firmware log
            if (self::lock(10)) {
                $state = self::loadState();
                unset($state['job']);
                self::saveState($state);
                self::unlock();
            }
            return ['status' => 'failed', 'message' => Text::t('OPNsense did not start the update: %s.', $problem)];
        }
        return ['status' => 'ok', 'job' => $job];
    }

    private static function booted(): int
    {
        preg_match('/sec = (\d+)/', (string)shell_exec('/usr/bin/timeout -f 10 /sbin/sysctl -n kern.boottime'), $m);
        return (int)($m[1] ?? 0);
    }

    /** seconds until the router has been up long enough for Health to judge an update */
    public static function settleWait(): int
    {
        return max(0, self::SETTLE + 5 - (time() - self::booted()));
    }

    /** the OPNsense update ended (without a restart, or at boot after one) */
    public static function finishOpnsense(bool $atBoot): ?array
    {
        // a cheap look first, without the lock: is there an OPNsense job that may be done?
        $peek = json_decode((string)@file_get_contents(self::STATE), true) ?: [];
        $job = $peek['job'] ?? null;
        if (($job['kind'] ?? '') !== 'opnsense' || time() - (int)$job['started'] < 20 || self::firmwareBusy()) {
            return null;
        }
        $log = (string)RootFile::read(self::FIRMWARE_LOCK);
        // a restart since the job started counts as "at boot", also when the boot hook missed it
        $booted = self::booted();
        $atBoot = $atBoot || $booted > (int)$job['started'];
        if (!$atBoot && str_contains($log, '***REBOOT***')) {
            return null; // the router is about to restart: the boot hook finishes
        }
        // services are still coming up: not judged yet, the boot hook and cron come back
        if ($atBoot && time() - $booted < self::SETTLE) {
            return null;
        }
        $job = self::claim('opnsense', $atBoot ? 60 : 0);
        if ($job === null) {
            return null;
        }
        self::unlock(); // Health calls configd
        $installed = Snapshots::opnsenseVersion();
        $ok = Updates::reached($installed, (string)$job['to'], $job['key'] === 'major');
        $health = self::healthSummary();
        $look = self::look(['time' => time(), 'health_before' => (array)$job['health_before']], $health);
        $result = $ok ? $look['result'] : 'failed';
        $last = array_merge(['kind' => 'opnsense', 'key' => $job['key'], 'from' => $job['from'], 'to' => $job['to'],
            'installed' => $installed, 'backup' => $job['backup'], 'boot_environment' => $job['boot_environment']],
            $look, ['result' => $result]);
        if (!self::settle($job, $last, $atBoot ? 60 : 5, $installed)) {
            return null;
        }
        $events = new Events();
        if ($result === 'failed') {
            $events->add('update.failed', 'error', 'CalmWall', Text::t('OPNsense %s could not be installed. OPNsense %s is running.', $job['to'], $installed));
        }
        return $last;
    }

    /**
     * back to the boot environment from before the update. /conf is inside it, so the current
     * settings are copied in there first as a backup
     */
    public static function undoOpnsense(): array
    {
        if (!self::lock(10)) {
            return ['status' => 'busy', 'message' => Text::t('An update is already running.')];
        }

        $st = self::status();
        $last = $st['last'];
        if (!$st['undo'] || ($last['kind'] ?? '') !== 'opnsense') {
            return ['status' => 'failed', 'message' => Text::t('There is no OPNsense update to undo.')];
        }
        if ($st['busy'] || !empty($st['job'])) {
            return ['status' => 'busy', 'message' => Text::t('An update is already running.')];
        }
        $be = (string)$last['boot_environment'];
        try {
            $keep = (new Snapshots())->create('manual', 'manual', 'done',
                ['note' => Text::t('Settings before undoing the update to OPNsense %s', $last['installed'])]);
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was changed.')];
        }
        $mnt = '/tmp/calmwall-be-' . bin2hex(random_bytes(4));
        mkdir($mnt, 0700);
        exec('/usr/bin/timeout -f 120 /sbin/bectl mount ' . escapeshellarg($be) . ' ' . escapeshellarg($mnt) . ' 2>&1', $out, $rc);
        if ($rc !== 0) {
            @rmdir($mnt);
            return ['status' => 'failed', 'message' => Text::t('The state from before the update could not be opened, so nothing was changed.')];
        }
        $state = self::loadState();
        $state['last'] = array_merge($last, ['result' => 'undone', 'undone' => time()]);
        $state['opnsense_version'] = (string)$last['from'];
        unset($state['job']);
        $dir = $mnt . Snapshots::DIR;
        @mkdir($dir, 0700, true);
        foreach (glob(Snapshots::DIR . '/' . $keep['id'] . '.*') ?: [] as $f) {
            copy($f, $dir . '/' . basename($f));
            chmod($dir . '/' . basename($f), 0600);
        }
        file_put_contents($mnt . self::STATE, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        chmod($mnt . self::STATE, 0600);
        // the event log is inside the boot environment too: carry the history over
        @mkdir(dirname($mnt . Events::FILE), 0755, true);
        if (is_file(Events::FILE)) {
            copy(Events::FILE, $mnt . Events::FILE);
            chmod($mnt . Events::FILE, 0640);
        }
        (new Events($mnt . Events::FILE))->add('update.undone', 'info', 'CalmWall',
            Text::t('Undoing the update to OPNsense %s: the router restarts with OPNsense %s and the settings from before the update. Your settings of now are kept as a backup.', $last['installed'], $last['from']));
        exec('/usr/bin/timeout -f 120 /sbin/bectl umount ' . escapeshellarg($be) . ' 2>&1');
        @rmdir($mnt);
        $r = json_decode((string)shell_exec('/usr/bin/timeout -f 120 ' . self::BECTL . ' activate --beName=' . escapeshellarg($be) . ' 2>/dev/null'), true);
        if (strtolower((string)($r['status'] ?? '')) !== 'ok') {
            return ['status' => 'failed', 'message' => Text::t('The state from before the update could not be activated, so nothing was changed.')];
        }
        self::unlock();
        exec('/usr/sbin/daemon -f /bin/sh -c ' . escapeshellarg('sleep 3; /usr/local/etc/rc.reboot'));
        return ['status' => 'ok', 'restart' => true, 'from' => $last['from']];
    }

    /** an update job is open or OPNsense's firmware lock is held (no lock taken, nothing written) */
    public static function running(): bool
    {
        $peek = json_decode((string)@file_get_contents(self::STATE), true) ?: [];
        return !empty($peek['job']) || self::firmwareBusy();
    }

    /** a worker that died (or a reboot in the middle) leaves a job: finish it from what is installed */
    public static function cleanupJob(): void
    {
        $peek = json_decode((string)@file_get_contents(self::STATE), true) ?: [];
        if (($peek['job']['kind'] ?? '') === 'opnsense') {
            self::finishOpnsense(false);
        } elseif (!empty($peek['job']) && !self::firmwareBusy() && time() - (int)$peek['job']['started'] > 120) {
            self::finish(true, 0); // never wait in a cron run
        }
    }

    /** the banner and Undo follow the latest verdict; every new verdict writes its event */
    public static function recheck(): void
    {
        $last = (json_decode((string)@file_get_contents(self::STATE), true) ?: [])['last'] ?? [];
        $was = (string)($last['result'] ?? '');
        if (!in_array($was, ['checking', 'problem', 'installed'], true) || empty($last['looking'])
            || time() < (int)($last['recheck_at'] ?? 0)) {
            return;
        }
        $health = self::healthSummary(); // configd: without the lock
        $look = self::look($last, $health);
        if (!self::lock(0)) {
            return; // the next minute tries again
        }
        $state = self::loadState();
        if (!empty($state['job']) || ($state['last']['time'] ?? null) !== ($last['time'] ?? null) || ($state['last']['result'] ?? '') !== $was) {
            self::unlock();
            return; // another update or an undo came in between
        }
        $state['last'] = array_merge($state['last'], $look);
        self::saveState($state);
        self::unlock();
        $result = $look['result'];
        $what = ($last['kind'] ?? '') === 'opnsense' ? 'OPNsense ' . ($last['installed'] ?? $last['to'] ?? '') : 'CalmWall ' . ($last['to'] ?? '');
        $events = new Events();
        if ($result === 'problem' && $was !== 'problem') {
            $events->add('update.installed', 'warning', 'CalmWall',
                Text::t('%s was installed, but since the update this does not work: %s. You can undo the update.', $what, implode('; ', $look['problem_lines'])));
        } elseif ($result === 'installed' && $was === 'checking') {
            $events->add('update.installed', 'info', 'CalmWall', ($last['kind'] ?? '') === 'opnsense'
                ? Text::t('OPNsense %s was installed through CalmWall. Health: %s', (string)($last['installed'] ?? $last['to'] ?? ''), $health['text'])
                : Text::t('CalmWall %s was installed. Health: %s', (string)($last['to'] ?? ''), $health['text']));
        } elseif ($result === 'installed' && $was === 'problem') {
            $events->add('update.fixed', 'info', 'CalmWall', Text::t('What did not work after the update to %s works again.', $what));
        }
    }

    /** one look at Health after an update (Updates::look), with the lines in words and the next look */
    private static function look(array $last, array $health): array
    {
        $l = Updates::look($last, $health['read'], $health['ids'], time(), self::UNREAD, self::LOOKING);
        $health['titles']['health'] = Text::t('Health could not check the router since the update');
        $health['titles']['unsettled'] = Text::t('No clear result from Health in the hour after the update');
        $soon = $l['soon'];
        unset($l['soon']);
        // lines kept over a look that did not fail them have no title in this Health
        $named = $l['new_fails'] === ($last['new_fails'] ?? null) && isset($last['problem_lines']) ? (array)$last['problem_lines']
            : array_values(array_map(fn($id) => (string)($health['titles'][$id] ?? $id), $l['new_fails']));
        return array_merge($l, ['time' => (int)($last['time'] ?? time()), 'health_before' => (array)($last['health_before'] ?? []),
            'problem_lines' => $named,
            'health_read' => $health['read'],
            'recheck_at' => time() + ($soon ? self::RECHECK : self::REJUDGE)]);
    }

    /** every minute: finish an ended update; at update_hour once a day the check and night install */
    public static function cron(int $hour, string $mode, bool $force = false): array
    {
        // a cron run never queues behind the lock; the next minute tries again
        if (!self::lock(0)) {
            return ['status' => 'busy', 'checked' => false];
        }
        self::unlock();
        self::cleanupJob();
        self::recheck();
        if (empty((json_decode((string)@file_get_contents(self::STATE), true) ?: [])['job'])) {
            self::noticeOpnsenseVersion();
        }
        if (!self::lock(0)) {
            return ['status' => 'busy', 'checked' => false];
        }
        $state = self::loadState();
        $today = date('Y-m-d');
        if (!$force && ((int)date('G') !== $hour || ($state['daily'] ?? '') === $today)) {
            return ['status' => 'ok', 'checked' => false];
        }
        $state['daily'] = $today;
        self::saveState($state);
        self::check();
        $st = self::status();
        self::unlock(); // Health calls configd
        $installed = false;
        $why = '';
        // a test switch is a fail of its own; it must not hide the decision under test
        $fails = array_filter(self::healthSummary()['ids'], fn($id) => !str_starts_with($id, 'test_switch'));
        // View only: CalmWall's own update only when the user starts it
        if (!\OPNsense\CalmWall\CalmWall::viewOnly() && Updates::nightInstall($st['rows']['calmwall'], $mode, $fails !== [], Window::load() !== null)) {
            $r = self::installCalmWall(true);
            $installed = ($r['status'] ?? '') === 'ok';
            $why = (string)($r['message'] ?? '');
        }
        return ['status' => 'ok', 'checked' => true, 'night_install' => $installed, 'why_not' => $why,
            'fails' => array_values($fails)];
    }
}
