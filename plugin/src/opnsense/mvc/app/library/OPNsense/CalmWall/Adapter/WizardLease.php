<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Configd;
use OPNsense\CalmWall\Engine\WizardLease as Rules;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;
use OPNsense\Dnsmasq\Dnsmasq;

/**
 * The short DHCP lease while the setup wizard is open: the Dnsmasq range and the saved old lease
 * (`wizard_lease`) go in one config save.
 */
class WizardLease
{
    /** the wizard opened: 120 s on the LAN (fresh install only); true when something changed */
    public static function start(): bool
    {
        $mdl = new CalmWall();
        $s = $mdl->settingsArray();
        $ranges = Facts::collect()['dnsmasq']['ranges'] ?? [];
        $change = Rules::start($s['setup_state'] !== 'done', (string)$mdl->settings->wizard_lease, $ranges,
            (string)($s['trunk_interface'] ?: 'lan'), time());
        return $change !== null && self::write($change['set'], $change['saved']);
    }

    /** $force: setup confirmed, wizard left or boot; never while a confirm window is open */
    public static function settle(bool $force = false): bool
    {
        $mdl = new CalmWall();
        $saved = (string)$mdl->settings->wizard_lease;
        if (!Rules::due($saved, Window::load() !== null, time(), $force)) {
            return false;
        }
        return self::write(Rules::decode($saved)[1], '');
    }

    /** after a rollback: the restored config may still hold the short lease of the wizard */
    public static function afterRollback(): bool
    {
        $saved = (string)(new CalmWall())->settings->wizard_lease;
        return Rules::decode($saved)[1] !== [] && self::write(Rules::decode($saved)[1], '');
    }

    private static function write(array $leases, string $saved): bool
    {
        $config = Config::getInstance();
        $config->lock();
        try {
            $dnsmasq = new Dnsmasq();
            foreach ($leases as $uuid => $seconds) {
                $node = $dnsmasq->getNodeByReference('dhcp_ranges.' . $uuid);
                if ($node !== null) {
                    $node->lease_time = (string)$seconds;
                }
            }
            $dnsmasq->serializeToConfig(false, true);
            $mdl = new CalmWall();
            $mdl->settings->wizard_lease = $saved;
            $mdl->serializeToConfig(false, true);
            $config->save();
        } finally {
            $config->unlock();
        }
        if ((string)(new Dnsmasq())->enable === '1') {
            // never fails the wizard or a rollback: only the lease length waits for the next restart
            $problem = Configd::problem('dnsmasq restart', (string)(new Backend())->configdRun('dnsmasq restart', false, 120));
            if ($problem !== null) {
                syslog(LOG_WARNING, 'calmwall: ' . $problem);
            }
        }
        syslog(LOG_NOTICE, $saved !== '' ? sprintf('CalmWall: setup wizard open, LAN DHCP lease %d s', Rules::SECONDS)
            : 'CalmWall: LAN DHCP lease back to its value before the setup wizard');
        return true;
    }
}
