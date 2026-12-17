#!/usr/local/bin/php
<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


/*
 * CalmWall engine entry point, called by configd, cron, the boot hook and its own detached runs;
 * prints one JSON object; only one apply or restore runs at a time
 */

require_once('script/load_phalcon.php');

// no key, secret or password in any trace or log line
\OPNsense\CalmWall\Engine\Secrets::quietTraces();

use OPNsense\CalmWall\Adapter\Engine;
use OPNsense\CalmWall\Adapter\EngineLock;
use OPNsense\CalmWall\Adapter\Events;
use OPNsense\CalmWall\Adapter\IdsJobs;
use OPNsense\CalmWall\Adapter\Login;
use OPNsense\CalmWall\Adapter\Restorer;
use OPNsense\CalmWall\Adapter\RootFile;
use OPNsense\CalmWall\Adapter\SetupLast;
use OPNsense\CalmWall\Adapter\Snapshots;
use OPNsense\CalmWall\Adapter\Window;
use OPNsense\CalmWall\Adapter\WizardLease;
use OPNsense\CalmWall\Engine\ConfigdArgs;
use OPNsense\CalmWall\Engine\IdsJob;
use OPNsense\CalmWall\Engine\LanMove;
use OPNsense\CalmWall\Engine\Pending;
use OPNsense\CalmWall\Engine\Retention;

$mode = $argv[1] ?? 'plan';
// configd's arguments, each checked against its kind (the internal modes read their own)
$arg = ConfigdArgs::read($mode, array_slice($argv, 2));
$caller = (ConfigdArgs::SPEC[$mode][0] ?? '') === 'ip' ? $arg[0] : null;

/** the engine lock is taken: say why and for how long */
function busy(): array
{
    $watch = \OPNsense\CalmWall\Adapter\IdsWatch::facts();
    return ['status' => 'busy', 'message' => Pending::busyText(null, $watch['result'] === 'starting' ? 'starting' : '')];
}

/** the window a change is refused for, or the LAN's move that has not run yet */
function waiting(): ?array
{
    if (LanMove::busy(lanMove(), time())) {
        return ['status' => 'busy', 'message' => \OPNsense\CalmWall\Engine\Text::t('The LAN is moving to its new address. Try again in a few minutes.')];
    }
    $p = Window::load();
    if ($p === null) {
        return null;
    }
    $view = Pending::view($p, null, '', time());
    return ['status' => 'pending', 'pending' => $view, 'message' => Pending::busyText($view)];
}

/** the LAN move of the last apply: its actions for the detached runner (lan_move), then its state */
const LAN_MOVE = '/conf/calmwall/lan-move.json';

function lanMove(): ?array
{
    $m = is_file(LAN_MOVE) ? json_decode((string)file_get_contents(LAN_MOVE), true) : null;
    return is_array($m) ? $m : null;
}

function saveLanMove(array $m): void
{
    RootFile::writePrivate(LAN_MOVE, (string)json_encode($m), LOCK_EX);
}

/** open the confirm window for a change that ran (it has a backup) */
function withWindow(array $result, ?string $backup, ?string $caller, string $tag, string $summary, string $userTag = '', ?array $login = null): array
{
    if ($backup === null || $caller === null || $tag === '' || !in_array($result['status'] ?? '', ['ok', 'partial', 'failed'], true)) {
        return $result;
    }
    // the router login changed: the same user confirms after a new login, 5 minutes
    $loginWin = $login !== null && $userTag !== '' ? ['user' => $userTag, 'code' => !empty($login['code'])] : null;
    $opened = Window::open($backup, $caller, $tag, $summary, $loginWin, !empty($result['ids_after']));
    if ($opened === null) {
        // without its window the change could never be undone by itself: undo it now
        $undo = (new Restorer())->restore($backup, $caller, 'rollback', $summary);
        $message = Pending::notWritten($summary, ($undo['status'] ?? '') === 'ok');
        (new Events())->add('config.rolled_back', 'error', 'CalmWall', $message);
        return ['status' => 'failed', 'message' => $message, 'rolled_back' => ($undo['status'] ?? '') === 'ok'];
    }
    $p = Window::update($opened['id'], function (array $p) use ($result) {
        $p['applied'] = (string)$result['status'];
        $p['ids_force'] = !empty($result['ids_force']);
        $p['ids_repair'] = !empty($result['ids_repair']);
        // shown in the confirm dialog: what did not work, and what the user still has to do
        $p['failed_step'] = (string)($result['failed_step'] ?? '');
        $p['warning'] = (string)($result['warning'] ?? '');
        if (!empty($result['setup'])) {
            // the first setup: done only when an apply that worked is confirmed (Window::rollback puts
            // the answers back either way)
            $p['setup'] = in_array($result['status'] ?? '', ['ok', 'partial'], true) ? 'ok' : 'failed';
        }
        return $p;
    }) ?? $opened;
    $result['confirm'] = ['id' => $p['id'], 'deadline' => $p['deadline'],
        'left' => Pending::length($loginWin),
        'summary' => $summary, 'failed_step' => $p['failed_step'], 'warning' => $p['warning'],
        'login' => $loginWin !== null ? ['code' => $loginWin['code']] : null];
    return $result;
}

/**
 * the engine lock (Adapter\EngineLock); only detached processes and the boot hook may wait for it
 * (not configd threads); every configd action and the cron backstop take it non-blocking
 */
function lockOrBusy(bool $wait = false)
{
    $lock = EngineLock::handle();
    if ($lock === null) {
        return null;
    }
    $got = EngineLock::acquire($lock, $wait ? 120 : 0);
    // the watcher and the boot hook roll back even without the lock: a rollback beats a lock
    return $got || $wait ? $lock : null;
}

/** "last" = the backup before the last change */
function backupId(string $arg): ?string
{
    if ($arg === 'last') {
        return Retention::lastChange((new Snapshots())->list())['id'] ?? null;
    }
    return Snapshots::validId($arg) ? $arg : null;
}

try {
    if (in_array($mode, ['snapshots', 'snapshot_open', 'snapshot_create', 'snapshot_delete', 'restore_preview'], true)) {
        $snaps = new Snapshots();
        switch ($mode) {
            case 'snapshots':
                $list = $snaps->list();
                $result = ['status' => 'ok', 'snapshots' => $list, 'last' => Retention::lastChange($list),
                    'free' => (int)@disk_free_space('/conf')];
                break;
            case 'snapshot_open':
                $result = ['status' => 'ok', 'snapshot' => $snaps->open()];
                break;
            case 'snapshot_create':
                $note = mb_substr(trim((string)base64_decode(strtr($arg[0], '-_', '+/'), true)), 0, 200);
                $result = Retention::canCreateManual($snaps->list())
                    ? ['status' => 'ok', 'snapshot' => $snaps->create('manual', 'manual', 'done', ['note' => $note])]
                    : ['status' => 'failed', 'message' => 'limit'];
                break;
            case 'snapshot_delete':
                $meta = Snapshots::validId($arg[0]) ? $snaps->get($arg[0]) : null;
                $result = $meta !== null && $meta['kind'] === 'manual' && $snaps->delete($arg[0])
                    ? ['status' => 'ok'] : ['status' => 'failed'];
                break;
            default: // restore_preview
                $id = backupId($arg[0]);
                $result = $id === null ? ['status' => 'failed', 'message' => Restorer::problemText('not found')]
                    : (new Restorer($snaps))->preview($id);
        }
    } elseif ($mode === 'restore') {
        [$backupArg, $caller, $tag] = $arg;
        if (($lock = lockOrBusy()) === null) {
            $result = busy();
        } elseif (($w = waiting()) !== null) {
            $result = $w;
        } elseif (IdsJobs::active()) {
            // a restore writes Active Protection's settings too: never beside a running job
            $result = ['status' => 'busy', 'message' => \OPNsense\CalmWall\Engine\Text::t('Active Protection is restarting, try again in a minute.')];
        } else {
            $id = backupId($backupArg);
            $result = $id === null ? ['status' => 'failed', 'message' => Restorer::problemText('not found')]
                : (new Restorer())->restore($id, $caller, $backupArg === 'last' ? 'undo' : 'restore');
            $result = withWindow($result, $result['backup'] ?? null, $caller, $tag, (string)($result['summary'] ?? ''));
        }
        if ($lock !== null) {
            flock($lock, LOCK_UN);
        }
    } elseif ($mode === 'apply' || $mode === 'repair' || $mode === 'protection') {
        $tag = (string)($arg[1] ?? '');
        if (($lock = lockOrBusy()) === null && $mode === 'protection') {
            // never refused: done as soon as the engine is free
            IdsJobs::want('protection');
            $result = ['status' => 'queued'];
        } elseif ($lock === null) {
            $result = busy();
        } elseif (IdsJobs::active() && $mode !== 'protection' && array_filter((new Engine())->plan($caller)['plan']['actions'],
            fn($a) => str_starts_with($a['op'], 'ids.')) !== []) {
            $result = ['status' => 'busy', 'message' => \OPNsense\CalmWall\Engine\Text::t('Active Protection is restarting, try again in a minute.')];
        } elseif ($mode === 'protection') {
            $result = (new Engine())->applyProtection($caller); // not a change: allowed during a window
        } elseif (($w = waiting()) !== null) {
            $result = $w;
        } else {
            if ($mode === 'apply') {
                SetupLast::keep();
            }
            // a save applied in the same request (Api\ApplyAfterSave): refused when it was put back already
            $run = $mode === 'apply' ? (string)($arg[4] ?? '') : '';
            if (!in_array($run, ['', '-'], true) && !\OPNsense\CalmWall\Adapter\SaveRuns::start($run)) {
                $result = ['status' => 'failed', 'actions' => 0, 'errors' => [],
                    'message' => \OPNsense\CalmWall\Engine\Text::t('The router took too long to answer, so the change was not saved. Apply again.')];
                flock($lock, LOCK_UN);
                echo \OPNsense\CalmWall\Engine\Json::line($result);
                exit(0);
            }
            $result = (new Engine())->apply($caller, $mode === 'repair', (string)($arg[$mode === 'repair' ? 2 : 3] ?? ''));
            $backup = $result['backup'] ?? null;
            $summary = $backup !== null ? (string)((new Snapshots())->get($backup)['summary'] ?? '') : '';
            if (!empty($result['deferred'])) {
                // the LAN moves (setup wizard): no window, no rollback; detached, after this answer
                saveLanMove(['deferred' => $result['deferred'], 'ids_after' => !empty($result['ids_after']),
                    'setup' => !empty($result['setup']), 'state' => 'waiting', 'since' => time()]);
                exec('/usr/sbin/daemon -f /usr/local/bin/php ' . escapeshellarg(__FILE__) . ' lan_move');
                $result['move'] = ['subnet' => $result['lan_move']['subnet'], 'gateway' => $result['lan_move']['gateway']];
                unset($result['deferred']);
            } elseif (empty($result['instant'])) {
                // domain lists and threat lists cannot cut access: applied at once, everything else confirmed
                $user = (string)($arg[2] ?? '');
                $result = withWindow($result, $backup, $caller, $tag, $summary, $mode === 'apply' ? $user : '');
            }
            $later = isset($result['confirm']) || isset($result['move']);
            if (!empty($result['setup']) && in_array($result['status'] ?? '', ['ok', 'partial'], true) && !$later) {
                SetupLast::done();
            }
            if (!empty($result['ids_after']) && !$later) {
                IdsJobs::start('', 'follow', [], false, !empty($result['ids_repair']));
            }
        }
        if ($lock !== null) {
            flock($lock, LOCK_UN);
        }
    } elseif ($mode === 'login') {
        // the router login: new password / two-step login on or off / session timeout; the
        // secrets come in a 0600 file written by the API, deleted here at once (never an argument)
        [, $tag, $user] = $arg;
        $req = Login::takeRequest((string)$tag);
        if ($req === null) {
            $result = ['status' => 'failed', 'message' => \OPNsense\CalmWall\Engine\Text::t('The request expired. Please try again.')];
        } elseif (($lock = lockOrBusy()) === null) {
            $result = busy();
        } elseif (($w = waiting()) !== null) {
            $result = $w;
            flock($lock, LOCK_UN);
        } else {
            $result = Login::change($req, $caller);
            // a new login is needed for two-step login or a new password: confirm by logging in again
            $needsLogin = ($req['two_step'] ?? null) === 'on' || ($req['password'] ?? null) !== null;
            if ($result['status'] === 'ok' && $needsLogin) {
                $result = withWindow($result, $result['backup'] ?? null, $caller, $tag, (string)$result['summary'], $user,
                    ['code' => ($req['two_step'] ?? null) === 'on']);
            }
            flock($lock, LOCK_UN);
        }
        unset($req);
    } elseif ($mode === 'confirm') {
        [$id, $who, $tag, $user] = $arg;
        // decided under the window's lock, so the watcher cannot start a rollback in between
        $answer = 'not_pending';
        $p = Window::update($id, function (array $p) use (&$answer, $id, $who, $tag, $user) {
            $answer = Pending::confirm($p, $id, $who, $tag, $user, Pending::left($p, IdsJobs::uptime(), time()));
            return $answer === 'ok' ? $p + ['confirmed' => time()] : $p;
        });
        if ($answer === 'ok' && empty($p['confirmed'])) {
            $answer = 'wait'; // the confirm could not be saved, so the rollback may still come
        } elseif ($answer === 'not_pending') {
            $answer = Window::outcome($id) ?? $answer; // a page that polls after the window closed
        }
        if ($answer === 'ok') {
            // the watcher first: one that saves the window between CalmWall's close and its end would bring
            // a confirmed window back, and the backstop would then roll the confirmed change back
            exec('/bin/pkill -F ' . escapeshellarg(Window::PIDFILE) . ' 2>/dev/null');
            Window::close($p, 'confirmed');
            (new Snapshots())->update((string)$p['backup'], ['confirmed' => time()]);
            // the setup wizard's change is confirmed: set up, and the LAN's normal DHCP lease comes back
            if (($p['setup'] ?? '') === 'ok') {
                SetupLast::done();
                WizardLease::settle(true);
            }
            // Suricata's part of the change, after the confirm (never inside the window)
            if (!empty($p['ids_after'])) {
                IdsJobs::start('', 'follow', [], !empty($p['ids_force']), !empty($p['ids_repair']));
            }
        }
        $result = ['status' => $answer === 'ok' ? 'ok' : 'failed', 'answer' => $answer];
    } elseif ($mode === 'pending') {
        [, $tag, $user] = $arg;
        $result = ['status' => 'ok', 'pending' => Pending::view(Window::load(), $caller, $tag, time(), $user)];
    } elseif ($mode === 'lan_move') {
        // detached: the LAN moves once the browser has the apply's answer (LanMove)
        $m = lanMove();
        if ($m !== null && ($m['state'] ?? '') === 'waiting' && !empty($m['deferred'])) {
            sleep(Pending::DROP_AFTER);
            $lock = lockOrBusy(true);
            saveLanMove(['state' => 'running', 'since' => time()] + $m);
            $exec = function (array $actions): ?string {
                $x = new \OPNsense\CalmWall\Adapter\Executor();
                $x->run($actions);
                $bad = array_filter($x->log, fn($l) => ($l['result'] ?? '') === 'failed');
                return $bad === [] ? null : implode('; ', array_map(fn($l) => trim($l['op'] . ': ' . ($l['message'] ?? '')), $bad));
            };
            $result = LanMove::run($m['deferred'], $exec, fn() => (new Engine())->plan(null)['plan']['actions']);
            if ($lock !== null) {
                flock($lock, LOCK_UN);
            }
            if ($result['status'] !== 'ok') {
                (new \OPNsense\CalmWall\Adapter\Events())->add('config.apply_failed', 'error', 'CalmWall', LanMove::eventText($result));
            }
            // the move is planned only by the wizard: a later apply on another page never moves the LAN
            $config = \OPNsense\Core\Config::getInstance();
            $config->lock();
            try {
                $mdl = new \OPNsense\CalmWall\CalmWall();
                $mdl->settings->lan_move = '';
                $mdl->serializeToConfig(false, true);
                $config->save();
            } finally {
                $config->unlock();
            }
            // for the wizard's page, which may still reach the old address when the move failed
            saveLanMove(['state' => $result['moved'] ? 'moved' : 'failed', 'written' => $result['written'],
                'message' => $result['status'] === 'ok' ? '' : LanMove::eventText($result), 'since' => time()]);
            if ($result['moved']) {
                RootFile::writePrivate(LanMove::MOVED, (string)time());
            }
            if ($result['moved'] && !empty($m['setup'])) {
                // the setup is done once the LAN has its new address
                SetupLast::done();
                WizardLease::settle(true);
            }
            if ($result['moved'] && (!empty($m['ids_after']) || $result['ids_after'])) {
                IdsJobs::start('', 'follow', []);
            }
        }
    } elseif ($mode === 'lan_move_state') {
        $m = lanMove();
        $result = ['status' => 'ok', 'state' => (string)($m['state'] ?? 'none'), 'written' => !empty($m['written']),
            'message' => (string)($m['message'] ?? '')];
    } elseif ($mode === 'watch') {
        // detached watcher of one window
        $id = (string)($argv[2] ?? '');
        sleep(Pending::DROP_AFTER); // the apply answer has reached the browser by now
        $p = Window::load();
        if ($p !== null && $p['id'] === $id) {
            // the router login changed: every GUI session logs in again (the confirm is a new login)
            $ended = !empty($p['login']) ? Login::endSessions() : null;
            if ($p['caller'] !== null) {
                Window::dropConnections((string)$p['caller']);
            }
            Window::update($id, function (array $p) use ($ended) {
                if ($ended !== null) {
                    $p['sessions_ended'] = $ended;
                }
                $p['dropped'] = time(); // from now on a confirm proves a new connection
                return $p;
            });
        }
        while (($p = Window::load()) !== null && $p['id'] === $id && Pending::left($p, IdsJobs::uptime(), time()) > 0) {
            sleep(1);
        }
        if ($p !== null && $p['id'] === $id) {
            $lock = lockOrBusy(true);
            if (($p = Window::load()) !== null && $p['id'] === $id) {
                Window::rollback($p, 'timeout');
            }
            if ($lock !== null) {
                flock($lock, LOCK_UN);
            }
        }
        $result = ['status' => 'ok'];
    } elseif ($mode === 'watch_check' || $mode === 'boot') {
        $p = Window::load();
        $result = ['status' => 'ok', 'rolled_back' => false];
        $left = $p === null ? 0.0 : Pending::left($p, IdsJobs::uptime(), time());
        if (Pending::due($p, $left, $mode === 'boot', $mode === 'boot' ? false : Window::watcherAlive())) {
            // cron: never queue behind the lock, the next minute tries again
            $lock = lockOrBusy($mode === 'boot');
            if ($lock === null) {
                echo \OPNsense\CalmWall\Engine\Json::line(['status' => 'busy', 'rolled_back' => false]);
                exit(0);
            }
            if (($p = Window::load()) !== null) {
                $result['rolled_back'] = empty(Window::rollback($p, $mode === 'boot' ? 'boot' : 'cron')['skipped']);
            }
            if ($lock !== null) {
                flock($lock, LOCK_UN);
            }
        }
        // a Protection job whose process is gone, and Off / Stop / Pause still waiting
        if ($mode === 'watch_check') {
            $result['ids_job'] = IdsJobs::check(false);
            // a save whose request died before its apply started: put back
            $result['put_back'] = \OPNsense\CalmWall\Adapter\SaveRuns::sweep();
        }
        // a short DHCP lease the setup wizard left behind (wizard closed, browser gone): back after
        // WizardLease::MAX_AGE; never queued behind a running apply
        if ($mode === 'watch_check' && (string)(new \OPNsense\CalmWall\CalmWall())->settings->wizard_lease !== ''
            && ($lock = lockOrBusy()) !== null) {
            $result['lease_back'] = WizardLease::settle(false);
            flock($lock, LOCK_UN);
        }
    } elseif ($mode === 'lease_boot') {
        // after a restart the wizard is gone: its short lease too (a pending window is rolled back by
        // "boot" first, which gives the lease back itself)
        $lock = lockOrBusy(true);
        $result = ['status' => 'ok', 'lease_back' => WizardLease::settle(true)];
        if ($lock !== null) {
            flock($lock, LOCK_UN);
        }
    } elseif ($mode === 'landing') {
        // the first start of an image install: root's first page after login is CalmWall
        $lock = lockOrBusy(true);
        $result = ['status' => 'ok', 'landing' => \OPNsense\CalmWall\Adapter\Landing::boot()];
        EngineLock::release($lock);
    } elseif ($mode === 'ids_job_start') {
        [$nonce, $op, $data] = $arg;
        $in = json_decode((string)base64_decode(strtr((string)$data, '-_', '+/'), true), true);
        $want = ($no = Engine::refusal()) === null
            ? IdsJob::want($op, is_array($in) ? $in : [], (new \OPNsense\CalmWall\CalmWall())->settingsArray(), time()) : null;
        $result = $no ?? ($want === null ? ['status' => 'failed', 'message' => \OPNsense\CalmWall\Engine\Text::t('This cannot be saved.')]
            : IdsJobs::start((string)$nonce, 'change', $want));
    } elseif ($mode === 'ids_rules_update') {
        // never beside a change, a confirm window, a Protection job or an update install: next night
        // then; the lock is only looked at: Stop and Off never wait for a rule download
        $lock = lockOrBusy();
        EngineLock::release($lock);
        $busy = $lock === null || Window::load() !== null || IdsJobs::active() || \OPNsense\CalmWall\Adapter\Updater::running();
        $result = \OPNsense\CalmWall\Adapter\RuleUpdates::update($busy);
    } elseif ($mode === 'installed') {
        // after an install or upgrade: only what CalmWall already manages; a router in setup or
        // View only keeps its Suricata as it is
        $mdl = new \OPNsense\CalmWall\CalmWall();
        $managed = !\OPNsense\CalmWall\CalmWall::viewOnly() && (string)$mdl->settings->setup_state === 'done';
        $synced = \OPNsense\CalmWall\Adapter\SuricataInclude::sync($managed && (string)$mdl->settings->ids_enabled === '1');
        $result = ['status' => 'ok'];
        if ($managed) {
            $lock = lockOrBusy();
            $result = $lock === null ? busy() : (new Engine())->applyRuleJob();
            EngineLock::release($lock);
        }
        if (!$synced) {
            // the package's install step ignores the answer, so it goes to the events
            $text = \OPNsense\CalmWall\Engine\Text::t('The Active Protection watchdog file %s could not be written or removed.', \OPNsense\CalmWall\Adapter\SuricataInclude::FILE);
            (new \OPNsense\CalmWall\Adapter\Events())->add('protection.ids_include', 'error', 'CalmWall', $text);
            $result = ['status' => 'failed', 'message' => $text] + $result;
        }
    } elseif ($mode === 'ids_rules_job') {
        // the rule update job now: OPNsense's default job taken over, or a new time
        $lock = lockOrBusy();
        $result = $lock === null ? busy() : (new Engine())->applyRuleJob();
        EngineLock::release($lock);
    } elseif ($mode === 'ids_job_view') {
        $result = ['status' => 'ok'] + IdsJobs::view();
    } elseif ($mode === 'ids_job_seen') {
        $result = ['status' => IdsJobs::seen((string)$arg[0]) ? 'ok' : 'failed'];
    } elseif ($mode === 'ids_job') {
        $id = (string)($argv[2] ?? '');
        $how = (string)($argv[3] ?? '');
        if (preg_match('/^[0-9a-f]{16}$/', $id) === 1 && in_array($how, ['run', 'recover', 'boot'], true)) {
            IdsJobs::run($id, $how);
        }
        $result = ['status' => 'ok'];
    } elseif ($mode === 'ids_job_boot') {
        $result = ['status' => 'ok', 'job' => IdsJobs::check(true)];
    } elseif ($mode === 'protection_wait') {
        IdsJobs::runWanted(fn() => (new Engine())->applyProtection(null));
        $result = ['status' => 'ok'];
    } elseif ($mode === 'ids_off') {
        // only View only and the downgrade guard refuse Off; otherwise it is saved and applies now or after the lock
        if (($no = Engine::refusal()) !== null) {
            $result = $no;
        } else {
            IdsJobs::off();
            if (($lock = lockOrBusy()) === null) {
                IdsJobs::want('off');
                $result = ['status' => 'queued'];
            } else {
                $result = (new Engine())->applyIds();
                flock($lock, LOCK_UN);
            }
        }
    } elseif ($mode === 'end_again') {
        // what an apply or stop could not end; the rules are already in place, so no confirm window
        if (($lock = lockOrBusy()) === null) {
            $result = busy();
        } else {
            $result = (new Engine())->endAgain();
            flock($lock, LOCK_UN);
        }
    } elseif ($mode === 'ids_apply') {
        // threat protection only: Off (one click, at once), Alert only for a signature; no confirm window
        if (($lock = lockOrBusy()) === null) {
            $result = busy();
        } else {
            $result = (new Engine())->applyIds();
            flock($lock, LOCK_UN);
        }
    } elseif (($mode === 'ids_watch' || $mode === 'ids_boot') && \OPNsense\CalmWall\CalmWall::viewOnly()) {
        // View only: CalmWall neither restarts the user's Suricata nor shortens its log
        $result = ['status' => 'ok', 'action' => 'view'];
    } elseif ($mode === 'ids_boot' && IdsJobs::active()) {
        // a Protection job cut off by the restart is being finished: it reads the minute watchdog
        $result = ['status' => 'ok', 'action' => 'job'];
    } elseif ($mode === 'ids_watch' || $mode === 'ids_boot') {
        // the engine lock only when the watchdog has to apply, never every minute: a person's apply
        // must not get "busy" because of the watchdog
        $lock = null;
        // an apply (or restore) is running right now: it restarts Suricata itself, do not judge it now
        $probe = lockOrBusy();
        $applying = $probe === null;
        if ($probe !== null) {
            flock($probe, LOCK_UN);
        }
        $result = \OPNsense\CalmWall\Adapter\IdsWatch::check($mode === 'ids_boot', function () use (&$lock) {
            $lock = lockOrBusy();
            return $lock !== null;
        }, $applying);
        if ($lock !== null) {
            flock($lock, LOCK_UN);
        }
        // the Suricata log guard: also when protection is off, the log may still grow
        $result['log'] = \OPNsense\CalmWall\Adapter\LogGuard::tick()['action'];
    } elseif ($mode === 'plan') {
        $result = (new Engine())->plan($caller);
    } elseif ($mode === 'leave_plan') {
        $result = (new Engine())->planLeave($arg[0] === '1');
    } else {
        $result = ['status' => 'error', 'message' => 'unknown mode'];
    }
} catch (\Throwable $e) {
    syslog(LOG_ERR, 'calmwall: ' . \OPNsense\CalmWall\Engine\Secrets::exception($e));
    $result = ['status' => 'error', 'message' => \OPNsense\CalmWall\Engine\Secrets::mask($e->getMessage())];
}
echo \OPNsense\CalmWall\Engine\Json::line($result);
