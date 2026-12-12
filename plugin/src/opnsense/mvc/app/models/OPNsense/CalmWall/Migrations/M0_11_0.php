<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Migrations;
namespace OPNsense\CalmWall\Migrations;

use OPNsense\Base\BaseModelMigration;
use OPNsense\Core\Config;

/**
 * 0.11.0: an existing CalmWall is set up and stays in Advanced mode (Simple is offered once);
 * a fresh install keeps the defaults: the setup wizard, then Simple mode.
 */
class M0_11_0 extends BaseModelMigration
{
    public function run($model)
    {
        $stored = Config::getInstance()->object()->OPNsense->CalmWall ?? null;
        if ($stored === null || count($stored->children()) === 0) {
            return; // fresh install
        }
        $model->settings->setup_state = 'done';
        $model->settings->ui_mode = 'advanced';
        $model->settings->simple_offer = 'show';
    }
}
