<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Migrations;

use OPNsense\Base\BaseModelMigration;

/**
 * An earlier 0.2.0 build left the search domain empty; the next apply writes "lan" to the DHCP range.
 */
class M0_2_1 extends BaseModelMigration
{
    public function run($model)
    {
        foreach ($model->networks->network->iterateItems() as $network) {
            self::defaultSearchDomain($network);
        }
    }

    public static function defaultSearchDomain($network): void
    {
        if ((string)$network->search_domain !== '') {
            return;
        }
        $network->search_domain = 'lan';
        if (in_array((string)$network->state, ['applied', 'error'], true)) {
            $network->state = 'pending';
            $network->state_message = 'Search domain set to "lan" by the update. Apply to use it.';
        }
    }
}
