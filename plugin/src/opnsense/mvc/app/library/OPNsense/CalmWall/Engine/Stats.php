<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Engine;

/**
 * monitoring numbers for the Overview and the Protection page;
 * pure: the Adapter reads OPNsense, this only computes
 */
final class Stats
{
    /**
     * "rrdtool fetch" text -> ['ds' => names, 'rows' => [[time, [value|null, ...]], ...]]
     * (a row's time is the END of its step; "nan" / "-nan" = unknown)
     */
    public static function parseFetch(string $out): array
    {
        $ds = [];
        $rows = [];
        foreach (preg_split('/\R/', $out) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!str_contains($line, ':')) {
                $ds = preg_split('/\s+/', $line);
                continue;
            }
            [$time, $rest] = explode(':', $line, 2);
            if (!ctype_digit($time)) {
                continue;
            }
            $vals = [];
            foreach (preg_split('/\s+/', trim($rest)) as $v) {
                $vals[] = is_numeric($v) && !is_nan((float)$v) ? (float)$v : null;
            }
            $rows[] = [(int)$time, $vals];
        }
        return ['ds' => $ds, 'rows' => $rows];
    }

    /** column positions of the named data sources (missing names are left out) */
    public static function columns(array $fetch, array $names): array
    {
        $out = [];
        foreach ($names as $n) {
            $i = array_search($n, $fetch['ds'], true);
            if ($i !== false) {
                $out[] = $i;
            }
        }
        return $out;
    }

    /**
     * rate (per second) rows -> total since $from: each row covers the $step seconds before its
     * time; unknown rows count 0; a row that starts before $from counts only its part after it
     */
    public static function total(array $fetch, array $names, int $from, int $step, ?int $until = null): float
    {
        $cols = self::columns($fetch, $names);
        $sum = 0.0;
        foreach ($fetch['rows'] as [$t, $vals]) {
            if ($t <= $from || ($until !== null && $t - $step >= $until)) {
                continue;
            }
            $part = min($step, $t - $from) / $step;
            foreach ($cols as $c) {
                $sum += ($vals[$c] ?? 0.0) * $step * $part;
            }
        }
        return $sum;
    }

    /**
     * [down, up] bytes this month: the finished days from the hourly archive + today as counted for
     * "today" (the hourly archive lags behind by its open hour), so the month is never less than today
     */
    public static function monthTotal(array $hourly, int $monthStart, int $dayStart, array $dayTotal): array
    {
        $done = $dayStart > $monthStart;
        return [
            round(($done ? self::total($hourly, ['inpass', 'inpass6'], $monthStart, 3600, $dayStart) : 0) + $dayTotal[0]),
            round(($done ? self::total($hourly, ['outpass', 'outpass6'], $monthStart, 3600, $dayStart) : 0) + $dayTotal[1]),
        ];
    }

    /** chart points [[time, value], ...] of the sum of the named columns (null = unknown) */
    public static function series(array $fetch, array $names, float $scale = 1.0): array
    {
        $cols = self::columns($fetch, $names);
        $out = [];
        foreach ($fetch['rows'] as [$t, $vals]) {
            $v = null;
            foreach ($cols as $c) {
                if ($vals[$c] !== null) {
                    $v = ($v ?? 0.0) + $vals[$c];
                }
            }
            $out[] = [$t, $v === null ? null : round($v * $scale, 3)];
        }
        return $out;
    }

    /** the newest known value of the sum of the named columns */
    public static function last(array $fetch, array $names): ?float
    {
        foreach (array_reverse(self::series($fetch, $names)) as [, $v]) {
            if ($v !== null) {
                return $v;
            }
        }
        return null;
    }

    /**
     * a sysctl temperature ("46.0C") -> degrees, or null when it is no real reading: without a sensor
     * some boards report 0 K ("-273.1C")
     */
    public static function celsius(string $sysctl): ?float
    {
        if (!preg_match('/^(-?\d+(\.\d+)?)C$/', trim($sysctl), $m)) {
            return null;
        }
        $c = (float)$m[1];
        return $c > -40 && $c < 150 ? $c : null;
    }

    /** local midnight of the day of $now */
    public static function dayStart(int $now): int
    {
        return (int)strtotime('today', $now);
    }

    /**
     * start of the traffic month: the most recent day $day (1-28) at midnight ("month starts on
     * day N"), local time
     */
    public static function monthStart(int $now, int $day): int
    {
        $day = max(1, min(28, $day));
        $y = (int)date('Y', $now);
        $m = (int)date('n', $now);
        $start = mktime(0, 0, 0, $m, $day, $y);
        if ($start > $now) {
            $start = mktime(0, 0, 0, $m - 1, $day, $y);
        }
        return (int)$start;
    }

    /**
     * pfctl -vvsI -> device => ['cleared', 'bytes' (in + out), 'in', 'out', 'blocked' packets in], IPv4 + IPv6;
     * read directly: OPNsense's RRD takes a re-created interface for a 32-bit wrap and adds ~4 GB
     */
    public static function parsePfInterfaces(string $out): array
    {
        $res = [];
        $dev = null;
        foreach (explode("\n", $out) as $line) {
            if ($line !== '' && !ctype_space($line[0])) {
                $dev = trim($line);
                $res[$dev] = ['cleared' => '', 'bytes' => 0, 'in' => 0, 'out' => 0, 'blocked' => 0];
            } elseif ($dev !== null && preg_match('/^\s+Cleared:\s+(.*)$/', $line, $m)) {
                $res[$dev]['cleared'] = trim($m[1]);
            } elseif ($dev !== null && preg_match('/^\s+(In|Out)[46]\/Pass:\s+\[.*Bytes:\s+(\d+)/', $line, $m)) {
                $res[$dev]['bytes'] += (int)$m[2];
                $res[$dev][strtolower($m[1])] += (int)$m[2];
            } elseif ($dev !== null && preg_match('/^\s+In[46]\/Block:\s+\[\s*Packets:\s+(\d+)/', $line, $m)) {
                $res[$dev]['blocked'] += (int)$m[1];
            }
        }
        return $res;
    }

    /**
     * $state = ifname => dayCounter state + 'dev', 'cleared'; a new device or "Cleared" time is a
     * re-created interface: counted from 0 again, never as a wrap
     */
    public static function interfacesToday(array $state, array $counters, array $ifaces, int $dayStart, string $field = 'bytes'): array
    {
        $out = [];
        foreach ($ifaces as $if => $dev) {
            if (!isset($counters[$dev])) {
                continue;
            }
            $c = $counters[$dev];
            $s = $state[$if] ?? [];
            if (($s['dev'] ?? null) !== $dev || ($s['cleared'] ?? null) !== $c['cleared']) {
                // re-created (or first seen): what it counted since then is today's, if the day matches
                $s = isset($s['day']) && (int)$s['day'] === $dayStart && isset($s['dev'])
                    ? ['day' => $dayStart, 'today' => (int)$s['today'], 'last' => 0] : [];
            }
            $out[$if] = self::dayCounter($s, $c[$field], $dayStart) + ['dev' => $dev, 'cleared' => $c['cleared']];
        }
        return $out;
    }

    /**
     * a counter that restarts at 0 with its service (Unbound's total.num.queries), counted per day;
     * $state = ['day' => midnight, 'today' => counted so far, 'last' => last reading]; 'today' is the answer
     */
    public static function dayCounter(array $state, int $reading, int $dayStart): array
    {
        $last = isset($state['last']) ? (int)$state['last'] : null;
        $today = (int)($state['today'] ?? 0);
        if ((int)($state['day'] ?? 0) !== $dayStart) {
            // a new day: start counting from this reading (the first reading of a day counts nothing)
            return ['day' => $dayStart, 'today' => 0, 'last' => $reading];
        }
        if ($last === null) {
            return ['day' => $dayStart, 'today' => 0, 'last' => $reading];
        }
        $today += $reading >= $last ? $reading - $last : $reading; // restarted: everything since the restart
        return ['day' => $dayStart, 'today' => $today, 'last' => $reading];
    }

    /**
     * share of the time the internet answered, from the gateway monitor's loss column (percent):
     * a step with 100 % loss is "down". null when nothing was measured
     */
    public static function upShare(array $fetch, string $lossName = 'loss'): ?float
    {
        $cols = self::columns($fetch, [$lossName]);
        if ($cols === []) {
            return null;
        }
        $known = 0;
        $up = 0;
        foreach ($fetch['rows'] as [, $vals]) {
            $v = $vals[$cols[0]];
            if ($v === null) {
                continue;
            }
            $known++;
            if ($v < 100) {
                $up++;
            }
        }
        return $known === 0 ? null : round(100 * $up / $known, 2);
    }

    /** CPU percent from OPNsense's processor RRD (user + nice + system + interrupt) */
    public const CPU_COLUMNS = ['user', 'nice', 'system', 'interrupt'];

    /** CPU above this for the last hour: "CPU stays high — try a lower level" */
    public const CPU_HIGH = 85.0;

    /** Suricata EVE alerts of one day (Y-m-d): [blocked, only seen] */
    public static function alertCounts(iterable $lines, string $date): array
    {
        [$blocked, $seen] = [0, 0];
        $prefix = '"timestamp":"' . $date;
        foreach ($lines as $line) {
            if (str_contains($line, '"event_type":"alert"') && str_contains($line, $prefix)) {
                if (str_contains($line, '"action":"blocked"')) {
                    $blocked++;
                } elseif (str_contains($line, '"action":"allowed"')) {
                    $seen++;
                }
            }
        }
        return [$blocked, $seen];
    }

    /** true when every known 5-minute value of the last hour is above CPU_HIGH */
    public static function cpuStaysHigh(array $points, int $now): bool
    {
        $recent = array_values(array_filter($points, fn($p) => $p[0] > $now - 3600 && $p[1] !== null));
        if (count($recent) < 6) {
            return false;
        }
        foreach ($recent as [, $v]) {
            if ($v < self::CPU_HIGH) {
                return false;
            }
        }
        return true;
    }

    /** fewer points for a small chart: the average of each group of $n */
    public static function thin(array $points, int $max): array
    {
        if (count($points) <= $max || $max < 2) {
            return $points;
        }
        $n = (int)ceil(count($points) / $max);
        $out = [];
        foreach (array_chunk($points, $n) as $chunk) {
            $vals = array_values(array_filter(array_map(fn($p) => $p[1] ?? null, $chunk), fn($v) => $v !== null));
            $t = $chunk[count($chunk) - 1][0];
            if (count($chunk[0]) > 2) {
                // several columns: average each
                $row = [$t];
                for ($i = 1; $i < count($chunk[0]); $i++) {
                    $col = array_values(array_filter(array_map(fn($p) => $p[$i] ?? null, $chunk), fn($v) => $v !== null));
                    $row[] = $col === [] ? null : round(array_sum($col) / count($col), 3);
                }
                $out[] = $row;
            } else {
                $out[] = [$t, $vals === [] ? null : round(array_sum($vals) / count($vals), 3)];
            }
        }
        return $out;
    }
}
