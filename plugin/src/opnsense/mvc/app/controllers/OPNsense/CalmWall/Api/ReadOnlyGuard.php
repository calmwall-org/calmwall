<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\CalmWall\Adapter\ApiUser;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Secrets;
use OPNsense\CalmWall\Engine\Text;

/** The API's read-only states (Strict security, View only, the downgrade guard): which POSTs still run. */
trait ReadOnlyGuard
{
    /** POST actions that change nothing */
    public static array $readsByPost = [
        'dns/get', 'dns/preview', 'dns/check', 'events/search', 'ids/get', 'ids/preview', 'networks/search', 'networks/get',
        'networks/check', 'networks/preview', 'networks/plan', 'networks/repair_preview', 'protection/get', 'ids/job',
        'security/get', 'settings/get', 'setup/preview', 'threats/get', 'threats/preview',
    ];

    /** View only: besides the reads, CalmWall's own update and its removal */
    public static array $viewAllowed = ['updates/check', 'updates/install', 'leave/run', 'leave/remove'];

    /** while the settings are newer: besides the reads, the ways out (restore, Undo, updating CalmWall) */
    public static array $readOnlyAllowed = [
        'protection/restore', 'changes/undo', 'changes/confirm', 'health/unblock', 'snapshots/create', 'snapshots/restore',
        'snapshots/delete', 'updates/check', 'updates/answer', 'updates/install', 'updates/install_opnsense', 'updates/undo',
        'updates/settings',
    ];

    public function beforeExecuteRoute($dispatcher)
    {
        // before OPNsense authenticates the call: no key or secret in any trace
        Secrets::quietTraces();
        $ok = parent::beforeExecuteRoute($dispatcher);
        if ($ok === false || !$this->request->isPost()) {
            return $ok;
        }
        // OPNsense's Dispatcher knows only the action; the controller is this class
        $controller = preg_replace('/Controller$/', '', substr(strrchr(static::class, '\\'), 1));
        $route = $controller . '/' . (string)$dispatcher->getActionName();
        $norm = fn(string $r) => strtolower(str_replace(['_', '-'], '', $r));
        $listed = fn(array $routes) => in_array($norm($route), array_map($norm, $routes), true);
        if ($listed(self::$readsByPost)) {
            return $ok;
        }
        if (!ApiUser::root()) {
            return $this->refused(['strict_security' => true, 'message' => self::strictSecurityText()]);
        }
        if (CalmWall::viewOnly()) {
            if ($listed(self::$viewAllowed)) {
                return $ok;
            }
            return $this->refused(['view_only' => true, 'message' => self::viewOnlyText()]);
        }
        if ($listed(self::$readOnlyAllowed) || ($v = CalmWall::newerSettings()) === null) {
            return $ok;
        }
        return $this->refused(['read_only' => true, 'message' => CalmWall::newerSettingsText($v)]);
    }

    public static function strictSecurityText(): string
    {
        return Text::t('CalmWall changes nothing while OPNsense\'s Strict security is on. Turn it off in System › Settings › Administration and restart the router.');
    }

    public static function viewOnlyText(): string
    {
        return Text::t('View only: CalmWall only shows what this router has. It changes nothing.');
    }

    private function refused(array $why): bool
    {
        $this->response->setContentType('application/json', 'UTF-8');
        $this->response->setContent(json_encode(['status' => 'failed', 'result' => 'failed'] + $why));
        $this->response->send();
        return false;
    }
}
