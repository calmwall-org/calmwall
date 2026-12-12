<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/** "Measured" only when OPNsense's gateway monitor really runs */
final class MonitorCheck
{
    /** seconds OPNsense gets to start the monitor after the apply */
    public const WAIT = 15;

    /** null when it runs, else why not; $found: there is an internet gateway */
    public static function problem(array $apply, bool $running, bool $found = true): ?string
    {
        if ($running) {
            return null;
        }
        if (!$found) {
            return Text::t('Not measured: OPNsense has no internet gateway for CalmWall to measure. Look at System › Gateways in OPNsense.');
        }
        if (isset($apply['rule_drift']['gw:monitor'])) {
            return Text::t('Not measured: gateway monitoring was changed in OPNsense, and CalmWall does not overwrite a change made there. Repair on the Health page turns it on again.');
        }
        return Text::t('Not measured: OPNsense did not start the gateway monitor within %d seconds. Look at System › Gateways in OPNsense, then try again.', self::WAIT);
    }
}
