<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

/**
 * OPNsense plugin hooks of CalmWall.
 */

/** watch_check is the confirm window's backstop: it rolls back a change whose watcher is gone */
function calmwall_cron()
{
    $jobs = [];
    $jobs[]['autocron'] = ['/usr/local/sbin/configctl -d calmwall scanners watch', '*'];
    $jobs[]['autocron'] = ['/usr/local/sbin/configctl -d calmwall watch_check', '*'];
    // threat lists: an event when a device tried to reach a known threat address
    $jobs[]['autocron'] = ['/usr/local/sbin/configctl -d calmwall threats', '*'];
    // threat protection watchdog: restart a stopped or hung Suricata, Alert only after two failures
    $jobs[]['autocron'] = ['/usr/local/sbin/configctl -d calmwall ids_watch', '*'];
    // monitoring: the DNS questions of the day, also when Unbound restarted in between
    $jobs[]['autocron'] = ['/usr/local/sbin/configctl -d calmwall stats_tick', '*'];
    // updates: every minute it finishes an update that ended; once a day at
    // update_hour the check and the night install
    $jobs[]['autocron'] = ['/usr/local/sbin/configctl -d calmwall updates_cron', '*'];
    // OPNsense rebuilds the DNS filter lists only on an apply; a minute of this router's own, so
    // that routers do not all ask the list servers at once
    $file = '/conf/calmwall/lists-minute';
    if (!is_file($file)) {
        @mkdir(dirname($file), 0700, true);
        @file_put_contents($file, (string)random_int(0, 59));
    }
    $set = \OPNsense\Core\Config::getInstance()->object()->OPNsense->CalmWall->settings ?? null;
    $hour = ((isset($set->update_hour) ? (int)$set->update_hour : 3) + 2) % 24;
    $jobs[]['autocron'] = ['/usr/local/sbin/configctl -d calmwall lists_daily', (string)((int)@file_get_contents($file) % 60), (string)$hour];
    return $jobs;
}
