<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;
namespace OPNsense\CalmWall\Api;

use OPNsense\CalmWall\Adapter\Login;
use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Backups;
use OPNsense\CalmWall\Adapter\RootFile;
use OPNsense\CalmWall\Engine\ConfigdArgs;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\CalmWall\Engine\Updates;
use OPNsense\Core\Config;

/** Updates: three rows that are never mixed: CalmWall, OPNsense minor, OPNsense major. */
class UpdatesController extends ApiControllerBase
{
    use ReadOnlyGuard;

    private const PROGRESS = '/tmp/pkg_upgrade.progress';

    /** configd fills every %s: always three arguments */
    private static function call(array $args, int $timeout = 60): array
    {
        $args = array_map(fn($a) => $a === '' ? '-' : $a, array_pad($args, 3, '-'));
        return Backups::call('updates', $args, $timeout);
    }

    public function statusAction()
    {
        $r = self::call(['status']);
        if (($r['status'] ?? '') === 'ok') {
            $s = (new CalmWall())->settingsArray();
            $r['settings'] = ['mode' => $s['update_mode'], 'hour' => $s['update_hour']];
        }
        return $r;
    }

    public function checkAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $r = self::call(['check'], 600);
        if (($r['status'] ?? '') === 'busy') {
            $r['message'] = Text::t('OPNsense is busy with an update right now. Try again later.');
        }
        return $r;
    }

    public function answerAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $key = (string)$this->request->getPost('key');
        $how = (string)$this->request->getPost('how');
        if (!in_array($key, Updates::KEYS, true) || !ConfigdArgs::value('update_how', $how)) {
            return ['status' => 'failed'];
        }
        return self::call(['answer', $key, $how]);
    }

    public function installAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        if (($no = Login::refuseNonAdmin((string)$this->getUserName())) !== null) {
            return $no;
        }
        return self::call(['install'], 300);
    }

    public function installOpnsenseAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        if (($no = Login::refuseNonAdmin((string)$this->getUserName())) !== null) {
            return $no;
        }
        $key = (string)$this->request->getPost('key');
        if (!in_array($key, ['minor', 'major'], true)) {
            return ['status' => 'failed'];
        }
        return self::call(['install_opnsense', $key], 300);
    }

    public function undoAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        if (($no = Login::refuseNonAdmin((string)$this->getUserName())) !== null) {
            return $no;
        }
        return self::call(['undo'], 120);
    }

    /** the firmware log while an update runs: the last lines and whether it is done */
    public function progressAction()
    {
        $log = (string)RootFile::read(self::PROGRESS);
        $lines = array_slice(array_filter(explode("\n", $log), fn($l) => trim($l) !== ''), -40);
        return ['status' => 'ok', 'done' => str_contains($log, '***DONE***') || $log === '',
            'reboot' => str_contains($log, '***REBOOT***'),
            'log' => array_values(array_filter($lines, fn($l) => !str_starts_with($l, '***')))];
    }

    public function settingsAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $mode = (string)$this->request->getPost('mode');
        $hour = (string)$this->request->getPost('hour');
        if (!in_array($mode, ['ask', 'auto'], true) || !ctype_digit($hour) || (int)$hour > 23) {
            return ['status' => 'failed', 'message' => Text::t('Choose "Ask me first" or an hour for automatic fixes.')];
        }
        // not a network change: no backup and no confirm window
        Config::getInstance()->lock();
        $mdl = new CalmWall();
        $moved = (string)$mdl->settings->update_hour !== $hour;
        $mdl->settings->update_mode = $mode;
        $mdl->settings->update_hour = $hour;
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        if ($moved) {
            // the rule update job leaves the new install hour now (when busy: with the next apply)
            Backups::call('ids_rules_job');
        }
        return ['status' => 'ok'];
    }
}
