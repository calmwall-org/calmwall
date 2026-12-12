<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Migrations;

use OPNsense\Base\BaseModelMigration;
use OPNsense\CalmWall\Engine\Templates;
use OPNsense\Core\Config;

/**
 * 0.2.0: "profile" becomes template, access level and toggles, "dns_mode"/"dns_servers" dns1/dns2;
 * read from config.xml, as the model lacks the 0.1.0 fields.
 */
class M0_2_0 extends BaseModelMigration
{
    public function run($model)
    {
        $old = [];
        foreach (Config::getInstance()->object()->xpath('/*/OPNsense/CalmWall/networks/network') as $node) {
            $old[(string)$node->attributes()['uuid']] = [
                'profile' => (string)$node->profile,
                'dns_mode' => (string)$node->dns_mode,
                'dns_servers' => (string)$node->dns_servers,
            ];
        }
        foreach ($model->networks->network->iterateItems() as $uuid => $network) {
            if (!isset($old[$uuid])) {
                continue;
            }
            foreach (Templates::fromProfile($old[$uuid]['profile']) as $field => $value) {
                $network->$field = is_bool($value) ? ($value ? '1' : '0') : $value;
            }
            // search domain "lan" like new networks; the DHCP range still
            // has the system domain, so the network waits for the next apply
            M0_2_1::defaultSearchDomain($network);
            if ($old[$uuid]['dns_mode'] === 'custom') {
                $servers = array_values(array_filter(array_map('trim', explode(',', $old[$uuid]['dns_servers']))));
                $network->dns1 = $servers[0] ?? '';
                $network->dns2 = $servers[1] ?? '';
            }
        }
    }
}
