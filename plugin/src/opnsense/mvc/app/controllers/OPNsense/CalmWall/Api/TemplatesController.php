<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Engine\Templates;

/** GET /api/calmwall/templates/list */
class TemplatesController extends ApiControllerBase
{
    use ReadOnlyGuard;

    public function listAction()
    {
        // hidden ones too (flag "hidden"): the app offers only visible tiles, but shows the
        // template of an existing network (e.g. an old "Custom" one) with its defaults
        $ram = (int)round((int)trim((string)@shell_exec('/sbin/sysctl -n hw.physmem 2>/dev/null')) / 1048576);
        return ['templates' => Templates::all(true),
            // DNS filter levels: about how many names, the memory they need and the RAM guard
            'dns_filters' => \OPNsense\CalmWall\Engine\Filters::choices($ram),
            'dns_filter_kids' => \OPNsense\CalmWall\Engine\Filters::kidsExtra(),
            // what "router-wide" means on the network form
            'router_dns' => self::routerDns(),
            'dns_list_info' => \OPNsense\CalmWall\Engine\Filters::listInfo()];
    }

    private static function routerDns(): array
    {
        $F = \OPNsense\CalmWall\Engine\Filters::class;
        $s = (new \OPNsense\CalmWall\CalmWall())->settingsArray();
        return ['filter' => $s['dns_filter'], 'filter_name' => $F::levelName($s['dns_filter']),
            'allow' => count($F::domains($s['dns_allow'])), 'block' => count($F::domains($s['dns_block']))];
    }
}
