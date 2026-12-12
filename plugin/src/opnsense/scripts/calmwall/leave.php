#!/usr/local/bin/php
<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

/*
 * Runs before the package goes (never on an upgrade): gives back only the wizard's short DHCP lease.
 * An emergency stop or a pause is never lifted here, as that opens access; it only says so.
 */

require_once('script/load_phalcon.php');

\OPNsense\CalmWall\Engine\Secrets::quietTraces();

use OPNsense\CalmWall\Adapter\Window;
use OPNsense\CalmWall\Adapter\WizardLease;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Leave;

try {
    $mdl = new CalmWall();
    $s = $mdl->settingsArray();
    if (Window::load() !== null) {
        echo "CalmWall: a change was waiting for its confirmation; it stays as it is now.\n";
    } elseif (WizardLease::settle(true)) {
        echo "CalmWall: the LAN's DHCP lease is back to its value before the setup wizard.\n";
    }
    // the nightly rule update runs OPNsense's own command again (CalmWall's goes with the package)
    \OPNsense\CalmWall\Adapter\RuleUpdates::giveBack();
    // not a package file, so it is removed here; Suricata's config then stops naming it
    \OPNsense\CalmWall\Adapter\SuricataInclude::sync(false);
    foreach (Leave::stays(Leave::traps($s, $mdl->networksArray()), false, !empty($s['ids_enabled'])) as $line) {
        echo "CalmWall: $line\n";
    }
} catch (\Throwable $e) {
    // the removal goes on: nothing here may stop it
    echo "CalmWall: could not check what stays.\n";
}
