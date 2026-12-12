#!/usr/local/bin/php
<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

/* Monitoring numbers, root only; stats_tick keeps the day's DNS counter across Unbound restarts. */

require_once('script/load_phalcon.php');

// no key, secret or password in any trace or log line
\OPNsense\CalmWall\Engine\Secrets::quietTraces();

use OPNsense\CalmWall\Adapter\Stats;
use OPNsense\CalmWall\CalmWall;

$mode = $argv[1] ?? 'get';
if ($mode === 'tick') {
    Stats::tick();
    echo \OPNsense\CalmWall\Engine\Json::line(['status' => 'ok']);
    exit(0);
}
$day = (int)((new CalmWall())->settingsArray()['month_start_day'] ?? 1);
echo \OPNsense\CalmWall\Engine\Json::line(['status' => 'ok', 'stats' => Stats::collect($day)]);
