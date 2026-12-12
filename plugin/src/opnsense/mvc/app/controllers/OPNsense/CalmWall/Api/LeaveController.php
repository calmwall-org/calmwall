<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\CalmWall\Adapter\Login;
use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Backups;
use OPNsense\CalmWall\Adapter\Events;
use OPNsense\CalmWall\Adapter\RootFile;
use OPNsense\CalmWall\Adapter\Updater;
use OPNsense\CalmWall\Adapter\Window;
use OPNsense\CalmWall\Adapter\WizardLease;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Configd;
use OPNsense\CalmWall\Engine\Leave;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;

/** Remove CalmWall: keep the network, or remove everything CalmWall made (then the normal confirm window). */
class LeaveController extends ApiControllerBase
{
    use ReadOnlyGuard;

    private const RUN = '/conf/calmwall/leave-run.json';

    public function previewAction()
    {
        $mdl = new CalmWall();
        $s = $mdl->settingsArray();
        $traps = Leave::traps($s, $mdl->networksArray());
        // View only: CalmWall made nothing here, so there is only "keep my network", without options
        $advanced = $s['ui_mode'] !== 'simple' && !CalmWall::viewOnly();
        return ['status' => 'ok', 'blockers' => self::blockers(), 'traps' => ['stop' => $traps['stop'], 'paused' => array_values($traps['paused'])],
            'ids_on' => !empty($s['ids_enabled']), 'ids_blocking' => !empty($s['ids_enabled']) && $s['ids_mode'] === 'block',
            'stays' => Leave::stays($traps, false, !empty($s['ids_enabled'])), 'advanced' => $advanced,
            'everything' => $advanced ? self::plan((string)$this->request->get('lift') === '1') : null];
    }

    public function runAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        if (($no = Login::refuseNonAdmin((string)$this->getUserName())) !== null) {
            return $no;
        }
        if (($b = self::blockers()) !== []) {
            return ['status' => 'failed', 'message' => implode(' ', $b)];
        }
        $mode = (string)$this->request->getPost('mode');
        $lift = (string)$this->request->getPost('lift') === '1';
        if ($mode !== 'keep' && CalmWall::viewOnly()) {
            return ['status' => 'failed', 'view_only' => true, 'message' => self::viewOnlyText()];
        }
        $s = (new CalmWall())->settingsArray();
        if ($mode === 'everything') {
            if ($s['ui_mode'] === 'simple') {
                return ['status' => 'failed', 'message' => Text::t('Removing everything is only possible in Advanced mode.')];
            }
            if (!Leave::typed((string)$this->request->getPost('word'))) {
                return ['status' => 'failed', 'message' => Text::t('Type %s to continue.', Leave::WORD)];
            }
            $plan = self::plan($lift);
            if (($plan['status'] ?? '') !== 'ok' || $plan['errors'] !== []) {
                return ['status' => 'failed', 'message' => $plan['message'] ?? implode(' ', $plan['errors'])];
            }
            if ($plan['digest'] !== (string)$this->request->getPost('digest')) {
                return ['status' => 'failed', 'changed' => true,
                    'message' => Text::t('Something changed since the list was shown. Look at the new list, then remove.')];
            }
            if (!Backups::beforeChange()) {
                return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was changed.')];
            }
            self::change(function (CalmWall $mdl) use ($lift) {
                [$settings, $networks] = Leave::nothing($mdl->settingsArray(), $mdl->networksArray(), $lift);
                foreach (array_keys($networks) as $uuid) {
                    $mdl->getNodeByReference('networks.network.' . $uuid)->state = 'deleting';
                }
                foreach (['dns_filter', 'lan_dns_filter', 'lan_dns_own', 'ids_enabled', 'doh_strict', 'threat_lists_off', 'emergency_stop'] as $f) {
                    $mdl->settings->$f = (string)$settings[$f];
                }
            });
            self::ran('everything', $plan['actions'] > 0);
            (new Events())->add('calmwall.leaving', 'warning', 'CalmWall', Text::t('Removing CalmWall and everything it made.'));
            // a stop that is still on stays in OPNsense as a rule, so the last screen says so
            return ['status' => 'ok', 'next' => 'apply',
                'stays' => array_slice(Leave::stays(['stop' => !empty($s['emergency_stop']), 'paused' => []], $lift, false), 1)];
        }
        if ($mode !== 'keep') {
            return ['status' => 'failed'];
        }
        $note = rtrim(strtr(base64_encode(Text::t('Before removing CalmWall')), '+/', '-_'), '=');
        if ((Backups::call('snapshot_create', [$note])['status'] ?? '') !== 'ok' && !Backups::beforeChange()) {
            return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was changed.')];
        }
        WizardLease::settle(true);
        $traps = Leave::traps($s, (new CalmWall())->networksArray());
        $warnOnly = (string)$this->request->getPost('warn_only') === '1' && $s['ui_mode'] !== 'simple' && !empty($s['ids_enabled']);
        if ($lift && ($traps['stop'] || $traps['paused'] !== [])) {
            self::change(function (CalmWall $mdl) use ($traps) {
                $mdl->settings->emergency_stop = '0';
                foreach (array_keys($traps['paused']) as $uuid) {
                    $mdl->getNodeByReference('networks.network.' . $uuid)->paused = '0';
                }
            });
            $r = json_decode((string)(new Backend())->configdpRun('calmwall protection', [$this->request->getClientAddress() ?: '-'], false, 300), true);
            if (($r['status'] ?? '') !== 'ok') {
                return ['status' => 'failed', 'message' => Text::t('The Emergency stop or pause could not be lifted. Nothing was removed.')];
            }
        }
        if ($warnOnly) {
            self::change(fn(CalmWall $mdl) => $mdl->settings->ids_mode = 'alert');
            $r = json_decode((string)(new Backend())->configdRun('calmwall ids_apply', false, 600), true);
            if (($r['status'] ?? '') !== 'ok') {
                return ['status' => 'failed', 'message' => Text::t('Active Protection could not be switched to warn only. Nothing was removed.')];
            }
        }
        self::ran('keep', false);
        (new Events())->add('calmwall.leaving', 'warning', 'CalmWall', Text::t('Removing CalmWall; the network stays as it is.'));
        return ['status' => 'ok', 'next' => 'remove', 'stays' => Leave::stays($traps, $lift, !empty($s['ids_enabled']))];
    }

    public function removeAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        if (($no = Login::refuseNonAdmin((string)$this->getUserName())) !== null) {
            return $no;
        }
        if (($b = self::blockers()) !== []) {
            return ['status' => 'failed', 'message' => implode(' ', $b)];
        }
        $why = Leave::mayRemove(self::json(self::RUN), self::json(Window::LAST), time());
        if ($why !== null) {
            return ['status' => 'failed', 'message' => $why];
        }
        // OPNsense's own removal, detached: it ends this API, so it must not run inside the request
        $problem = Configd::problem('firmware remove', (string)(new Backend())->configdRun('firmware remove os-calmwall'));
        if ($problem !== null) {
            return ['status' => 'failed', 'message' => Text::t('OPNsense did not start the removal: %s.', $problem)];
        }
        @unlink(self::RUN); // one removal per run
        (new Events())->add('calmwall.removed', 'warning', 'CalmWall', Text::t('CalmWall is being removed through OPNsense\'s firmware.'));
        return ['status' => 'ok'];
    }

    /** $confirm: the browser applies a change next, and the package waits for its confirm */
    private static function ran(string $mode, bool $confirm): void
    {
        RootFile::writePrivate(self::RUN, (string)json_encode(['mode' => $mode, 'time' => time(), 'confirm' => $confirm]), LOCK_EX);
    }

    private static function json(string $path): ?array
    {
        $v = json_decode((string)RootFile::read($path), true);
        return is_array($v) ? $v : null;
    }

    private static function blockers(): array
    {
        // the engine's lock (scripts/calmwall/apply.php): held while a change is applied
        $lock = @fopen('/var/run/calmwall-apply.lock', 'r');
        $applying = $lock !== false && !flock($lock, LOCK_SH | LOCK_NB);
        if ($lock !== false) {
            fclose($lock);
        }
        return Leave::blockers(Window::load() !== null, Updater::running(), $applying);
    }

    private static function plan(bool $lift): array
    {
        $r = json_decode(trim((string)(new Backend())->configdpRun('calmwall leave_plan', [$lift ? '1' : '0'], false, 120)), true);
        return is_array($r) ? $r : ['status' => 'error', 'message' => Text::t('The CalmWall engine did not answer.'), 'lines' => [], 'errors' => []];
    }

    private static function change(callable $fn): void
    {
        $config = Config::getInstance();
        $config->lock();
        try {
            $mdl = new CalmWall();
            $fn($mdl);
            $mdl->serializeToConfig(false, true);
            $config->save();
        } finally {
            $config->unlock();
        }
    }
}
