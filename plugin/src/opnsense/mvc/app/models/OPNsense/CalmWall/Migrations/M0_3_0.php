<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Migrations;

use OPNsense\Base\BaseModelMigration;
use OPNsense\CalmWall\Engine\Rules;

/**
 * Existing networks get their rules on the next apply, never by the package install itself.
 */
class M0_3_0 extends BaseModelMigration
{

    public function run($model)
    {
        foreach ($model->networks->network->iterateItems() as $network) {
            if ((string)$network->state === 'applied') {
                $network->state = 'pending';
                $network->state_message = Rules::UPGRADE_NOTE;
            }
        }
    }
}
