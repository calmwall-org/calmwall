#!/usr/local/bin/php
<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

/*
 * Root-only health facts and scan-protection housekeeping, called by configd.
 * The output carries no secrets: only true/false and lists.
 */

require_once('script/load_phalcon.php');

// no key, secret or password in any trace or log line
\OPNsense\CalmWall\Engine\Secrets::quietTraces();

use OPNsense\CalmWall\Adapter\Background;
use OPNsense\CalmWall\Adapter\Scanners;
use OPNsense\CalmWall\Adapter\Build;
use OPNsense\CalmWall\Adapter\DnsTest;
use OPNsense\CalmWall\Adapter\Updater;
use OPNsense\CalmWall\Engine\ConfigdArgs;
use OPNsense\Core\Config;

$mode = $argv[1] ?? 'health';

function running(string $process): bool
{
    exec('/bin/pgrep -x ' . escapeshellarg($process), $out, $rc);
    return $rc === 0;
}

/**
 * A random name under a TLD, so no cache answers; with $dnssec a TLD's SOA, signed only by the root
 * and the TLD, never by one domain. [answers, DNSSEC validated ("ad")]
 */
function publicDns(string $server, bool $dnssec = false): array
{
    // a cold lookup through Unbound's full recursion can take 5-6 s; less reads a working internet as down
    $drill = fn(string $name, string $type) => (string)shell_exec('/usr/bin/timeout -f 8 /usr/bin/drill -D ' . escapeshellarg($name)
        . ' @' . escapeshellarg($server) . ' ' . escapeshellarg($type) . ' 2>/dev/null');
    $ok = DnsTest::drillAnswered($drill(DnsTest::wayOutName(), 'A'));
    return [$ok, $ok && $dnssec && DnsTest::drillSecure($drill(DnsTest::SIGNED[0], 'SOA'))];
}

/** the last download attempt is the mtime of <alias>.md5.txt: OPNsense touches it on every attempt */
function threatTables(): array
{
    $errors = $fetched = [];
    $urls = array_column(array_values(\OPNsense\CalmWall\Engine\Threats::LISTS), 3, 2);
    // the dated files: a new router has no latest.log until its first log rotation
    $files = implode(' ', array_map('escapeshellarg', \OPNsense\CalmWall\Adapter\Logs::recent('firewall', 2)));
    $log = $files === '' ? '' : (string)shell_exec('/usr/bin/timeout -f 5 /bin/sh -c '
        . escapeshellarg("grep -hE 'alias resolve error calmwall_|fetch alias url ' $files | tail -200"));
    foreach (explode("\n", $log) as $line) {
        if (!preg_match('/^<\d+>1 (\S+) /', $line, $t)) {
            continue;
        }
        if (preg_match('/alias resolve error (calmwall_\w+)/', $line, $m)) {
            $errors[$m[1]] = max($errors[$m[1]] ?? 0, (int)strtotime($t[1]));
        } elseif (preg_match('/fetch alias url (\S+) \((lines|bytes): /', $line, $m) && isset($urls[$m[1]])) {
            $fetched[$urls[$m[1]]] = max($fetched[$urls[$m[1]]] ?? 0, (int)strtotime($t[1]));
        }
    }
    $out = [];
    foreach (\OPNsense\CalmWall\Engine\Threats::LISTS as [, , , $alias]) {
        $file = "/var/db/aliastables/$alias.txt";
        $text = is_file($file) ? (string)file_get_contents($file) : '';
        $out[$alias] = ['count' => $text === '' ? 0 : substr_count($text, "\n") + 1,
            'attempt' => (int)@filemtime("/var/db/aliastables/$alias.md5.txt"), 'error' => $errors[$alias] ?? 0,
            'fetched' => $fetched[$alias] ?? 0, 'exists' => is_file($file)];
    }
    return $out;
}

/**
 * Once per boot, 30 minutes after the start (uptime, not the clock; /var/run is emptied at boot):
 * lists whose download failed are loaded again, as by hand: the hash file away, then OPNsense's update.
 */
function listsRetry(): string
{
    $mark = '/var/run/calmwall-lists-retry';
    if (is_file($mark) || hrtime(true) / 1e9 < \OPNsense\CalmWall\Engine\Threats::RETRY_AFTER_START) {
        return 'wait';
    }
    touch($mark);
    if (\OPNsense\CalmWall\CalmWall::viewOnly()) {
        return 'view';
    }
    $mdl = new \OPNsense\CalmWall\CalmWall();
    $settings = $mdl->settingsArray();
    $networks = $mdl->networksArray();
    $done = [];
    $status = \OPNsense\CalmWall\Engine\Threats::status($settings, threatTables(), time(),
        !empty(array_filter($networks, [\OPNsense\CalmWall\Engine\Threats::class, 'usesDoh'])));
    $aliases = \OPNsense\CalmWall\Engine\Threats::retryAliases($status);
    foreach ($aliases as $alias) {
        @unlink("/var/db/aliastables/$alias.md5.txt");
    }
    if ($aliases !== []) {
        (new \OPNsense\Core\Backend())->configdRun('filter refresh_aliases', true);
        $done[] = 'threats';
    }
    if (\OPNsense\CalmWall\Adapter\HealthFacts::filtersUsed($settings, $networks, \OPNsense\CalmWall\Adapter\Facts::collect())
        && \OPNsense\CalmWall\Adapter\Dnsbl::facts()['entries'] < \OPNsense\CalmWall\Engine\Filters::MIN_NAMES) {
        (new \OPNsense\Core\Backend())->configdRun('unbound dnsbl', true);
        $done[] = 'dnsbl';
    }
    return implode(',', $done) ?: 'nothing';
}

try {
    if ($mode === 'health') {
        $cfg = Config::getInstance()->object();
        // admin password still the factory default "opnsense"? Only the answer leaves this script.
        // null: no root password hash to read, so not known
        $default = null;
        foreach ($cfg->xpath('/*/system/user') as $user) {
            if ((string)$user->name === 'root' && (string)$user->password !== '') {
                $default = password_verify('opnsense', (string)$user->password);
            }
        }
        // DNS answers: the router's own name through Unbound on 127.0.0.1 (no query leaves the router)
        $name = trim((string)$cfg->system->hostname . '.' . (string)$cfg->system->domain, '.');
        exec('/usr/bin/timeout -f 3 /usr/bin/drill -Q ' . escapeshellarg($name) . ' @127.0.0.1 2>/dev/null', $answer, $rc);
        [$publicDns, $dnssecOk] = publicDns('127.0.0.1', true);
        // what devices get: the same question at the home network's address (Unbound's listen
        // addresses and access lists), only when the router itself gets an answer
        $home = (string)(new \OPNsense\CalmWall\CalmWall())->settings->trunk_interface;
        $lanIp = (string)($cfg->interfaces->$home->ipaddr ?? '');
        $lanDns = $publicDns && filter_var($lanIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? publicDns($lanIp)[0] : null;
        $result = [
            'status' => 'ok',
            'admin_password_default' => $default,
            'unbound_running' => running('unbound'),
            'dns_answers' => $rc === 0 && !empty(array_filter($answer)),
            'dns_name' => $name,
            'public_dns' => $publicDns,
            'lan_dns' => $lanDns,
            // the DNS filter lists: when OPNsense built them, when the running Unbound loaded them
            // (the lookup above makes it look for a new file), and how many names
            ...array_combine(['dnsbl_built', 'dnsbl_loaded', 'dnsbl_broken', 'dnsbl_entries'], array_values(\OPNsense\CalmWall\Adapter\Dnsbl::facts())),
            'dnssec_ok' => $dnssecOk,
            'dnsmasq_running' => running('dnsmasq'),
            'scanners' => Scanners::blocked(),
            'conf_free' => (int)@disk_free_space('/conf'),
            'test_allow_lockout' => is_file('/conf/calmwall/test-allow-lockout'),
            'test_firmware' => is_file(Updater::TEST_FIRMWARE),
            'test_build' => Build::test(),
            'updates' => Updater::peek(),
            'background' => Background::facts(),
            'threat_tables' => threatTables(),
            'ids_watch' => \OPNsense\CalmWall\Adapter\IdsWatch::facts(),
            'ids_rules' => ['last' => \OPNsense\CalmWall\Adapter\RuleUpdates::last(), 'files' => \OPNsense\CalmWall\Adapter\RuleUpdates::filesTime()],
            'log_guard' => \OPNsense\CalmWall\Adapter\LogGuard::facts(),
        ];
    } elseif ($mode === 'scanners') {
        [$action, $ip] = ConfigdArgs::read('scanners', array_slice($argv, 2));
        $result = match ($action ?: 'watch') {
            'watch' => ['status' => 'ok', 'new' => Scanners::watch()],
            'unblock' => Scanners::unblock((string)$ip),
            default => ['status' => 'error', 'message' => 'unknown action'],
        };
    } elseif ($mode === 'ids_status') {
        $result = ['status' => 'ok', 'watch' => \OPNsense\CalmWall\Adapter\IdsWatch::facts()];
    } elseif ($mode === 'ids_recent') {
        $result = ['status' => 'ok', 'alerts' => \OPNsense\CalmWall\Adapter\IdsAlerts::recent(20),
            'watch' => \OPNsense\CalmWall\Adapter\IdsWatch::facts()];
    } elseif ($mode === 'dnstest') {
        [$dnsMode, $providers, $dnssec] = ConfigdArgs::read('dnstest', array_slice($argv, 2));
        $result = match ($dnsMode) {
            'current' => ['status' => 'ok', 'ok' => publicDns('127.0.0.1')[0]],
            'dot', 'plain', 'recursive' => ['status' => 'ok'] + \OPNsense\CalmWall\Adapter\DnsTest::probe($dnsMode,
                \OPNsense\CalmWall\Adapter\DnsTest::argSettings((string)$providers, (string)$dnssec)),
            default => ['status' => 'error', 'message' => 'unknown DNS mode'],
        };
    } elseif ($mode === 'threat_tables') {
        $result = ['status' => 'ok', 'tables' => threatTables()];
    } elseif ($mode === 'threats') {
        // cron: events for devices that tried to reach a known threat address
        // and events for new Suricata alerts
        $result = ['status' => 'ok', 'new' => \OPNsense\CalmWall\Adapter\ThreatWatch::watch(),
            'ids' => \OPNsense\CalmWall\Adapter\IdsAlerts::watch(), 'lists' => listsRetry()];
    } elseif ($mode === 'lists_daily') {
        // OPNsense rebuilds the DNS filter only on an apply; our own job must never empty a working
        // filter, so it runs only while names resolve
        $mdl = new \OPNsense\CalmWall\CalmWall();
        $run = !\OPNsense\CalmWall\CalmWall::viewOnly()
            && \OPNsense\CalmWall\Adapter\HealthFacts::filtersUsed($mdl->settingsArray(), $mdl->networksArray(), \OPNsense\CalmWall\Adapter\Facts::collect())
            && publicDns('127.0.0.1')[0];
        if ($run) {
            (new \OPNsense\Core\Backend())->configdRun('unbound dnsbl', true);
        }
        $result = ['status' => 'ok', 'action' => $run ? 'update' : 'skip'];
    } else {
        $result = ['status' => 'error', 'message' => 'unknown mode'];
    }
} catch (\Throwable $e) {
    syslog(LOG_ERR, 'calmwall health: ' . \OPNsense\CalmWall\Engine\Secrets::exception($e));
    $result = ['status' => 'error', 'message' => \OPNsense\CalmWall\Engine\Secrets::mask($e->getMessage())];
}
echo \OPNsense\CalmWall\Engine\Json::line($result);
