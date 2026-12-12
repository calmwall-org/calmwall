#!/usr/local/bin/php
<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


/* CalmWall and OPNsense updates, called by configd, cron, the boot hook and update.sh. Prints one JSON object. */

require_once('script/load_phalcon.php');

// no key, secret or password in any trace or log line
\OPNsense\CalmWall\Engine\Secrets::quietTraces();

use OPNsense\CalmWall\Adapter\Updater;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\ConfigdArgs;

[$mode, $key, $how] = ConfigdArgs::read('updates', array_slice($argv, 1));
$mode = $mode ?: 'status';

try {
    switch ($mode) {
        case 'status':
            $result = Updater::status();
            break;
        case 'check':
            $result = Updater::check();
            $result = ($result['status'] ?? '') === 'ok' ? Updater::status() : $result;
            break;
        case 'answer':
            $result = Updater::answer((string)$key, (string)$how);
            break;
        case 'install':
            $result = Updater::installCalmWall();
            break;
        case 'install_opnsense':
            $result = Updater::installOpnsense((string)$key);
            break;
        case 'undo':
            $result = (Updater::loadState()['last']['kind'] ?? '') === 'opnsense' ? Updater::undoOpnsense() : Updater::undoCalmWall();
            break;
        case 'cron':
            $s = (new CalmWall())->settingsArray();
            $result = Updater::cron((int)($s['update_hour'] ?? 3), (string)($s['update_mode'] ?? 'ask'), $key === 'now');
            break;
        case 'finish':
            $result = Updater::finish($key === '1');
            break;
        case 'boot':
            // let the services start before Health judges an update (read without the state lock)
            $peek = json_decode((string)@file_get_contents(Updater::STATE), true);
            if (($peek['job']['kind'] ?? '') === 'opnsense') {
                sleep(Updater::settleWait());
                Updater::finishOpnsense(true);
            }
            Updater::cleanupJob();
            $result = ['status' => 'ok', 'opnsense_updated' => Updater::noticeOpnsenseVersion()];
            break;
        default:
            $result = ['status' => 'error', 'message' => 'unknown mode'];
    }
} catch (\Throwable $e) {
    syslog(LOG_ERR, 'calmwall updates: ' . \OPNsense\CalmWall\Engine\Secrets::exception($e));
    $result = ['status' => 'error', 'message' => \OPNsense\CalmWall\Engine\Secrets::mask($e->getMessage())];
}
echo \OPNsense\CalmWall\Engine\Json::line($result);
