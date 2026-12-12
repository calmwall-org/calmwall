<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Migrations;

use OPNsense\Base\BaseModelMigration;
use OPNsense\CalmWall\Engine\Filters;

/** 0.6.0: every network gets its template's default filter level; the filters come with the next apply. */
class M0_6_0 extends BaseModelMigration
{
    public function run($model)
    {
        foreach ($model->networks->network->iterateItems() as $network) {
            $network->dns_filter = Filters::templateDefault((string)$network->template);
        }
    }
}
