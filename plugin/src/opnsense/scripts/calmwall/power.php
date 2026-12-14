#!/usr/local/bin/php
<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

/* restart or shut down a few seconds after the request, so the answer still reaches the page */

require_once('script/load_phalcon.php');

// no key, secret or password in any trace or log line
\OPNsense\CalmWall\Engine\Secrets::quietTraces();

use OPNsense\CalmWall\Engine\ConfigdArgs;

[$action] = ConfigdArgs::read('power', array_slice($argv, 1));
$cmd = ['restart' => '/usr/local/etc/rc.reboot', 'shutdown' => '/usr/local/etc/rc.halt'][$action] ?? null;
if ($cmd === null) {
    echo "unknown power action\n";
    exit(1);
}
exec('/usr/sbin/daemon -f /bin/sh -c ' . escapeshellarg("sleep 3; $cmd"));
echo "OK\n";
