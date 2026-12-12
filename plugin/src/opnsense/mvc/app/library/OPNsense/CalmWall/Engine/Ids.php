<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Threat protection with Suricata: a level is the rulesets OPNsense downloads itself plus one
 * "[CalmWall]" IDS policy that sets their action (drop or alert). Pure.
 */
final class Ids
{
    public const LEVELS = [1, 2, 3, 4, 5];
    /**
     * Cumulative. URLhaus/ThreatFox are left out: they need an Auth-Key; "dns" and "dos" are mostly
     * noise at home, so only level 5 has them, alert only.
     */
    private const ADDS = [
        1 => ['abuse.ch.feodotracker.rules', 'botcc.rules', 'botcc.portgrouped.rules', 'ciarmy.rules', 'compromised.rules',
            'drop.rules', 'dshield.rules', 'emerging-malware.rules', 'threatview_CS_c2.rules'],
        2 => ['emerging-exploit.rules', 'emerging-exploit_kit.rules', 'emerging-current_events.rules'],
        3 => ['emerging-phishing.rules', 'emerging-mobile_malware.rules', 'emerging-worm.rules',
            'emerging-coinminer.rules', 'emerging-attack_response.rules'],
        4 => ['emerging-web_client.rules', 'emerging-web_server.rules', 'emerging-web_specific_apps.rules',
            'emerging-p2p.rules', 'emerging-policy.rules', 'tor.rules', 'emerging-shellcode.rules', 'emerging-ja3.rules'],
        5 => ['emerging-activex.rules', 'emerging-adware_pup.rules', 'emerging-chat.rules', 'emerging-dns.rules',
            'emerging-dos.rules', 'emerging-dyn_dns.rules',
            'emerging-file_sharing.rules', 'emerging-ftp.rules', 'emerging-games.rules', 'emerging-icmp.rules',
            'emerging-imap.rules', 'emerging-inappropriate.rules', 'emerging-misc.rules', 'emerging-netbios.rules',
            'emerging-pop3.rules', 'emerging-remote_access.rules', 'emerging-rpc.rules', 'emerging-scada.rules',
            'emerging-smtp.rules', 'emerging-snmp.rules', 'emerging-sql.rules', 'emerging-ta_abused_services.rules',
            'emerging-telnet.rules', 'emerging-tftp.rules', 'emerging-user_agents.rules', 'emerging-voip.rules'],
    ];
    /** only alert, even with Block threats, from level 3 on */
    private const ALERT_FROM_3 = ['emerging-scan.rules'];
    /**
     * Suricata's resident MB per level, measured on a 4-core 4 GB VM in IPS mode (OPNsense 26.7.9);
     * most is Suricata itself (netmap buffers, worker threads). 0 = not measured.
     */
    public const MEASURED_MB = [1 => 841, 2 => 846, 3 => 1036, 4 => 1301, 5 => 1460];
    public const RECOMMENDED = 3;
    public const DESCR_BLOCK = '[CalmWall] threat protection';
    public const DESCR_ALERT = '[CalmWall] threat protection, alert only (scan, level 5)';
    /** home port + WAN */
    public const WHERE = ['home', 'wan'];

    /** rulesets of a level; $alertOnly: the ones that only alert (scan from level 3, level 5's extras) */
    public static function files(int $level, bool $alertOnly = false): array
    {
        if ($alertOnly) {
            return array_merge($level >= 3 ? self::ALERT_FROM_3 : [], $level >= 5 ? self::ADDS[5] : []);
        }
        $out = [];
        for ($l = 1; $l <= min(4, $level); $l++) {
            $out = array_merge($out, self::ADDS[$l]);
        }
        return $out;
    }

    public static function allFiles(int $level): array
    {
        $all = array_merge(self::files($level), self::files($level, true));
        sort($all);
        return $all;
    }

    public static function levelName(int $level): string
    {
        return match ($level) {
            1 => Text::t('Minimal'),
            2 => Text::t('Basic'),
            3 => Text::t('Balanced'),
            4 => Text::t('Strong'),
            5 => Text::t('Maximum'),
            default => Text::t('Off'),
        };
    }

    public static function levelLine(int $level): string
    {
        return match ($level) {
            1 => Text::t('Malware, botnets and known bad hosts. Almost no false alarms; for weak routers.'),
            2 => Text::t('Level 1, plus attacks on known weaknesses.'),
            3 => Text::t('Level 2, plus phishing and infected devices; scans only warn.'),
            4 => Text::t('Level 3, plus web attacks, file sharing and policy rules. Needs a strong router; some things may be blocked by mistake.'),
            5 => Text::t('Level 4, plus almost all other categories, which only warn. For experts.'),
            default => Text::t('Active Protection is off.'),
        };
    }

    /** the mode that really runs: Block falls back to Alert only after the watchdog stepped in */
    public static function effectiveMode(array $s): string
    {
        return ($s['ids_mode'] ?? 'block') === 'block' && empty($s['ids_fallback']) ? 'block' : 'alert';
    }

    /**
     * Whether a network's traffic goes through Active Protection needs both its parent port as an IDS
     * interface and a live watchdog state.
     * @param array $networks uuid => network (CalmWall model + state, vlan_uuid, interface)
     * @param array $facts Facts::collect() (interfaces, vlans, ids.general.interfaces)
     * @param string $state IdsStatus state
     * @return array [['uuid', 'name', 'tone' (green|blue|amber|grey), 'checked' (bool), 'line', 'short']]
     */
    public static function coverage(array $s, array $networks, array $facts, string $state): array
    {
        $inspected = array_filter(array_map('trim', explode(',', (string)($facts['ids']['general']['interfaces'] ?? ''))));
        $rows = [['uuid' => '', 'name' => 'LAN', 'port' => (string)($s['trunk_interface'] ?? 'lan')]];
        foreach ($networks as $uuid => $net) {
            if (($net['state'] ?? '') !== 'deleting') {
                $rows[] = ['uuid' => (string)$uuid, 'name' => (string)$net['name'], 'port' => Planner::idsPortOf($net, $facts)];
            }
        }
        $out = [];
        foreach ($rows as $r) {
            [$tone, $checked, $line] = match (true) {
                empty($s['ids_enabled']) => ['grey', false, Text::t('Not checked: Active Protection is off')],
                ($s['ids_where'] ?? 'home') === 'wan' => ['amber', false,
                    Text::t('Not checked: Active Protection checks only the internet connection ("Internet connection only")')],
                $r['port'] === null => ['amber', false, Text::t('Not checked yet: the network is not set up yet')],
                !in_array($r['port'], $inspected, true) => ['amber', false,
                    Text::t('Not checked: this network is on a port Active Protection does not check yet. Apply the changes to add it.')],
                $state === 'working' => ['green', true, !empty($s['ids_fallback']) ? Text::t('Checked (warnings only)') : Text::t('Checked')],
                $state === 'starting' => ['blue', false, Text::t('Checked once Active Protection has started')],
                $state === 'fallback' => ['amber', true, Text::t('Checked (warnings only)')],
                default => ['amber', false, Text::t('Not checked right now: Active Protection is not working')],
            };
            // the chip on the Overview table and the network page: words, no dashes
            $short = match (true) {
                $checked => $tone === 'green' && empty($s['ids_fallback']) ? Text::t('Active Protection ✓') : Text::t('Active Protection ✓ (warnings only)'),
                $tone === 'grey' => Text::t('Active Protection: off'),
                $tone === 'blue' => Text::t('Active Protection: starting'),
                $state === 'working' || $state === 'starting' || empty($s['ids_enabled']) => Text::t('Active Protection: not checked'),
                default => Text::t('Active Protection: not working'),
            };
            $out[] = ['uuid' => $r['uuid'], 'name' => $r['name'], 'tone' => $tone, 'checked' => $checked, 'line' => $line, 'short' => $short];
        }
        return $out;
    }

    /** "Level 3 · blocking threats · home networks" */
    public static function summary(array $s): string
    {
        if (empty($s['ids_enabled'])) {
            return !empty($s['ids_off_ack']) ? Text::t('Off by your choice') : Text::t('Active Protection is off');
        }
        $parts = [Text::t('Level %d (%s)', (int)$s['ids_level'], self::levelName((int)$s['ids_level']))];
        $parts[] = self::effectiveMode($s) === 'block'
            ? Text::t('blocks threats')
            : (!empty($s['ids_fallback']) ? Text::t('only warns (switched to keep your internet working)') : Text::t('only warns'));
        $parts[] = ($s['ids_where'] ?? 'home') === 'wan' ? Text::t('internet connection') : Text::t('home networks');
        return implode(' · ', $parts);
    }

    /**
     * What CalmWall wants in OPNsense's IDS settings.
     * @param array $s CalmWall settings (ids_*), $facts: 'trunk' (interface key), 'ports' (interface keys
     *        of the parent devices, Planner::idsFacts), 'subnets' (home networks), 'managed_any'
     * @return array key => ['kind', 'fields'] ; empty when protection was never turned on
     */
    public static function desired(array $s, array $facts): array
    {
        $on = !empty($s['ids_enabled']);
        if (!$on && empty($facts['managed_any'])) {
            return []; // never turned on: CalmWall does not touch the IDS settings
        }
        $level = max(1, min(5, (int)($s['ids_level'] ?? self::RECOMMENDED)));
        $block = self::effectiveMode($s) === 'block';
        $home = ($s['ids_where'] ?? 'home') !== 'wan';
        // only the home port: Suricata sees every VLAN on it; listing the VLANs too inspects each
        // packet twice and leaves Suricata polling a deleted network's device
        $ifaces = $home ? ($facts['ports'] ?? [(string)$facts['trunk']]) : ['wan'];
        // the private ranges, plus only home networks outside them: a new network does not restart Suricata
        $private = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];
        $homenet = $private;
        foreach ($facts['subnets'] ?? [] as $cidr) {
            $p = Ip4::parseCidr((string)$cidr);
            $inside = $p !== null && array_filter($private, function ($r) use ($p) {
                [$net, $bits] = Ip4::parseCidr($r);
                return $p[1] >= $bits && Ip4::contains($net, $bits, $p[0]);
            }) !== [];
            if (!$inside) {
                $homenet[] = (string)$cidr;
            }
        }
        $homenet = array_values(array_unique($homenet));
        sort($homenet);
        $out = [];
        $out['ids:general'] = ['kind' => 'general', 'fields' => [
            'enabled' => $on ? '1' : '0',
            'mode' => $block ? 'netmap' : 'pcap',
            'interfaces' => implode(',', $ifaces),
            'homenet' => implode(',', $homenet),
            'syslog_eve' => '1',
            'promisc' => '0',
        ]];
        foreach (self::allFiles($level) as $f) {
            $out["ids:file:$f"] = ['kind' => 'file', 'fields' => ['filename' => $f, 'enabled' => '1']];
        }
        $out['ids:policy'] = ['kind' => 'policy', 'fields' => [
            'enabled' => '1', 'prio' => '10', 'action' => 'alert,drop', 'rulesets' => implode(',', self::files($level)),
            'new_action' => $block ? 'drop' : 'alert', 'description' => self::DESCR_BLOCK,
        ]];
        if (self::files($level, true) !== []) {
            $out['ids:policy_alert'] = ['kind' => 'policy', 'fields' => [
                'enabled' => '1', 'prio' => '20', 'action' => 'alert,drop', 'rulesets' => implode(',', self::files($level, true)),
                'new_action' => 'alert', 'description' => self::DESCR_ALERT,
            ]];
        }
        // signatures: the noisy list (off) and "This blocked something I need" (alert only, router-wide)
        foreach (self::noisy() as $sid => $why) {
            $out["ids:rule:$sid"] = ['kind' => 'rule', 'fields' => ['sid' => (string)$sid, 'enabled' => '0', 'action' => 'alert']];
        }
        foreach (self::allowed($s) as $sid => $a) {
            $out["ids:rule:$sid"] = ['kind' => 'rule', 'fields' => ['sid' => (string)$sid, 'enabled' => '1', 'action' => 'alert']];
        }
        if ($on && $block) {
            // IPS needs VLAN hardware filtering off; checksum/TSO/LRO are off by default in OPNsense
            $out['ids:offload'] = ['kind' => 'offload', 'fields' => ['disablechecksumoffloading' => '1',
                'disablesegmentationoffloading' => '1', 'disablelargereceiveoffloading' => '1', 'disablevlanhwfilter' => '1']];
        }
        // the nightly rule update: CalmWall's job, unless the person runs their own
        if (!empty($facts['cron'])) {
            $out['ids:cron'] = ['kind' => 'cron', 'fields' => IdsRules::job($on, (int)$facts['cron']['seed'], (int)$facts['cron']['hour'],
                $facts['cron']['at'] ?? null), 'adopt' => (string)($facts['cron']['adopt'] ?? '')];
        }
        return $out;
    }

    /** one plain step per object (the page groups the rule sets into one line) */
    public static function step(string $key, array $w): string
    {
        $f = $w['fields'];
        return match ($w['kind']) {
            'general' => $f['enabled'] === '1'
                ? Text::t('Turn on Active Protection (%s, %s)', $f['mode'] === 'netmap' ? Text::t('blocks threats') : Text::t('only warns'),
                    str_contains($f['interfaces'], 'wan') ? Text::t('internet connection') : Text::t('home networks'))
                : Text::t('Turn off Active Protection (lists and settings are kept)'),
            'file' => Text::t('Use the rule set "%s"', preg_replace('/\.rules$/', '', $f['filename'])),
            'policy' => $f['new_action'] === 'drop' ? Text::t('Block threats that match these rules')
                : ($f['description'] === self::DESCR_ALERT ? Text::t('Only warn about scans and the other low-risk categories') : Text::t('Only warn about threats that match these rules')),
            'rule' => $f['enabled'] === '0' ? Text::t('Turn off signature %s (known false alarms)', $f['sid'])
                : Text::t('Signature %s: only warn, for the whole router (you allowed it)', $f['sid']),
            'offload' => Text::t('Turn off VLAN hardware filtering on the network ports (needed to block threats; the ports reset for a moment)'),
            'cron' => $f['enabled'] === '1' ? Text::t('Update the protection rules every night at %s', sprintf('%02d:%02d', $f['hours'], $f['minutes']))
                : Text::t('No nightly rule update while Active Protection is off'),
            default => $key,
        };
    }

    public static function delStep(string $key): string
    {
        return match (true) {
            str_starts_with($key, 'ids:file:') => Text::t('Stop using the rule set "%s"', preg_replace('/\.rules$/', '', substr($key, 9))),
            str_starts_with($key, 'ids:rule:') => Text::t('Signature %s: back to its normal action', substr($key, 9)),
            $key === 'ids:policy5', $key === 'ids:policy_alert' => Text::t('Remove the warn-only part'),
            $key === 'ids:cron' => Text::t('Remove the nightly rule update'),
            default => Text::t('Remove "%s"', $key),
        };
    }

    /** "This blocked something I need": stored "sid|device|time" lines -> sid => ['device', 'time'] */
    public static function allowed(array $s): array
    {
        $out = [];
        foreach (preg_split('/\n/', (string)($s['ids_allowed'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $line) {
            // sid|device|time|name; the threat's name base64url (the model mask)
            [$sid, $device, $time, $name] = array_pad(explode('|', trim($line)), 4, '');
            if (ctype_digit($sid)) {
                $out[(int)$sid] = ['device' => $device, 'time' => (int)$time, 'name' => self::nameFrom($name)];
            }
        }
        return $out;
    }

    /** Ids::allowed() back to its stored lines */
    public static function storeAllowed(array $allowed): string
    {
        $lines = [];
        foreach ($allowed as $sid => $a) {
            $lines[] = $sid . '|' . $a['device'] . '|' . (int)$a['time'] . (($a['name'] ?? '') !== '' ? '|' . self::nameStore($a['name']) : '');
        }
        return implode("\n", $lines);
    }

    /** the threat's name for the "Let through by you" list, stored base64url (no "|" or newlines) */
    public static function nameStore(string $name): string
    {
        $name = trim(preg_replace('/[\x00-\x1f]+/', ' ', $name));
        return $name === '' ? '' : rtrim(strtr(base64_encode(mb_strcut($name, 0, 160)), '+/', '-_'), '=');
    }

    private static function nameFrom(string $stored): string
    {
        $raw = $stored === '' ? '' : base64_decode(strtr($stored, '-_', '+/'), true);
        return is_string($raw) && mb_check_encoding($raw, 'UTF-8') ? $raw : '';
    }

    /** noisy signatures disabled at every level (plugin/src/.../noisy-signatures.json) */
    public static function noisy(?string $file = null): array
    {
        $file ??= __DIR__ . '/noisy-signatures.json';
        $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        $out = [];
        foreach (is_array($data['signatures'] ?? null) ? $data['signatures'] : [] as $row) {
            if (isset($row['sid']) && ctype_digit((string)$row['sid'])) {
                $out[(int)$row['sid']] = (string)($row['reason'] ?? '');
            }
        }
        return $out;
    }

    /** memory a level needs (measured; unknown levels use the next measured one up) */
    public static function memoryMb(int $level): int
    {
        // conservative: a level not measured yet counts like the next measured level above it
        for ($l = $level; $l <= 5; $l++) {
            if ((self::MEASURED_MB[$l] ?? 0) > 0) {
                return (int)self::MEASURED_MB[$l];
            }
        }
        $max = max(self::MEASURED_MB);
        return $max > 0 ? (int)round($max * 1.5) : 1500;
    }

    /** the shared guard: DNS filter + threat protection at most 60 % of RAM */
    public const RAM_SHARE = 0.6;

    public static function ramProblem(int $level, int $dnsMb, int $ramMb): ?string
    {
        $need = self::memoryMb($level) + $dnsMb;
        if ($ramMb <= 0 || $need <= self::RAM_SHARE * $ramMb) {
            return null;
        }
        return Text::t('Level %d needs about %s of memory together with the DNS filter (%s); this router has %s. Choose a lower level or a lighter DNS filter.',
            $level, Filters::size($need), Filters::size($dnsMb), Filters::size($ramMb));
    }

    /** the promises shown when turning protection on ("safety is visible"); each one is tested */
    public static function safetyLines(): array
    {
        return [
            Text::t('Checked before applying — a broken setting is never applied.'),
            Text::t('If it does not start, the previous settings come back by themselves.'),
            Text::t('If Active Protection stops, CalmWall restarts it. If it keeps stopping, it switches to warnings only so your internet keeps working, and tells you.'),
        ];
    }

    public static function offLine(): string
    {
        return Text::t('Your networks keep working. Lists and settings are kept, turn it back on any time.');
    }
}
