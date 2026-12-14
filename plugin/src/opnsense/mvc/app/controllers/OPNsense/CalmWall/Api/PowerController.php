<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Login;
use OPNsense\CalmWall\Adapter\Power;

/** POST power/restart, POST power/shutdown: never in View only (the guard refuses them there) */
class PowerController extends ApiControllerBase
{
    use ReadOnlyGuard;

    public function restartAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        return $this->ask('restart');
    }

    public function shutdownAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        return $this->ask('shutdown');
    }

    private function ask(string $action): array
    {
        if (($no = Login::refuseNonAdmin((string)$this->getUserName())) !== null) {
            return $no;
        }
        return Power::request($action);
    }
}
