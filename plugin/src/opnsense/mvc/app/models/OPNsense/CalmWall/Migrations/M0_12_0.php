<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Migrations;

use OPNsense\Base\BaseModelMigration;
use OPNsense\Core\Config;

/**
 * 0.12.0: only a fresh install gets the DNS over TLS default; an existing CalmWall without a stored
 * upstream keeps recursive, the default it had.
 */
class M0_12_0 extends BaseModelMigration
{
    public function run($model)
    {
        $stored = Config::getInstance()->object()->OPNsense->CalmWall ?? null;
        if ($stored === null || count($stored->children()) === 0) {
            return; // fresh install
        }
        if (trim((string)($stored->settings->dns_upstream ?? '')) === '') {
            $model->settings->dns_upstream = 'recursive';
        }
    }
}
