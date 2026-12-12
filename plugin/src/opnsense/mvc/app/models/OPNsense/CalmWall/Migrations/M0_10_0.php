<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Migrations;

use OPNsense\Base\BaseModelMigration;
use OPNsense\CalmWall\Engine\Filters;

/**
 * 0.10.0: the most common filter combination becomes router-wide and every other one (Kids always)
 * gets "Own DNS filter settings", so nothing changes for anyone.
 */
class M0_10_0 extends BaseModelMigration
{
    public function run($model)
    {
        $s = $model->settings;
        $lan = ['dns_filter' => (string)$s->lan_dns_filter, 'dns_allow' => (string)$s->lan_dns_allow,
            'dns_block' => (string)$s->lan_dns_block];
        $nets = ['lan' => $lan];
        foreach ($model->networks->network->iterateItems() as $uuid => $network) {
            if ((string)$network->template !== 'kids') {
                $nets[$uuid] = ['dns_filter' => (string)$network->dns_filter, 'dns_allow' => (string)$network->dns_allow,
                    'dns_block' => (string)$network->dns_block];
            }
        }
        $common = Filters::mostCommon($nets);
        foreach ($common as $field => $value) {
            $s->$field = $value;
        }
        $s->lan_dns_own = Filters::combo($lan) === $common ? '0' : '1';
        foreach ($model->networks->network->iterateItems() as $network) {
            $own = in_array((string)$network->template, Filters::OWN_TEMPLATES, true) || Filters::combo([
                'dns_filter' => (string)$network->dns_filter, 'dns_allow' => (string)$network->dns_allow,
                'dns_block' => (string)$network->dns_block]) !== $common;
            $network->dns_own = $own ? '1' : '0';
        }
    }
}
