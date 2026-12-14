#!/usr/local/bin/php
<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


/*
 * Re-apply after a backup restore, run by Adapter\Restorer as root ("pre" before, "post" after the
 * copy is loaded); the same building blocks as OPNsense's interface apply and rc.reload_all
 */

require_once('config.inc');
require_once('interfaces.inc');
require_once('filter.inc');
require_once('system.inc');
require_once('util.inc');
@ini_set('zend.exception_ignore_args', '1'); // no secrets in traces (Engine\Secrets)
require_once('plugins.inc');

$phase = $argv[1] ?? '';
// only the plan file Restorer made with tempnam(): a root-owned regular file, never a link
$file = (string)($argv[2] ?? '');
$ok = preg_match('#^/tmp/cw-restore-[A-Za-z0-9]{1,32}$#', $file) === 1 && !is_link($file) && is_file($file) && fileowner($file) === 0;
$plan = $ok ? json_decode((string)file_get_contents($file), true) : null;
if (!is_array($plan) || !in_array($phase, ['pre', 'post'], true)) {
    echo \OPNsense\CalmWall\Engine\Json::line(['status' => 'error', 'message' => 'usage: reapply.php pre|post <plan.json>']);
    exit(1);
}
$done = [];
ob_start(); // the legacy functions may print; only this script's JSON goes to stdout
if ($phase === 'pre') {
    foreach ($plan['reset'] ?? [] as $id) {
        if (isset($config['interfaces'][$id])) {
            interface_reset($id);
            $done[] = "reset $id";
        }
    }
} else {
    // VLAN devices: create the ones of the copy, destroy the ones in /tmp/.vlans.removed
    mwexecf('/usr/local/opnsense/scripts/interfaces/reconfigure_vlans.php');
    $done[] = 'vlans';
    $configure = array_values(array_filter($plan['configure'] ?? [], fn($id) => isset($config['interfaces'][$id])));
    foreach ($configure as $id) {
        interface_configure(false, $id, true, false, true);
        $done[] = "configure $id";
    }
    if (!empty($configure)) {
        system_routing_configure(false, $configure);
    }
    ifgroup_setup();
    plugins_configure('dhcp');
    plugins_configure('dns');
    filter_configure_sync();
    system_cron_configure();
    $done[] = 'groups, dhcp, dns, filter, cron';
}
$noise = trim((string)ob_get_clean());
echo \OPNsense\CalmWall\Engine\Json::line(['status' => 'ok', 'done' => $done, 'output' => mb_substr($noise, 0, 2000)]);
