<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\DeviceName;

/** Device names by address for threats and events: reservation, else Dnsmasq host, else lease */
class DeviceNames
{
    /**
     * @param array|null $leases Dnsmasq lease records when the caller has them already
     * @return array ip => name
     */
    public static function byIp(?array $leases = null): array
    {
        // weakest first, so the names the admin gave win
        $names = [];
        if ($leases === null) {
            $out = (string)shell_exec('/usr/bin/timeout -f 10 /usr/local/sbin/configctl dnsmasq list leases 2>/dev/null');
            $leases = json_decode($out, true)['records'] ?? [];
        }
        foreach ($leases as $l) {
            $host = (string)($l['hostname'] ?? '');
            if ($host !== '' && $host !== '*' && (string)($l['address'] ?? '') !== '') {
                $names[(string)$l['address']] = $host;
            }
        }
        try {
            foreach ((new \OPNsense\Dnsmasq\Dnsmasq())->hosts->iterateItems() as $host) {
                $ip = (string)$host->ip;
                if ((string)$host->host !== '' && $ip !== '' && !str_contains($ip, ',')) {
                    $names[$ip] = (string)$host->host;
                }
            }
        } catch (\Throwable $e) {
            // no Dnsmasq model: leases and reservations only
        }
        foreach ((new CalmWall())->reservationsArray() as $r) {
            if ((string)($r['name'] ?? '') !== '') {
                $names[(string)$r['ip']] = (string)$r['name'];
            }
        }
        return array_filter(array_map([DeviceName::class, 'clean'], $names), fn($n) => $n !== '');
    }
}
