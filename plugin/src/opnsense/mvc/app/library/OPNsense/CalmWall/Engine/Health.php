<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * "Check everything": one list of checks, each ok / warn / fail / info with one plain line of what
 * to do; the Overview traffic light sums it up; pure: Adapter\HealthFacts collects the inputs
 */
final class Health
{
    /** "stuck" thresholds: an update check may hold its lock up to 15 min (its own timeout) */
    public const BACKGROUND_PROCESSES = 15;
    public const BACKGROUND_LOCK_SECONDS = 20 * 60;

    public const OK = 'ok';
    public const WARN = 'warn';
    public const FAIL = 'fail';
    public const INFO = 'info';
    /** in a check's 'networks': the line is about every network */
    private const ALL = '*';
    /** bytes each way in WAN_WINDOW that count as traffic through the internet connection */
    public const WAN_FLOOR = 16384;
    public const WAN_WINDOW = 180;

    public static function checks(array $in): array
    {
        $c = [];
        $root = $in['root'] ?? [];
        $networks = $in['networks'] ?? [];

        // downgrade guard: settings newer than this CalmWall -> read-only
        if (!empty($in['newer_settings'])) {
            [$stored, $code] = $in['newer_settings'];
            $c[] = self::check('calmwall:version', self::FAIL,
                Text::t('This CalmWall is older than its settings (%s > %s). Update CalmWall or restore a backup.', $stored, $code),
                Text::t('Until then CalmWall changes nothing: your networks keep working as they are, but no setting can be changed.'),
                ['kind' => 'link', 'label' => Text::t('Open Updates'), 'url' => '#/updates']);
        }

        if (($in['interface_api'] ?? true) === false) {
            $c[] = self::check('opnsense:too_old', self::FAIL, Text::t('OPNsense needs an update before CalmWall can set up networks'),
                Text::t('This OPNsense cannot set the address of a network yet, so CalmWall changes no networks. Update OPNsense to the latest version (Updates in CalmWall, System › Firmware › Updates, or option 12 on the console).'),
                ['kind' => 'link', 'label' => Text::t('Open Updates'), 'url' => '#/updates']);
        }

        // emergency stop and paused networks: on purpose, but nobody should forget it
        $settings = $in['settings'] ?? [];
        if (!empty($settings['emergency_stop'])) {
            $c[] = self::check('stop', self::FAIL, Text::t('The internet is blocked for all networks (emergency stop)'),
                Text::t('The router and your networks still work. Restore when you are ready.'),
                ['kind' => 'restore', 'label' => Text::t('Restore internet')]) + ['networks' => [self::ALL]];
        }
        if (!empty($in['protection_gaps'])) {
            $c[] = self::check('stop:gaps', self::FAIL,
                Text::t('The internet is not blocked in: %s', implode(', ', $in['protection_gaps'])),
                Text::t('Emergency stop or Pause is on, but its rule is missing there. Repair puts it back; you see what changes first. If it is still missing after that, restore the internet and stop again.'),
                ['kind' => 'repair', 'label' => Text::t('Repair')]);
        }
        foreach ($networks as $uuid => $net) {
            if (!empty($net['paused'])) {
                $c[] = self::check("paused:$uuid", self::WARN, Text::t('Internet is paused for "%s"', $net['name']),
                    Text::t('Devices there still reach the router and the networks they may reach.'),
                    ['kind' => 'resume', 'label' => Text::t('Resume'), 'network' => $uuid, 'name' => (string)$net['name']]);
            }
        }

        if (empty($root)) {
            $c[] = self::check('dns', self::WARN, Text::t('DNS could not be checked'),
                Text::t('The router did not answer the check. Try again in a minute.'));
        } elseif (!empty($root['unbound_running']) && !empty($root['dns_answers'])) {
            $c[] = self::check('dns', self::OK, Text::t('DNS answers'), Text::t('Unbound DNS on this router is running.'));
        } else {
            $c[] = self::check('dns', self::FAIL, Text::t('DNS does not answer'),
                Text::t('Devices cannot look up names. Restart Unbound DNS in OPNsense: Services, Unbound DNS.'));
        }

        // the way out: names from the internet, through the chosen upstream; DNSSEC validates
        if (!empty($root['dns_answers']) && array_key_exists('public_dns', $root)) {
            $settings = $in['settings'] ?? [];
            $upstream = Dns::upstreamText($settings);
            $find = ['kind' => 'dns_find', 'label' => Text::t('Find a DNS that works')];
            if (empty($root['public_dns'])) {
                $own = ($settings['dns_choice'] ?? 'auto') === 'person';
                $c[] = self::check('dns:upstream', self::FAIL, Text::t('Website names do not work (%s)', $upstream),
                    Dns::mode($settings) === 'recursive'
                        ? ($own ? Text::t('Unbound DNS cannot ask the root servers. Some networks block or change DNS; CalmWall can test the other choices and tell you which one works. Your own choice stays until you change it.')
                            : Text::t('Unbound DNS cannot ask the root servers. Some networks block or change DNS; CalmWall can test the other choices and use one that works.'))
                        : ($own ? Text::t('The DNS servers do not answer. CalmWall can test the other choices and tell you which one works. Your own choice stays until you change it.')
                            : Text::t('The DNS servers do not answer. CalmWall can test the other choices and use one that works.')),
                    $find);
            } elseif (($root['lan_dns'] ?? null) === false) {
                $c[] = self::check('dns:lan', self::FAIL, Text::t('Devices cannot look up website names (the router itself can)'),
                    Text::t('Unbound DNS does not answer on the home network\'s address. Restart Unbound DNS in OPNsense: Services, Unbound DNS.'));
            } elseif (!empty($settings['dnssec']) && empty($root['dnssec_ok'])) {
                $c[] = self::check('dns:dnssec', self::WARN, Text::t('DNSSEC does not check the answers'),
                    Text::t('DNSSEC is on, but the answers are not marked as checked. Wait a few minutes after a restart (the clock must be right), then check again.'));
            } else {
                $c[] = self::check('dns:upstream', self::OK, Text::t('DNS reaches the internet (%s)', $upstream),
                    !empty($settings['dnssec']) ? Text::t('DNSSEC checks the answers.') : Text::t('DNSSEC is off.'));
            }
            if (!empty($root['public_dns']) && Dns::mode($settings) === 'plain' && ($settings['dns_choice'] ?? 'auto') === 'person') {
                $c[] = self::check('dns:encrypted', self::INFO, Text::t('DNS without encryption (your choice)'),
                    Text::t('Your internet provider can see which names your devices look up.'),
                    ['kind' => 'dns_encrypt', 'label' => Text::t('Use encrypted DNS')]);
            } elseif (!empty($root['public_dns']) && Dns::mode($settings) === 'plain') {
                $c[] = self::check('dns:encrypted', self::WARN, Text::t('Your network blocks encrypted DNS'),
                    Text::t('CalmWall uses Cloudflare and Quad9 without encryption, so your internet provider can see which names your devices look up.'),
                    ['kind' => 'dns_encrypt', 'label' => Text::t('Try encrypted again')]);
            }
        }

        // DHCP: the LAN first, in the same order as the other screens; its
        // Dnsmasq IPv4 range when it has one; no line when the LAN gets its addresses some other way
        $lanRange = null;
        foreach ($in['ranges'] ?? [] as $r) {
            if (($r['interface'] ?? '') === 'lan' && strpos((string)($r['start'] ?? ''), '.') !== false) {
                $lanRange = $r;
                break;
            }
        }
        if ($lanRange === null) {
            $c[] = self::check('dhcp:lan', self::INFO, Text::t('CalmWall does not manage DHCP in "%s"', Text::t('LAN')),
                Text::t('The devices there get their addresses some other way, which CalmWall does not check. So "%s" is not counted among the networks that are as intended.', Text::t('LAN')));
        } else {
            $c[] = empty($root) ? self::dhcpUnknown('dhcp:lan', Text::t('LAN'), $lanRange)
                : (empty($root['dnsmasq_running'])
                ? self::check('dhcp:lan', self::FAIL, Text::t('DHCP is not running for "%s"', Text::t('LAN')),
                    Text::t('New devices get no address. Start Dnsmasq in OPNsense: Services, Dnsmasq DNS & DHCP.'))
                : self::check('dhcp:lan', self::OK, Text::t('DHCP gives out addresses in "%s"', Text::t('LAN')),
                    Text::t('%s to %s', $lanRange['start'], $lanRange['end'])));
        }

        foreach ($networks as $uuid => $net) {
            if (empty($net['dhcp_enabled']) || ($net['state'] ?? '') === 'deleting' || ($net['interface'] ?? '') === '') {
                continue;
            }
            $range = $in['ranges'][$net['dhcp_range_uuid'] ?? ''] ?? null;
            if (!empty($root) && empty($root['dnsmasq_running'])) {
                $c[] = self::check("dhcp:$uuid", self::FAIL, Text::t('DHCP is not running for "%s"', $net['name']),
                    Text::t('New devices get no address. Start Dnsmasq in OPNsense: Services, Dnsmasq DNS & DHCP.'));
            } elseif ($range === null) {
                $c[] = self::check("dhcp:$uuid", self::FAIL, Text::t('DHCP range of "%s" is missing', $net['name']),
                    Text::t('Repair creates it again; you see what changes first.'), ['kind' => 'repair', 'label' => Text::t('Repair')]);
            } elseif (empty($root)) {
                $c[] = self::dhcpUnknown("dhcp:$uuid", (string)$net['name'], $range);
            } else {
                $c[] = self::check("dhcp:$uuid", self::OK, Text::t('DHCP gives out addresses in "%s"', $net['name']),
                    Text::t('%s to %s', $range['start'], $range['end']));
            }
        }

        $pending = array_filter($networks, fn($n) => in_array($n['state'] ?? '', ['pending', 'deleting'], true));
        $upgrade = array_filter($pending, fn($n) => ($n['state_message'] ?? '') === Rules::UPGRADE_NOTE);
        $errors = array_filter($networks, fn($n) => ($n['state'] ?? '') === 'error');
        foreach ($errors as $uuid => $net) {
            $c[] = self::check("network:$uuid", self::FAIL, Text::t('Network "%s" needs attention', $net['name']),
                (string)($net['state_message'] ?? ''), self::open($uuid));
        }
        foreach ($in['network_drift'] ?? [] as $uuid => $what) {
            if (isset($networks[$uuid])) {
                $c[] = self::check("changed:$uuid", self::WARN, Text::t('Network "%s" was changed in OPNsense', $networks[$uuid]['name']),
                    in_array($uuid, $in['network_lost'] ?? [], true)
                        ? Text::t('Its interface was replaced in OPNsense, and its firewall rules now apply to the interface that took its place. Repair gives the network an interface of its own and moves its rules there; you see what changes first.')
                        : (!empty($what['complete'])
                            ? Text::t('Repair sets back: %s. Anything that is not CalmWall\'s own stays; you see what changes first.', implode('; ', $what['parts']))
                            : Text::t('Its VLAN, interface or DHCP is not what CalmWall set. Repair sets CalmWall\'s own parts again and leaves anything that is not its own alone.')),
                    ['kind' => 'repair', 'label' => Text::t('Repair')]);
            }
        }
        if (!empty($upgrade)) {
            $c[] = self::check('rules:upgrade', self::WARN,
                Text::n('Firewall rules are ready for %d network', 'Firewall rules are ready for %d networks', count($upgrade)),
                Text::t('Until you apply them, these networks keep the rules they had before the update. Apply them on the Firewall page.'),
                self::firewallLink());
        }
        if (empty($pending) && ($in['fw_changes'] ?? 0) > 0 && ($in['settings']['setup_state'] ?? 'done') === 'done') {
            // e.g. after a CalmWall update that changes the rules: never applied by the install itself;
            // Before the first setup there is nothing to update: the setup's apply builds everything
            $own = $in['own_dns_left'] ?? [];
            $c[] = self::check('rules:update', self::WARN, match (count($own)) {
                0 => Text::t('CalmWall firewall rules need an update'),
                1 => Text::t('CalmWall firewall rules need an update, and %s will use the router\'s DNS', $own[0]),
                default => Text::t('CalmWall firewall rules need an update, and %d networks will use the router\'s DNS', count($own)),
            },
                Text::t('A newer CalmWall changed how the rules are built. Apply them on the Firewall page to bring them up to date.'),
                self::firewallLink());
        }
        $allDrift = $in['rule_drift'] ?? [];
        // address reservations of exception devices: same Repair, own words
        $hostDrift = array_filter($allDrift, fn($d) => ($d['kind'] ?? '') === 'host');
        $drift = array_diff_key($allDrift, $hostDrift);
        if (!empty($drift)) {
            // name the rule and what changed, never only "Affected: CalmWall"
            $kinds = array_values(array_unique(array_map(fn($d) => in_array($d['kind'] ?? 'rule', ['rule', 'alias', 'nat', 'group'], true) ? 'rule' : 'setting', $drift)));
            $n = count($drift);
            $title = $kinds === ['rule']
                ? Text::n('%d CalmWall firewall rule was changed outside CalmWall', '%d CalmWall firewall rules were changed outside CalmWall', $n)
                : ($kinds === ['setting']
                    ? Text::n('%d CalmWall setting was changed outside CalmWall', '%d CalmWall settings were changed outside CalmWall', $n)
                    : Text::t('%d CalmWall rules and settings were changed outside CalmWall', $n));
            $lines = array_map(fn($d) => self::driftLine($d, $networks), array_slice(array_values($drift), 0, 3));
            if ($n > 3) {
                $lines[] = Text::t('And %d more.', $n - 3);
            }
            $lines[] = Text::t('Repair puts back what CalmWall set; you see what changes first.');
            // the networks of the changed rules: the LAN's by their key; a router-wide one touches every network
            $where = array_map(fn($k, $d) => (string)($d['network'] ?? '') ?: (str_starts_with((string)$k, 'lan:') ? 'lan' : self::ALL),
                array_keys($drift), array_values($drift));
            $c[] = self::check('rules:drift', self::WARN, $title, implode(' ', $lines), ['kind' => 'repair', 'label' => Text::t('Repair')])
                + ['networks' => array_values(array_unique($where))];
        }
        if (!empty($hostDrift)) {
            $c[] = self::check('reservations:drift', self::WARN,
                Text::n('%d device address reservation was changed outside CalmWall', '%d device address reservations were changed outside CalmWall', count($hostDrift)),
                Text::t('A device in an exception may get another address, and the exception then misses it. Repair puts the reservation back; you see what changes first.'),
                ['kind' => 'repair', 'label' => Text::t('Repair')]);
        }
        // a rule made by hand on an inside interface (or floating) may pass what CalmWall blocks
        $byHand = $in['inside_by_hand'] ?? [];
        if ($byHand !== []) {
            $check = self::check('rules:by_hand', self::WARN,
                Text::n('%d rule added by hand lets traffic through inside your networks', '%d rules added by hand let traffic through inside your networks', count($byHand)),
                Text::t('Where it applies, CalmWall\'s blocks and the access map may not hold. Check it in full OPNsense, Firewall › Rules.'));
            $check['items'] = $byHand;
            $check['networks'] = [self::ALL];
            $c[] = $check;
        }
        if (empty($allDrift) && !empty($networks) && empty($errors) && $byHand === []) {
            $c[] = self::check('rules', self::OK, Text::t('CalmWall firewall rules are in place'),
                Text::t('Nothing was changed outside CalmWall.'));
        }

        // DNS filter: "Off" is a choice, shown with a warning
        // a network on the router-wide settings: one line for the router-wide "Off"
        $settings = $in['settings'] ?? [];
        $wideOff = [];
        foreach ($networks as $uuid => $net) {
            if (($net['state'] ?? '') === 'deleting' || (Filters::effective($net, $settings)['dns_filter'] ?? '') !== 'off') {
                continue;
            }
            if (empty($net['dns_own']) && Filters::hasRouterWide($settings)) {
                $wideOff[] = (string)$net['name'];
                continue;
            }
            $c[] = self::check("filter:$uuid", self::WARN, Text::t('"%s": the DNS filter is off', $net['name']),
                Text::t('Malware and phishing sites are not blocked in this network. Turn the filter on again on the network page if you did not mean this.'),
                self::open($uuid));
        }
        if (Filters::hasRouterWide($settings) && empty($settings['lan_dns_own']) && ($settings['dns_filter'] ?? '') === 'off') {
            array_unshift($wideOff, 'LAN');
        }
        if ($wideOff !== []) {
            $c[] = self::check('filter:router', self::WARN, Text::t('The router-wide DNS filter is off'),
                Text::t('Malware and phishing sites are not blocked in %s. Turn the filter on again on the DNS page if you did not mean this.',
                    implode(', ', $wideOff)),
                ['kind' => 'link', 'label' => Text::t('Open DNS'), 'url' => '#/dns-settings']);
        }
        if ((!Filters::hasRouterWide($settings) || !empty($settings['lan_dns_own'])) && ($settings['lan_dns_filter'] ?? '') === 'off') {
            $c[] = self::check('filter:lan', self::WARN, Text::t('LAN: the DNS filter is off'),
                Text::t('Malware and phishing sites are not blocked in the LAN.'),
                ['kind' => 'link', 'label' => Text::t('Open DNS'), 'url' => '#/dns-settings']);
        }
        // the blocklists: built, and not too old (OPNsense reloads them after cache_ttl, 20 h)
        if (isset($root['dnsbl_built']) && !empty($in['filters_used'])) {
            $age = time() - (int)$root['dnsbl_built'];
            $state = Filters::listsState((int)$root['dnsbl_built'], (int)($root['dnsbl_loaded'] ?? 0), !empty($root['dnsbl_broken']), time());
            if ($state === 'loading' || $state === 'first') {
                $c[] = self::check('filter:lists', self::INFO, Text::t('The DNS filter is loading (up to a minute)'), $state === 'first'
                    ? Text::t('These are the router\'s first filter lists: until they are in use, nothing is filtered yet.')
                    : Text::t('The router has new filter lists; until they are in use, the lists before them answer.'));
            } elseif ($state === 'missing') {
                $c[] = self::check('filter:lists', self::FAIL, Text::t('The DNS filter lists were not downloaded'),
                    Text::t('The filter is set, but the lists are missing. Check that the router reaches the internet, then apply again.'));
            } elseif ($state === 'broken') {
                $c[] = self::check('filter:lists', self::FAIL, Text::t('Unbound DNS could not read the DNS filter lists'),
                    Text::t('The filter is set, but Unbound DNS cannot use the list file. Apply again; if it stays, open OPNsense: Services, Unbound DNS, Blocklists, and apply there.'));
            } elseif ($state === 'stuck') {
                $c[] = self::check('filter:lists', self::WARN, Text::t('The new DNS filter lists are not in use'),
                    Text::t('Unbound DNS has not loaded them in 10 minutes, so the lists before them still answer. Restart Unbound DNS in OPNsense: Services, Unbound DNS.'));
            } elseif ((int)($root['dnsbl_entries'] ?? 0) < Filters::MIN_NAMES) {
                // a build whose downloads failed holds only the filter's own few names
                $built = (int)$root['dnsbl_built'];
                $c[] = $built <= time() && time() - $built < Filters::LOADING_SECONDS
                    ? self::check('filter:lists', self::INFO, Text::t('The DNS filter lists are loading'),
                        Text::t('The router is downloading them; until then few sites are filtered.'))
                    : self::check('filter:lists', self::WARN, Text::t('The DNS filter lists are not up to date'),
                        Text::t('Only %d names are in the filter: the lists could not be downloaded. The router tries again by itself; check the internet connection.',
                            (int)($root['dnsbl_entries'] ?? 0)));
            } elseif ($age > 2 * 86400) {
                $c[] = self::check('filter:lists', self::WARN, Text::t('The DNS filter lists are %d days old', intdiv($age, 86400)),
                    Text::t('The router could not update them. It tries again by itself; check the internet connection.'));
            } else {
                $c[] = self::check('filter:lists', self::OK, Text::t('The DNS filter lists are up to date'),
                    Text::n('%2$s blocked name in the lists', '%2$s blocked names in the lists', (int)($root['dnsbl_entries'] ?? 0),
                        number_format((int)($root['dnsbl_entries'] ?? 0))));
            }
        }

        // threat lists: fresh, or why not; "off" is a choice (info)
        if (isset($root['threat_tables']) && array_key_exists('threat_lists_off', $in['settings'] ?? [])) {
            $lists = Threats::status($in['settings'], $root['threat_tables'], time(), !empty($in['force_dns_any']),
                Threats::refreshing($root['threat_refresh'] ?? null, $root['threat_tables'], time(), $in['settings']));
            $used = array_values(array_filter($lists, fn($l) => !in_array($l['state'], ['off', 'unused'], true)));
            $link = ['kind' => 'link', 'label' => Text::t('Open Protection'), 'url' => '#/protection'];
            if ($used === []) {
                $c[] = self::check('threats', self::INFO, Text::t('Threat lists are off'),
                    Text::t('Known threat addresses are not blocked. You can turn the lists on again on the Protection page.'), $link);
            } elseif (!empty($in['threats_applied'])) {
                $bad = array_values(array_filter($used, fn($l) => !in_array($l['state'], ['ok', 'source_empty'], true)));
                foreach ($bad as $l) {
                    $c[] = match ($l['state']) {
                        'loading' => self::check('threats:' . $l['id'], self::INFO, Text::t('Threat list "%s" is loading', $l['name']), $l['line'], $link),
                        'updating' => self::check('threats:' . $l['id'], self::INFO, Text::t('Threat list "%s" is updating', $l['name']), $l['line'], $link),
                        'empty' => self::check('threats:' . $l['id'], self::WARN, Text::t('Threat list "%s" is not up to date', $l['name']), $l['line'], $link),
                        default => self::check('threats:' . $l['id'], self::WARN, Text::t('Threat list "%s" is not up to date', $l['name']),
                            $l['line'] . ' ' . Text::t('Check that the router reaches the internet.'), $link),
                    };
                }
                if ($bad === []) {
                    $total = array_sum(array_column($used, 'entries'));
                    $c[] = self::check('threats', self::OK, Text::t('Threat lists are up to date'),
                        Text::t('In use: %s (%s).', implode(', ', array_column($used, 'name')),
                            Text::n('%2$s address', '%2$s addresses', $total, number_format($total))));
                }
            }
        }

        // Active Protection: the watchdog's last result; off = amber unless "keep it off"
        if (array_key_exists('ids_enabled', $in['settings'] ?? [])) {
            $s = $in['settings'];
            $page = ['kind' => 'link', 'label' => Text::t('Open Protection'), 'url' => '#/protection'];
            $v = IdsStatus::view($s, $root['ids_watch'] ?? [], time());
            $c[] = match (true) {
                $v['state'] === 'off' && $v['tone'] === 'grey' => self::check('ids', self::INFO, Text::t('Active Protection: off by your choice'),
                    Text::t('Turn it on any time on the Protection page.'), $page),
                $v['state'] === 'off' => self::check('ids', self::WARN, Text::t('Active Protection is off'),
                    Text::t('Attacks and infected devices are not noticed. Turn it on, or say that you want to keep it off.'),
                    ['kind' => 'ids_off', 'label' => Text::t('Turn on'), 'url' => '#/protection',
                        'second' => ['kind' => 'post', 'label' => Text::t('I understand, keep it off'), 'path' => 'ids/ack_off', 'body' => ['ack' => '1']]]),
                $v['state'] === 'fallback' => self::check('ids', self::FAIL, Text::t('Active Protection stopped and was switched to warnings only to keep your internet working'),
                    Text::t('It kept stopping (twice in 10 minutes, or three times in an hour). Threats are still noticed but not blocked.'),
                    ['kind' => 'link', 'label' => Text::t('Try blocking again'), 'url' => '#/protection']),
                $v['state'] === 'unknown' => self::check('ids', self::WARN, $v['line'],
                    Text::t('The CalmWall check that runs every minute has not run for a while. If this stays, restart the router.'), $page),
                in_array($v['state'], ['restarting', 'given_up'], true) => self::check('ids', self::FAIL, $v['line'],
                    Text::t('CalmWall restarts it by itself. If this stays, open the Protection page.'), $page),
                $v['state'] === 'starting' => self::check('ids', self::INFO, $v['line'], Ids::summary($s)),
                default => self::check('ids', self::OK, $v['line'], Ids::summary($s)),
            };
        }

        // the nightly rule update: when it last worked, no button
        $rules = IdsRules::health(!empty($in['settings']['ids_enabled']), !empty($in['rules_ours']), $root['ids_rules']['last'] ?? [],
            (int)($root['ids_rules']['files'] ?? 0), time(), (string)($in['rules_at'] ?? ''));
        if ($rules !== null) {
            $c[] = self::check('ids:rules', $rules['status'], $rules['title'], $rules['detail']);
        }

        // the user's own Monit restarts Suricata: CalmWall's Off would not hold
        if (!empty($in['monit_suricata'])) {
            $c[] = self::check('ids:monit', self::WARN, Text::t('Your own Monit check restarts Suricata'),
                Text::t('Monit service "%s" starts Suricata again when it stops, also after you turn Active Protection off in CalmWall. Turn that check off in OPNsense (Services: Monit) and let CalmWall watch Active Protection.',
                    implode('", "', $in['monit_suricata'])),
                ['kind' => 'link', 'label' => Text::t('Open Monit in OPNsense'), 'url' => '/ui/monit']);
        }

        // security toggles on the less safe side (one per network and toggle)
        $unsafe = 0;
        foreach ($networks as $uuid => $net) {
            $typed = Templates::exists((string)($net['template'] ?? '')) && $net['template'] !== 'custom';
            $than = $typed ? Text::t('Less safe than the %s type.', Templates::name((string)$net['template']))
                : Text::t('Less safe than %s networks usually are.', Templates::levelName((string)($net['access_level'] ?? '')));
            foreach (Templates::lessSafe($net) as $toggle) {
                $unsafe++;
                $c[] = $toggle === 'access_level'
                    ? self::check("toggle:$uuid:access_level", self::WARN,
                        Text::t('"%s" is %s; its type is %s', $net['name'], Templates::levelName((string)$net['access_level']),
                            Templates::levelName(Templates::reference($net)['access_level'])),
                        $than . ' ' . Text::t('Change it back on the network page if you did not mean this.'), self::open($uuid))
                    : self::check("toggle:$uuid:$toggle", self::WARN,
                        Text::t('"%s": %s is off', $net['name'], self::toggleLabel($toggle)),
                        $than . ' ' . Text::t('Turn it on again on the network page if you did not mean this.'), self::open($uuid));
            }
        }
        if ($unsafe === 0 && !empty($networks)) {
            $c[] = self::check('toggles', self::OK, Text::t('All networks use the safe settings of their type'), '');
        }

        // scan protection: blocked devices, with Unblock
        foreach ($root['scanners'] ?? [] as $s) {
            $c[] = self::check('scanner:' . $s['ip'], self::WARN,
                Text::t('Device %s is blocked (scan protection)', $s['ip']),
                Text::t('It opened too many connections in "%s". The block ends after 15 minutes.', $s['network'] ?: '?'),
                ['kind' => 'unblock', 'label' => Text::t('Unblock'), 'ip' => $s['ip']]);
        }

        // room for backups: below 20 MB warn, below 5 MB no backup and no change is possible
        if (isset($root['conf_free'])) {
            $mb = (int)floor($root['conf_free'] / 1048576);
            if ($root['conf_free'] < 5 * 1048576) {
                $c[] = self::check('disk', self::FAIL, Text::t('The router has no room for backups (%d MB free)', $mb),
                    Text::t('CalmWall makes no changes without a backup. Delete manual backups or free space on the router.'),
                    ['kind' => 'link', 'label' => Text::t('Open Backups'), 'url' => '#/backups']);
            } elseif ($root['conf_free'] < 20 * 1048576) {
                $c[] = self::check('disk', self::WARN, Text::t('Little room left for backups (%d MB free)', $mb),
                    Text::t('Delete manual backups you no longer need.'),
                    ['kind' => 'link', 'label' => Text::t('Open Backups'), 'url' => '#/backups']);
            }
        }

        // a log that fills the disk: Suricata's log growing fast, a disk almost full
        if (isset($root['log_guard'])) {
            $g = $root['log_guard'];
            if (($g['hour_growth'] ?? null) !== null && $g['hour_growth'] > LogRules::HOUR_WARN) {
                $c[] = self::check('log:suricata', self::WARN,
                    Text::t('Active Protection writes a lot to its log (%d MB in the last hour)', (int)round($g['hour_growth'] / 1048576)),
                    Text::t('Usually Suricata is having trouble with a network port. CalmWall shortens the log at %d MB so the disk does not fill up. Turning Active Protection off and on again often helps.',
                        (int)(LogRules::MAX_BYTES / 1048576)),
                    ['kind' => 'link', 'label' => Text::t('Open Protection'), 'url' => '#/protection']);
            } elseif (!empty($g['trimmed_at']) && time() - (int)$g['trimmed_at'] < 86400) {
                $c[] = self::check('log:suricata', self::WARN,
                    Text::t('The Active Protection log was shortened today (it had %d MB)', (int)$g['trimmed_mb']),
                    Text::t('CalmWall keeps the disk from filling up. If this happens every day, turn Active Protection off and on again.'),
                    ['kind' => 'link', 'label' => Text::t('Open Protection'), 'url' => '#/protection']);
            }
            foreach ($g['disks'] ?? [] as $path => $d) {
                if (($d['total'] ?? 0) > 0 && $d['free'] / $d['total'] < LogRules::DISK_WARN) {
                    $c[] = self::check('disk:' . $path, self::WARN,
                        Text::t('The router\'s disk is almost full (%d %% free)', (int)floor(100 * $d['free'] / $d['total'])),
                        Text::t('Old logs and backups take the space. Delete manual backups you no longer need, or shorten how long OPNsense keeps logs (System, Settings, Logging).'),
                        ['kind' => 'link', 'label' => Text::t('Open Backups'), 'url' => '#/backups']);
                    break;
                }
            }
        }

        // a release package ignores the test files; one that is there anyway is worth a look
        $ignored = array_keys(array_filter(['/conf/calmwall/test-allow-lockout' => !empty($root['test_allow_lockout']),
            '/conf/calmwall/test-firmware.json' => !empty($root['test_firmware'])]));
        if (empty($root['test_build']) && $ignored !== []) {
            $c[] = self::check('test_switch:ignored', self::WARN, Text::t('A CalmWall test file is on the router'),
                Text::t('CalmWall ignores it, but nobody should have put it there. Remove %s on the router.', implode(', ', $ignored)));
            $root['test_allow_lockout'] = $root['test_firmware'] = false;
        }

        // a test switch must never stay on
        if (!empty($root['test_allow_lockout'])) {
            $c[] = self::check('test_switch', self::FAIL, Text::t('A CalmWall test switch is on'),
                Text::t('The lockout check is off. Remove /conf/calmwall/test-allow-lockout on the router.'));
        }

        if (!empty($root['test_firmware'])) {
            $c[] = self::check('test_switch:updates', self::FAIL, Text::t('A CalmWall test switch is on'),
                Text::t('The update check shows test data. Remove /conf/calmwall/test-firmware.json on the router.'));
        }

        // CalmWall background work that hangs: too many CalmWall
        // scripts at once, or a CalmWall lock held for a long time
        if (isset($root['background'])) {
            $bg = $root['background'];
            $held = max(array_merge([0], array_values((array)($bg['locks'] ?? []))));
            if ((int)($bg['processes'] ?? 0) > self::BACKGROUND_PROCESSES || $held > self::BACKGROUND_LOCK_SECONDS) {
                $c[] = self::check('background', self::FAIL, Text::t('CalmWall background tasks are stuck'),
                    $held > self::BACKGROUND_LOCK_SECONDS
                        ? Text::t('Some CalmWall work has been waiting for %d minutes. Your networks keep working. Restarting the router clears it; if it comes back, please report it.', intdiv($held, 60))
                        : Text::t('%d CalmWall tasks are running at the same time. Your networks keep working. Restarting the router clears it; if it comes back, please report it.', (int)$bg['processes']));
            }
        }

        // an update check that failed never reads as "up to date"
        if (($root['updates']['problem'] ?? '') !== '') {
            $last = (int)($root['updates']['last_ok'] ?? 0);
            $c[] = self::check('updates:check', self::WARN, Text::t('Could not check for updates'),
                $root['updates']['problem'] . ' ' . Text::t('Check that the router\'s internet connection and website names work, then press Check now on the Updates page.')
                . ' ' . ($last > 0 ? Text::t('Last successful check: %s.', Text::time($last)) : Text::t('No check has worked yet.')),
                ['kind' => 'link', 'label' => Text::t('Open Updates'), 'url' => '#/updates']);
        }

        // CalmWall's own updates: settings changed or a catalogue not signed with the CalmWall key
        if (($line = Repository::health((string)($root['updates']['repository'] ?? 'none'))) !== null) {
            $c[] = self::check('updates:verified', self::FAIL, $line[0], $line[1],
                ['kind' => 'link', 'label' => Text::t('Open Updates'), 'url' => '#/updates']);
        }

        // CalmWall's own server: a router kept from its updates is said, not read as "up to date"
        $u = $root['updates'] ?? [];
        if (($u['repository'] ?? 'none') === 'ok' && ($line = Repository::unreached((int)($u['repo_ok_at'] ?? 0), (int)($u['repo_first_at'] ?? 0),
            (int)($u['last_check'] ?? 0), (string)($u['repo_verify'] ?? ''), (int)($in['now'] ?? time()))) !== null) {
            $c[] = self::check('updates:calmwall_server', self::WARN, $line[0], $line[1],
                ['kind' => 'link', 'label' => Text::t('Open Updates'), 'url' => '#/updates']);
        }

        // an OPNsense security update waits: Skip does not silence this
        $waiting = (int)($root['updates']['security_waiting'] ?? -1);
        if ($waiting >= 0) {
            $c[] = self::check('updates:security', self::WARN, $waiting >= Notices::SECURITY_HEALTH
                    ? Text::t('An OPNsense security update has been waiting for 2 weeks')
                    : Text::t('An OPNsense security update is waiting'),
                Text::t('It fixes known security problems. Your network keeps working while it installs.'),
                ['kind' => 'link', 'label' => Text::t('Open Updates'), 'url' => '#/updates']);
        }

        if (!empty($root) && ($root['admin_password_default'] ?? null) === null) {
            $c[] = self::check('password', self::INFO, Text::t('Whether the admin password was changed could not be read'),
                Text::t('Look at the Router login page.'), ['kind' => 'link', 'label' => Text::t('Open Router login'), 'url' => '#/security']);
        } elseif (!empty($root)) {
            $c[] = !empty($root['admin_password_default'])
                ? self::check('password', self::FAIL, Text::t('The admin password is still the default one'),
                    Text::t('Anyone who knows it can change your router. Choose a new one on the Router login page.'),
                    ['kind' => 'link', 'label' => Text::t('Open Router login'), 'url' => '#/security'])
                : self::check('password', self::OK, Text::t('The admin password was changed'), '');
        }

        // the router login: two-step login and the session timeout
        if (!empty($in['login'])) {
            foreach (Login::healthLines(Login::state($in['login']), !empty($in['settings']['login_off_ack']),
                Login::adminReach($in['networks'] ?? []), !empty($in['open_inbound'])) as $line) {
                $c[] = $line;
            }
        }

        // rules added by hand, in calm words; OPNsense's
        // automatic rules are never in this list (Facts); info: never part of the traffic light
        $manual = $in['manual_rules'] ?? [];
        if (!empty($manual)) {
            $check = self::check('manual_rules', self::INFO,
                Text::n('%d firewall rule was added by hand in OPNsense', '%d firewall rules were added by hand in OPNsense', count($manual)),
                Text::t('CalmWall does not change them. To change them, open full OPNsense.'));
            $check['items'] = array_values($manual);
            $c[] = $check;
        }

        // the DNS filter and the threat lists cover IPv4 only
        if (($in['lan_ipv6'] ?? '') !== '') {
            $lan = Text::t('LAN');
            $check = self::check('ipv6:lan', self::WARN, Text::t('Devices in "%s" use IPv6; the DNS filter does not cover it', $lan),
                Text::t('In this version CalmWall filters IPv4 only. With IPv6 off, the devices in "%s" use IPv4 and the filter covers them.', $lan),
                ['kind' => 'ipv6_off', 'label' => Text::t('Turn IPv6 off on "%s"', $lan)]);
            // where it is in OPNsense, for a router CalmWall only shows
            $check['where'] = Text::t('OPNsense: Interfaces › %s › IPv6 Configuration Type: None', (string)($in['lan_descr'] ?? '') ?: 'LAN');
            $c[] = $check;
        }

        // nothing passes in from the internet: OPNsense's default deny does it, so there is no
        // block-all rule to check, only what lets connections in
        if (array_key_exists('open_inbound', $in)) {
            $open = $in['open_inbound'];
            if ($open === []) {
                $c[] = self::check('wan_open', self::OK, Text::t('Nothing is open to the internet'),
                    Text::t('No firewall rule or port forward lets connections in from the internet.'));
            } else {
                $check = self::check('wan_open', self::WARN,
                    Text::n('%d rule lets connections in from the internet', '%d rules let connections in from the internet', count($open)),
                    Text::t('Check that each one is still needed. CalmWall does not change them; open full OPNsense to remove one.'));
                $check['items'] = $open;
                $c[] = $check;
            }
        }

        // objects named like CalmWall's that CalmWall did not create: left alone, never deleted
        $notOurs = $in['not_ours'] ?? [];
        if (!empty($notOurs)) {
            $check = self::check('not_ours', self::INFO,
                Text::n('%d object looks like CalmWall\'s but was not made by it', '%d objects look like CalmWall\'s but were not made by it', count($notOurs)),
                Text::t('CalmWall leaves them alone. If you copied a CalmWall object in OPNsense, give the copy your own description.'));
            $check['items'] = array_values($notOurs);
            $c[] = $check;
        }
        // first, and from the names checks above: the same words as the Overview card
        array_unshift($c, self::internetLine(self::internet($in['internet'] ?? [], $c)));
        return $c;
    }

    /** OPNsense's "Strict security" (the web GUI not as root): the only check, as the others need root */
    public static function strictSecurity(): array
    {
        return [self::check('gui:root', self::FAIL, Text::t('CalmWall needs OPNsense\'s standard web GUI user'),
            Text::t('Turn off Strict security in System › Settings › Administration and restart the router. Until then CalmWall changes nothing.'))];
    }

    /** View only: the checks about the router itself; the page shows their buttons disabled */
    private const VIEW_CHECKS = ['internet', 'dns', 'dns:upstream', 'dns:lan', 'dns:dnssec', 'password', 'manual_rules', 'rules:by_hand', 'wan_open',
        'updates:check', 'updates:security', 'updates:verified', 'updates:calmwall_server', 'calmwall:version', 'disk', 'background', 'ipv6:lan'];

    public static function viewOnly(array $checks, ?bool $suricata): array
    {
        $keep = array_values(array_filter($checks, fn($x) => in_array($x['id'], self::VIEW_CHECKS, true) || str_starts_with($x['id'], 'disk:')));
        // View only filters nothing: the IPv6 line says so, and where to look in OPNsense
        $keep = array_map(fn($x) => $x['id'] === 'ipv6:lan' ? array_merge($x, ['action' => null,
            'detail' => Text::t('CalmWall filters nothing in View only. Its DNS filter, once CalmWall manages the router, covers IPv4 only.')]) : $x, $keep);
        // View only has no Router login or Backups page: the place in OPNsense instead
        $keep = array_map(fn($x) => match ($x['action']['url'] ?? '') {
            '#/security' => array_merge($x, ['action' => null, 'detail' => $x['status'] === self::FAIL ? Text::t('Anyone who knows it can change your router.') : '',
                'where' => Text::t('OPNsense: System › Access › Users')]),
            '#/backups' => array_merge($x, ['action' => null, 'detail' => str_starts_with($x['id'], 'disk:')
                ? Text::t('Old logs and backups take the space. Shorten how long OPNsense keeps logs (System, Settings, Logging).')
                : Text::t('Free space on the router.')]),
            default => $x,
        }, $keep);
        if ($suricata === false) {
            $keep[] = self::check('ids:view', self::WARN, Text::t('Intrusion detection is on in OPNsense, but Suricata is not running'),
                Text::t('CalmWall does not restart it in View only. Look at Services: Intrusion Detection in OPNsense.'));
        }
        return $keep;
    }

    /**
     * a network counts when it is applied and no warning or problem line names it; a line about
     * every network leaves none; the LAN counts when its DHCP line was checked and is fine
     */
    public static function asIntended(array $checks, array $networks): int
    {
        $named = [];
        $lanOk = false;
        foreach ($checks as $x) {
            $parts = explode(':', (string)$x['id']);
            if (in_array($x['status'], [self::WARN, self::FAIL], true)) {
                foreach (array_merge(array_slice($parts, 1), $x['networks'] ?? []) as $p) {
                    $named[$p] = true;
                }
            }
            if (isset($named[self::ALL])) {
                return 0;
            }
            $lanOk = $lanOk || ($x['id'] === 'dhcp:lan' && $x['status'] === self::OK);
        }
        $n = $lanOk && empty($named['lan']) ? 1 : 0;
        foreach ($networks as $uuid => $net) {
            $n += ($net['state'] ?? '') === 'applied' && empty($named[$uuid]) ? 1 : 0;
        }
        return $n;
    }

    /** the checks by weight: problems first, then things to look at, notes last (stable within a kind) */
    public static function byWeight(array $checks): array
    {
        $order = [self::FAIL => 0, self::WARN => 1, 'ok' => 2, 'info' => 3];
        $i = 0;
        $keyed = array_map(fn($c) => [$order[$c['status']] ?? 2, $i++, $c], array_values($checks));
        usort($keyed, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return array_column($keyed, 2);
    }

    /**
     * traffic light: problem (any fail) / look (warnings) / good; with the first line that needs
     * attention by weight ('first': its title) and how many more there are
     */
    public static function summary(array $checks): array
    {
        $attention = array_values(array_filter(self::byWeight($checks), fn($x) => in_array($x['status'], [self::FAIL, self::WARN], true)));
        $light = self::light($checks);
        // the stop and a pause already say what it is
        $named = !empty($light['whole']);
        unset($light['whole']);
        return ['first' => $named ? '' : (string)($attention[0]['title'] ?? ''), 'more' => $named ? 0 : max(0, count($attention) - 1)] + $light;
    }

    private static function light(array $checks): array
    {
        $fail = count(array_filter($checks, fn($x) => $x['status'] === self::FAIL));
        $warns = array_filter($checks, fn($x) => $x['status'] === self::WARN);
        $warn = count($warns);
        // the light must say the same as the red stop banner
        if (!empty(array_filter($checks, fn($x) => $x['id'] === 'stop'))) {
            return ['level' => 'problem', 'count' => $fail + $warn, 'text' => Text::t('Internet is blocked for all networks'), 'whole' => true];
        }
        $paused = count(array_filter($warns, fn($x) => str_starts_with($x['id'], 'paused:')));
        if ($fail === 0 && $paused > 0 && $paused === $warn) {
            return ['level' => 'look', 'count' => $warn,
                'text' => Text::n('%d network is paused', '%d networks are paused', $paused), 'whole' => true];
        }
        if ($fail > 0) {
            return ['level' => 'problem', 'count' => $fail + $warn,
                'text' => Text::n('%d problem needs your attention', '%d problems need your attention', $fail)];
        }
        if ($warn > 0) {
            return ['level' => 'look', 'count' => $warn,
                'text' => Text::n('%d thing to look at', '%d things to look at', $warn)];
        }
        return ['level' => 'good', 'count' => 0, 'text' => Text::t('All good')];
    }

    /** the Firewall page, where the bar's Apply brings the CalmWall rules up to date */
    private static function firewallLink(): array
    {
        return ['kind' => 'link', 'label' => Text::t('Open Firewall'), 'url' => '#/firewall'];
    }

    /** "Block access to the router admin page (Smart Home): turned off in OPNsense." */
    public static function driftLine(array $d, array $networks): string
    {
        $what = (string)($d['step'] ?? '');
        $what = $what !== '' ? mb_strtoupper(mb_substr($what, 0, 1)) . mb_substr($what, 1) : Text::t('A CalmWall rule');
        $net = $networks[$d['network'] ?? '']['name'] ?? '';
        if ($net !== '') {
            $what = Text::t('%s (%s)', $what, $net);
        }
        if (($d['reason'] ?? '') === 'deleted') {
            return Text::t('%s: deleted in OPNsense.', $what);
        }
        $parts = array_map([self::class, 'changeText'], $d['changes'] ?? []);
        return $parts === []
            ? Text::t('%s: changed in OPNsense.', $what)
            : Text::t('%s: in OPNsense now %s.', $what, implode(', ', $parts));
    }

    /** "turned off", "ping interval 1 instead of 5 seconds", "port 80 instead of 53" */
    private static function changeText(array $ch): string
    {
        $f = (string)$ch['field'];
        $now = (string)$ch['now'];
        $was = (string)$ch['calmwall'];
        $onOff = ['enabled' => false, 'dnssec' => false, 'log' => false, 'quick' => false, 'disabled' => true, 'monitor_disable' => true];
        if (array_key_exists($f, $onOff)) {
            $on = ($now === '1') !== $onOff[$f];
            $label = match ($f) {
                'dnssec' => Text::t('DNSSEC'),
                'log' => Text::t('logging'),
                'quick' => Text::t('"apply at once"'),
                default => '',
            };
            return $label === '' ? ($on ? Text::t('turned on') : Text::t('turned off'))
                : ($on ? Text::t('%s turned on', $label) : Text::t('%s turned off', $label));
        }
        $label = match ($f) {
            'action' => Text::t('action'),
            'interface' => Text::t('interfaces'),
            'direction' => Text::t('direction'),
            'ipprotocol', 'protocol' => Text::t('protocol'),
            'source_net', 'source_network' => Text::t('source'),
            'destination_net', 'destination_network' => Text::t('destination'),
            'destination_port', 'port' => Text::t('port'),
            'source_not', 'destination_not' => Text::t('"not" option'),
            'description', 'descr' => Text::t('description'),
            'content', 'source_nets' => Text::t('addresses'),
            'monitor' => Text::t('ping address'),
            'interval' => Text::t('ping interval in seconds'),
            'sequence' => Text::t('position'),
            'hwaddr' => Text::t('MAC address'),
            'ip', 'address' => Text::t('IP address'),
            'host', 'name' => Text::t('name'),
            'target' => Text::t('redirect address'),
            'local_port' => Text::t('redirect port'),
            'server' => Text::t('server'),
            'mode' => Text::t('mode'),
            default => $f,
        };
        $show = fn(string $v) => $v === '' ? Text::t('(empty)') : (mb_strlen($v) > 40 ? mb_substr($v, 0, 37) . '…' : $v);
        return Text::t('%s %s instead of %s', $label, $show($now), $show($was));
    }

    /**
     * without the gateway monitor WAN bytes alone prove nothing (a modem in front answers too):
     * green only when this request's names check passed and traffic passed in the last minutes
     */
    public static function internet(array $gw, array $checks): array
    {
        $failing = array_values(array_filter($checks, fn($x) => in_array($x['id'], ['dns', 'dns:upstream', 'dns:lan'], true) && $x['status'] === self::FAIL));
        if (($gw['measured'] ?? true) !== false) {
            return empty($gw['ok']) || $failing === [] ? $gw
                : ['ok' => false, 'title' => Text::t('Connected, but website names do not work'), 'names' => $failing[0]['title'], 'dns_fix' => true] + $gw;
        }
        $off = ['measured' => false, 'device' => (string)($gw['device'] ?? '')];
        if ($failing !== []) {
            return ['ok' => null, 'warn' => true, 'title' => Text::t('Website names do not work'), 'detail' => $failing[0]['detail'], 'dns_fix' => true] + $off;
        }
        // names work: the upstream line passed; with DNSSEC on it passes only for a checked answer, so
        // a box in front that answers every question itself does not count
        $names = array_filter($checks, fn($x) => $x['id'] === 'dns:upstream' && $x['status'] === self::OK) !== [];
        if ($names && !empty($gw['traffic'])) {
            return ['ok' => true, 'title' => Text::t('Working'),
                'detail' => Text::t('Website names work, and traffic passed through the internet connection (WAN) in the last 3 minutes.')] + $off;
        }
        return ['ok' => null, 'set_up' => false, 'title' => Text::t('Not measured'),
            'detail' => $names ? Text::t('Gateway monitoring is off in OPNsense, and no traffic passed through the internet connection (WAN) in the last 3 minutes.')
                : Text::t('Gateway monitoring is off in OPNsense, and the router could not check website names just now.')] + $off;
    }

    /** the Health line of Health::internet(); failing names are counted once, on their own DNS line */
    private static function internetLine(array $card): array
    {
        $detail = (string)($card['detail'] ?? '');
        if (($card['measured'] ?? true) !== false) {
            return !empty($card['ok']) || !empty($card['names'])
                ? self::check('internet', self::OK, Text::t('The internet connection works'), $detail)
                : self::check('internet', self::FAIL, Text::t('No internet connection'),
                    Text::t('Check the cable and the modem of your provider. CalmWall keeps working inside your home.'));
        }
        return match (true) {
            !empty($card['ok']) => self::check('internet', self::OK, Text::t('The internet connection works'), $detail),
            !empty($card['warn']) => self::check('internet', self::INFO, $card['title'], $detail),
            default => self::check('internet', self::INFO, Text::t('The internet connection is not measured'), $detail),
        };
    }

    /** traffic both ways on the WAN in the last WAN_WINDOW seconds, from its RRD (Adapter\Stats::fetch, 60 s rows) */
    public static function wanTraffic(array $fetch, int $now): bool
    {
        $total = fn(array $names) => array_intersect($fetch['ds'], $names) !== [] ? Stats::total($fetch, $names, $now - self::WAN_WINDOW, 60) : null;
        return self::wanEvidence($total(['inpass', 'inpass6']), $total(['outpass', 'outpass6']));
    }

    /**
     * the gateway monitor is off: traffic passed through the internet connection in both
     * directions recently, more than a DHCP renewal or a blocked scan makes
     */
    public static function wanEvidence(?float $down, ?float $up): bool
    {
        return $down !== null && $up !== null && $down >= self::WAN_FLOOR && $up >= self::WAN_FLOOR;
    }

    /**
     * Firewall rules and port forwards that let connections in on an internet port, in plain words;
     * a rule without an interface (floating, all interfaces) counts too
     */
    public static function openToInternet(array $inbound, array $facts): array
    {
        $out = [];
        foreach ($inbound as $r) {
            $ifs = self::members($r['interfaces'] ?? [], $facts);
            if ($ifs !== [] && array_filter($ifs, fn($i) => Preflight::internetPort((string)$i, $facts)) === []) {
                continue;
            }
            $name = (string)$r['name'] !== '' ? (string)$r['name'] : Text::t('(no description)');
            $out[] = match ($r['kind'] ?? '') {
                'forward' => Text::t('Port forward: %s', $name),
                'onetoone' => Text::t('One-to-one NAT: %s', $name),
                default => Text::t('Firewall rule: %s', $name),
            };
        }
        sort($out);
        return array_values(array_unique($out));
    }

    /**
     * pass rules made by hand on an inside interface (or a group with one, or every interface) are
     * evaluated with CalmWall's and may pass what CalmWall blocks
     */
    public static function insideByHand(array $manualPass, array $facts): array
    {
        $out = [];
        foreach ($manualPass as $r) {
            $ifs = self::members($r['interfaces'] ?? [], $facts);
            if ($ifs === [] || array_filter($ifs, fn($i) => !Preflight::internetPort((string)$i, $facts)) !== []) {
                $out[] = (string)$r['name'] !== '' ? (string)$r['name'] : Text::t('(no description)');
            }
        }
        sort($out);
        return array_values(array_unique($out));
    }

    /** interface groups resolved to their members: a rule on a group applies on each of them */
    private static function members(array $ifs, array $facts): array
    {
        $groups = array_column($facts['groups'] ?? [], 'members', 'ifname');
        $out = [];
        foreach ($ifs as $i) {
            $out = array_merge($out, isset($groups[$i]) ? (array)$groups[$i] : [$i]);
        }
        return array_values(array_unique($out));
    }

    /** the router's helper did not answer: whether DHCP runs is not known, only what is set */
    private static function dhcpUnknown(string $id, string $name, array $range): array
    {
        return self::check($id, self::INFO, Text::t('DHCP in "%s" could not be checked', $name),
            Text::t('The router did not answer this check. Set: %s to %s.', $range['start'], $range['end']));
    }

    private static function check(string $id, string $status, string $title, string $detail, ?array $action = null): array
    {
        return ['id' => $id, 'status' => $status, 'title' => $title, 'detail' => $detail, 'action' => $action];
    }

    private static function open(string $uuid): array
    {
        return ['kind' => 'open', 'label' => Text::t('Open the network'), 'network' => $uuid];
    }

    public static function toggleLabel(string $toggle): string
    {
        return match ($toggle) {
            'block_to_other' => Text::t('Block access to other networks'),
            'block_from_other' => Text::t('Block access from other networks'),
            'block_from_trusted' => Text::t('Also block your Trusted networks'),
            'block_admin' => Text::t('Block the router admin page'),
            'block_ping' => Text::t('Block ping to the router'),
            'scan_protection' => Text::t('Scan protection'),
            'force_dns' => Text::t('Force router DNS'),
            default => $toggle,
        };
    }
}
