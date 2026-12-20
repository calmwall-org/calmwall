<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Stats as Calc;
use OPNsense\CalmWall\Engine\Ip4;
use OPNsense\CalmWall\Engine\Online;
use OPNsense\Core\Config;

/**
 * monitoring facts from what OPNsense already records (RRD, dpinger, ARP, logs, Unbound counters):
 * no new services, nothing sent anywhere; root only
 */
class Stats
{
    public const RRD = '/var/db/rrd';
    public const STATE = '/var/db/calmwall/stats.json';

    public static function collect(int $monthDay = 1): array
    {
        $now = time();
        $day = Calc::dayStart($now);
        $month = Calc::monthStart($now, $monthDay);
        $cfg = Config::getInstance()->object();
        $wanDev = (string)($cfg->interfaces->wan->if ?? '');

        // internet traffic: WAN in = download, out = upload (bytes per second)
        $day5 = self::fetch('wan-traffic', 300, $now - 86400, $now);
        $hourly = self::fetch('wan-traffic', 3600, $month - 3600, $now);
        $today5 = self::fetch('wan-traffic', 300, $day - 300, $now);
        $dayTotal = [
            round(Calc::total($today5, ['inpass', 'inpass6'], $day, 300)),
            round(Calc::total($today5, ['outpass', 'outpass6'], $day, 300)),
        ];
        $traffic = [
            'day' => Calc::thin(self::pairs($day5, ['inpass', 'inpass6'], ['outpass', 'outpass6']), 288),
            'month' => self::pairs($hourly, ['inpass', 'inpass6'], ['outpass', 'outpass6']),
            'day_total' => $dayTotal,
            'month_total' => Calc::monthTotal($hourly, $month, $day, $dayTotal),
        ];

        // pf's interface counters, not the RRD: it counts a re-created interface as a 4 GB wrap
        $state = self::countersToday(self::state(), $day, $wanDev);
        $perNet = array_map(fn($c) => (int)$c['today'], $state['ifs']);
        $blocked = isset($state['wan_block']['wan']) ? (int)$state['wan_block']['wan']['today'] : null;

        $cpu = self::fetch('system-processor', 300, $now - 86400, $now);
        $cpuNow = Calc::last(self::fetch('system-processor', 60, $now - 600, $now), Calc::CPU_COLUMNS);
        $memDay = self::fetch('system-memory', 300, $now - 86400, $now);

        $dns = self::unboundQueries();
        if ($dns !== null) {
            $state['dns'] = Calc::dayCounter($state['dns'] ?? [], $dns, $day);
        }
        $threats = self::threatsToday($day);
        $week = self::threatsWeek($state, $day, $threats);
        self::save($state);

        return [
            'now' => $now,
            'day_start' => $day,
            'month_start' => $month,
            // the router's calendar date: the browser may be in another time zone
            'month_from' => date('Y-m-d', $month),
            'boot' => self::bootTime(),
            'wan' => ['device' => $wanDev, 'ip' => self::ipv4($wanDev)],
            'traffic' => $traffic,
            'networks' => $perNet,
            'wan_blocked_today' => $blocked,
            'dns_today' => $dns !== null ? (int)$state['dns']['today'] : null,
            'threats_today' => $threats,
            'threats_week' => $week,
            'disk' => self::disk(),
            'devices' => self::devices($wanDev),
            'gateway' => self::gateway($now),
            'cpu' => ['now' => $cpuNow === null ? null : round($cpuNow, 1), 'cores' => (int)trim((string)shell_exec('/sbin/sysctl -n hw.ncpu')),
                'day' => Calc::thin(Calc::series($cpu, Calc::CPU_COLUMNS), 144)],
            'memory' => self::memory() + ['day' => Calc::thin(Calc::series($memDay, ['active', 'wire']), 144)],
            'temperature' => self::temperature(),
            'temperature_day' => array_values(array_filter($state['temp'] ?? [], fn($p) => $p[0] >= $now - 86400)),
        ];
    }

    /** every minute: Unbound's and pf's counters restart at 0 with the service or a re-created interface */
    public static function tick(): void
    {
        $day = Calc::dayStart(time());
        $state = self::countersToday(self::state(), $day, (string)(Config::getInstance()->object()->interfaces->wan->if ?? ''));
        $dns = self::unboundQueries();
        if ($dns !== null) {
            $state['dns'] = Calc::dayCounter($state['dns'] ?? [], $dns, $day);
        }
        // temperature has no RRD in OPNsense: a sample every 5 minutes, 24 hours (only with a sensor)
        $temp = self::temperature();
        $state['temp'] = $state['temp'] ?? [];
        $last = end($state['temp']) ?: [0, 0];
        if ($temp !== null && time() - (int)$last[0] >= 290) {
            $state['temp'][] = [time(), $temp];
            $state['temp'] = array_values(array_filter($state['temp'], fn($p) => $p[0] >= time() - 86400));
        }
        self::save($state);
    }

    private static function countersToday(array $state, int $day, string $wanDev): array
    {
        $pf = Calc::parsePfInterfaces((string)shell_exec('/usr/bin/timeout -f 10 /sbin/pfctl -vvsI 2>/dev/null'));
        $state['ifs'] = Calc::interfacesToday($state['ifs'] ?? [], $pf, self::internalInterfaces(), $day);
        $state['wan_block'] = $wanDev !== '' ? Calc::interfacesToday($state['wan_block'] ?? [], $pf, ['wan' => $wanDev], $day, 'blocked') : [];
        return $state;
    }

    public static function fetch(string $name, int $step, int $from, int $until): array
    {
        $file = self::RRD . '/' . $name . '.rrd';
        if (!preg_match('/^[A-Za-z0-9_.-]+$/', $name) || !is_file($file)) {
            return ['ds' => [], 'rows' => []];
        }
        $cmd = sprintf('/usr/local/bin/rrdtool fetch %s AVERAGE -r %d -s %d -e %d 2>/dev/null',
            escapeshellarg($file), $step, $from - $from % $step, $until - $until % $step);
        return Calc::parseFetch((string)shell_exec($cmd));
    }

    /** [[time, down bytes/s, up bytes/s], ...] */
    private static function pairs(array $f, array $in, array $out): array
    {
        $a = Calc::series($f, $in);
        $b = Calc::series($f, $out);
        $rows = [];
        foreach ($a as $i => [$t, $v]) {
            $rows[] = [$t, $v, $b[$i][1] ?? null];
        }
        return $rows;
    }

    /** interface name => device of everything but the WAN that OPNsense records traffic for */
    public static function internalInterfaces(): array
    {
        $out = [];
        foreach (Config::getInstance()->object()->interfaces->children() as $name => $node) {
            if ($name === 'wan' || empty((string)$node->enable) && $name !== 'lan' || (string)($node->if ?? '') === '') {
                continue;
            }
            $out[$name] = (string)$node->if;
        }
        return $out;
    }

    private static function ipv4(string $dev): string
    {
        if ($dev === '') {
            return '';
        }
        $out = (string)shell_exec('/sbin/ifconfig ' . escapeshellarg($dev) . ' inet 2>/dev/null');
        return preg_match('/inet (\d+\.\d+\.\d+\.\d+)/', $out, $m) ? $m[1] : '';
    }

    private static function bootTime(): int
    {
        $out = (string)shell_exec('/sbin/sysctl -n kern.boottime');
        return preg_match('/sec = (\d+)/', $out, $m) ? (int)$m[1] : 0;
    }

    private static function unboundQueries(): ?int
    {
        if (!is_file('/var/unbound/unbound.conf')) {
            return null;
        }
        $out = (string)shell_exec('/usr/bin/timeout -f 5 /usr/local/sbin/unbound-control -c /var/unbound/unbound.conf stats_noreset 2>/dev/null');
        return preg_match('/^total\.num\.queries=(\d+)/m', $out, $m) ? (int)$m[1] : null;
    }

    /** firewall log lines of CalmWall's threat-list rules plus Suricata's EVE alerts, blocked and only seen */
    private static function threatsToday(int $day): array
    {
        return self::threatsOn($day, '/var/log/filter/filter_' . date('Ymd', $day) . '.log');
    }

    /** [[midnight, threats blocked, alerts only seen], ...] for the last 7 days, today last */
    private static function threatsWeek(array &$state, int $today, array $todays): array
    {
        // a key of its own: an older version reads 'threat_days' as plain counts
        $done = $state['threat_seen_days'] ?? [];
        unset($state['threat_days']);
        $out = [];
        for ($i = 6; $i >= 0; $i--) {
            $d = Calc::dayStart($today - $i * 86400 + 43200);
            if ($i === 0) {
                $out[] = [$d, $todays['total'], $todays['seen']];
                continue;
            }
            $key = (string)$d;
            if (!isset($done[$key])) {
                $file = '/var/log/filter/filter_' . date('Ymd', $d) . '.log';
                $t = is_file($file) || is_file(IdsAlerts::EVE) ? self::threatsOn($d, $file) : null;
                $done[$key] = $t !== null ? [$t['total'], $t['seen']] : null;
            }
            $out[] = [$d, $done[$key][0] ?? null, $done[$key][1] ?? null];
        }
        $state['threat_seen_days'] = array_filter($done, fn($k) => (int)$k >= $today - 8 * 86400, ARRAY_FILTER_USE_KEY);
        return $out;
    }

    /** threat-list blocks in one day's firewall log + Suricata drops of that day */
    private static function threatsOn(int $day, string $filterFile): array
    {
        $lists = 0;
        $labels = array_keys(ThreatWatch::labels());
        if ($labels !== [] && is_file($filterFile)) {
            $fh = @fopen($filterFile, 'r');
            $want = array_flip($labels);
            while ($fh && ($line = fgets($fh)) !== false) {
                $p = strpos($line, '] ');
                $f = explode(',', $p === false ? $line : substr($line, $p + 2), 8);
                if (isset($f[3], $want[$f[3]]) && ($f[6] ?? '') === 'block') {
                    $lists++;
                }
            }
            $fh && fclose($fh);
        }
        [$ips, $seen] = [0, 0];
        if (is_file(IdsAlerts::EVE) && ($fh = @fopen(IdsAlerts::EVE, 'r'))) {
            $lines = (function () use ($fh) {
                while (($line = fgets($fh)) !== false) {
                    yield $line;
                }
            })();
            [$ips, $seen] = \OPNsense\CalmWall\Engine\Stats::alertCounts($lines, date('Y-m-d', $day));
            fclose($fh);
        }
        return ['lists' => $lists, 'ips' => $ips, 'seen' => $seen, 'total' => $lists + $ips];
    }

    /** the counts of the "Who is online" list, so the numbers and the list always agree */
    private static function devices(string $wanDev): array
    {
        [$total, $per] = Online::counts(self::online(false));
        return ['total' => $total, 'per' => $per];
    }

    /**
     * ARP (also static addresses) plus active DHCP leases on the inside interfaces, never the
     * router's own; in display order: LAN, CalmWall networks, other interfaces
     */
    public static function online(bool $names = true): array
    {
        $ifaces = self::internalInterfaces();
        $mdl = new CalmWall();
        $byIf = [];
        foreach ($mdl->networksArray() as $uuid => $n) {
            if ((string)$n['interface'] !== '' && ($n['state'] ?? '') !== 'deleting') {
                $byIf[(string)$n['interface']] = [$uuid, (int)$n['dhcp_lease']];
            }
        }
        $lanLease = 0;
        try {
            foreach ((new \OPNsense\Dnsmasq\Dnsmasq())->dhcp_ranges->iterateItems() as $r) {
                if ((string)$r->interface === 'lan' && Ip4::isAddress((string)$r->start_addr)) {
                    $lanLease = (int)(string)$r->lease_time;
                    break;
                }
            }
        } catch (\Throwable $e) {
            // no Dnsmasq model: OPNsense's default lease time
        }
        $order = array_merge(isset($ifaces['lan']) ? ['lan'] : [], array_keys($byIf), array_keys($ifaces));
        $nets = [];
        foreach (array_unique($order) as $if) {
            if (!isset($ifaces[$if])) {
                continue;
            }
            $out = (string)shell_exec('/sbin/ifconfig ' . escapeshellarg($ifaces[$if]) . ' inet 2>/dev/null');
            [$addr, $bits] = preg_match('/inet (\d+\.\d+\.\d+\.\d+) netmask 0x([0-9a-f]{8})/', $out, $m)
                ? [$m[1], substr_count(decbin(hexdec($m[2])), '1')] : ['0.0.0.0', 32];
            $nets[$if] = [$ifaces[$if], $addr, $bits, $if === 'lan' ? 'lan' : ($byIf[$if][0] ?? ''),
                $if === 'lan' ? $lanLease : ($byIf[$if][1] ?? 0)];
        }
        $arp = json_decode((string)shell_exec('/usr/sbin/arp -an --libxo json 2>/dev/null'), true)['arp']['arp-cache'] ?? [];
        $leases = json_decode((string)shell_exec('/usr/bin/timeout -f 10 /usr/local/sbin/configctl dnsmasq list leases 2>/dev/null'), true)['records'] ?? [];
        return Online::list(is_array($arp) ? $arp : [], is_array($leases) ? $leases : [], $nets,
            $names ? DeviceNames::byIp(is_array($leases) ? $leases : []) : [], time());
    }

    /** the internet gateway: status, latency and loss (only when OPNsense monitors it), 24 h latency, share up this week */
    private static function gateway(int $now): array
    {
        $gw = self::gatewayStatus(Facts::wanGateway()['name'] ?? null);
        if ($gw === null) {
            return ['name' => '', 'status' => 'unknown', 'monitored' => false];
        }
        $num = fn($v) => is_numeric(rtrim((string)$v, ' ms%')) ? (float)rtrim((string)$v, ' ms%') : null;
        $name = (string)$gw['name'];
        $quality = self::fetch($name . '-quality', 300, $now - 86400, $now);
        $week = self::fetch($name . '-quality', 3600, $now - 7 * 86400, $now);
        return [
            'name' => $name,
            'status' => (string)($gw['status'] ?? ''),
            'monitored' => ($gw['monitor'] ?? '~') !== '~',
            'monitor' => ($gw['monitor'] ?? '~') !== '~' ? (string)$gw['monitor'] : '',
            'delay_ms' => $num($gw['delay'] ?? null),
            'loss_pct' => $num($gw['loss'] ?? null),
            // dpinger's RRD stores the delay in seconds
            'day' => Calc::thin(Calc::series($quality, ['delay'], 1000.0), 96),
            'up_week' => Calc::upShare($week),
        ];
    }

    /** OPNsense's status of the internet gateway CalmWall uses, or null */
    private static function gatewayStatus(?string $name): ?array
    {
        if ($name === null) {
            return null;
        }
        $all = json_decode((string)shell_exec('/usr/local/sbin/configctl interface gateways status 2>/dev/null'), true) ?: [];
        foreach ($all as $g) {
            if ((string)($g['name'] ?? '') === $name) {
                return $g;
            }
        }
        return null;
    }

    /** the status can still name a monitor whose process has died, so check both */
    public static function monitorRunning(string $name): bool
    {
        $gw = self::gatewayStatus($name);
        if ($gw === null || ($gw['monitor'] ?? '~') === '~') {
            return false;
        }
        exec('/bin/pgrep -F ' . escapeshellarg('/var/run/dpinger_' . $gw['name'] . '.pid') . ' >/dev/null 2>&1', $out, $rc);
        return $rc === 0;
    }

    private static function memory(): array
    {
        $v = fn($n) => (int)trim((string)shell_exec('/sbin/sysctl -n ' . $n . ' 2>/dev/null'));
        $page = $v('hw.pagesize');
        $total = $v('hw.physmem');
        $free = ($v('vm.stats.vm.v_free_count') + $v('vm.stats.vm.v_inactive_count') + $v('vm.stats.vm.v_laundry_count')) * $page;
        // the ZFS cache gives memory back when it is needed: not "used"
        $used = max(0, $total - $free - $v('kstat.zfs.misc.arcstats.size'));
        return ['total_mb' => (int)round($total / 1048576), 'used_mb' => (int)round($used / 1048576)];
    }

    /** the router's disk: the ZFS pool when there is one, else the root file system */
    private static function disk(): ?array
    {
        $z = trim((string)shell_exec('/sbin/zpool list -Hp -o size,alloc 2>/dev/null | head -1'));
        if (preg_match('/^(\d+)\s+(\d+)$/', $z, $m) && (int)$m[1] > 0) {
            return ['total_gb' => round((int)$m[1] / 1e9), 'used_pct' => (int)round(100 * (int)$m[2] / (int)$m[1])];
        }
        $df = preg_split('/\s+/', trim((string)shell_exec('/bin/df -k / 2>/dev/null | tail -1')));
        if (count($df) >= 5 && (int)$df[1] > 0) {
            return ['total_gb' => round((int)$df[1] * 1024 / 1e9), 'used_pct' => (int)round(100 * (int)$df[2] / (int)$df[1])];
        }
        return null;
    }

    private static function temperature(): ?float
    {
        foreach (['dev.cpu.0.temperature', 'hw.acpi.thermal.tz0.temperature'] as $oid) {
            $c = Calc::celsius((string)shell_exec('/sbin/sysctl -n ' . $oid . ' 2>/dev/null'));
            if ($c !== null) {
                return $c;
            }
        }
        return null;
    }

    private static function state(): array
    {
        $s = json_decode((string)@file_get_contents(self::STATE), true);
        return is_array($s) ? $s : [];
    }

    private static function save(array $state): void
    {
        if (RootFile::writePrivate(self::STATE . '.tmp', (string)json_encode($state))) {
            rename(self::STATE . '.tmp', self::STATE);
        }
    }
}
