<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * open connections that a tightening must end: pf keeps a connection that was allowed when it
 * started, so a new block alone does not stop a running stream or tunnel; pure: no I/O
 */
final class States
{
    /**
     * 'labels': uuids of pass rules whose connections end (a connection keeps the rule that let it in);
     * 'lan': destinations whose LAN connections end one by one, as the LAN has no own rule;
     * 'pairs': [interface, destination] whose connections end one by one (alias entries have no own label)
     */
    public static function closed(array $actions, array $old, array $managed, array $oldAliases = []): array
    {
        [$lan, $pairs, $replaced] = self::entries($actions, $old, $managed, $oldAliases);
        $blocks = fn(?array $f) => $f !== null && ($f['action'] ?? '') === 'block' && ($f['enabled'] ?? '1') === '1';
        // a network's pass rules of these kinds, as they were
        $passes = function (string $net, array $kinds) use ($managed, $old): array {
            $refs = array_map(fn($k) => (string)($managed["$net:$k"]['ref'] ?? ''), $kinds);
            return array_filter($refs, fn($r) => ($old[$r]['action'] ?? '') === 'pass');
        };
        $labels = [];
        foreach ($actions as $a) {
            if (!in_array($a['op'], ['fw.rule_add', 'fw.rule_set', 'fw.rule_del'], true)) {
                continue;
            }
            $key = (string)($a['key'] ?? '');
            $new = $a['op'] === 'fw.rule_del' ? null : $a['fields'];
            $was = $a['op'] === 'fw.rule_add' ? null : ($old[$a['uuid'] ?? ''] ?? null);
            $newly = $blocks($new) && !$blocks($was);
            if ($newly && preg_match('/^(.+):(stop|pause|internet)$/', $key, $m) === 1) {
                if ($m[1] === 'lan') {
                    $lan[] = 'internet';
                } else {
                    $labels = array_merge($labels, $passes($m[1], ['internet', 'scan']));
                }
            } elseif (str_starts_with($key, 'exc:') && $was !== null && !self::keeps($was, $new)
                && !($new === null && in_array(self::entry((string)$was['destination_net']), $replaced[$was['interface']] ?? [], true))) {
                // the LAN reaches the router through OPNsense's own rule, so a LAN exception's label
                // may also hold connections to the router's address in the target network
                if ($was['interface'] === Rules::LAN_GROUP) {
                    $lan[] = $was['destination_net'];
                } else {
                    $labels[] = (string)$a['uuid'];
                }
            }
        }
        return ['labels' => array_values(array_unique($labels)), 'lan' => array_values(array_unique($lan)),
            'pairs' => array_values(array_unique($pairs, SORT_REGULAR))];
    }

    /**
     * what the closed and access aliases newly block, per source interface; an entry that was blocked
     * before (by the old alias or a block rule on the same interface) ends nothing, so the upgrade ends nothing
     */
    private static function entries(array $actions, array $old, array $managed, array $oldAliases): array
    {
        $split = fn(string $c) => array_values(array_filter(array_map(fn($e) => self::entry(trim($e)), explode("\n", $c)),
            fn($e) => $e !== '' && !str_starts_with($e, '@net:')));
        $ifaceOf = function (string $src) use ($actions, $managed, $old): string {
            if ($src === 'lan') {
                return Rules::LAN_GROUP;
            }
            foreach ($actions as $a) {
                if (in_array($a['op'], ['fw.rule_add', 'fw.rule_set'], true) && in_array($a['key'] ?? '', ["$src:closed", "$src:access"], true)) {
                    return (string)$a['fields']['interface'];
                }
            }
            return (string)($old[$managed["$src:closed"]['ref'] ?? '']['interface'] ?? '');
        };
        $managedRefs = array_flip(array_column($managed, 'ref'));
        $lan = [];
        $pairs = [];
        $replaced = [];
        foreach ($actions as $a) {
            if (!in_array($a['op'], ['fw.alias_add', 'fw.alias_set'], true)
                || preg_match('/^alias:(closed|access):(.+)$/', (string)($a['key'] ?? ''), $m) !== 1) {
                continue;
            }
            $iface = $ifaceOf($m[2]);
            if ($iface === '' || str_starts_with($iface, '@net:')) {
                continue; // a network still to be made has no connections
            }
            $new = $split((string)$a['fields']['content']);
            $was = $a['op'] === 'fw.alias_set' ? $split((string)($oldAliases[$a['uuid'] ?? '']['content'] ?? '')) : [];
            if ($m[1] === 'access') {
                $replaced[$iface] = $new;
                $gone = array_diff($was, $new);
            } else {
                foreach ($old as $ref => $r) {
                    if (isset($managedRefs[$ref]) && ($r['action'] ?? '') === 'block' && ($r['interface'] ?? '') === $iface
                        && ($r['destination_not'] ?? '0') !== '1') {
                        $was[] = self::entry((string)$r['destination_net']);
                    }
                }
                $gone = in_array('private', $was, true) ? [] : array_diff($new, $was);
            }
            foreach ($gone as $to) {
                if ($iface === Rules::LAN_GROUP) {
                    $lan[] = $to;
                } else {
                    $pairs[] = [$iface, $to];
                }
            }
        }
        return [$lan, $pairs, $replaced];
    }

    /** an alias entry or rule destination as States ends it: an interface key, an address or "private" */
    private static function entry(string $e): string
    {
        return match (true) {
            $e === Rules::ALIAS_PRIVATE => 'private',
            preg_match('/^__(.+)_network$/', $e, $m) === 1 => $m[1],
            default => $e,
        };
    }

    /** what `pfctl -k` reports: how many connections it ended, null when it failed */
    public static function killed(int $rc, array $out): ?int
    {
        if ($rc !== 0) {
            return null;
        }
        return preg_match('/killed (\d+) states/', implode(' ', $out), $m) === 1 ? (int)$m[1] : 0;
    }

    public static function notEndedLine(): string
    {
        return Text::t('Rules applied; some open connections could not be ended. They end when the devices reconnect.');
    }

    /** an apply or stop whose rules were applied but whose open connections did not all end is never "ok" */
    public static function notEnded(array $result): array
    {
        if (($result['status'] ?? '') === 'ok') {
            $result['status'] = 'partial';
            $result['message'] = self::notEndedLine();
        }
        $result['not_ended'] = true;
        return $result;
    }

    /** an exception changed so that everything it allowed is still allowed */
    private static function keeps(array $was, ?array $new): bool
    {
        if ($new === null || ($new['enabled'] ?? '1') !== '1') {
            return false;
        }
        foreach (['interface', 'source_net', 'destination_net'] as $f) {
            if ($was[$f] !== $new[$f]) {
                return false;
            }
        }
        return ($new['protocol'] === 'any' && $new['destination_port'] === '')
            || ($was['protocol'] === $new['protocol'] && $was['destination_port'] === $new['destination_port']);
    }

    /**
     * the pf state keys ("tcp 203.0.113.5:443 <- 10.42.20.30:51234") of the open connections from
     * $sources to $destinations, never one to the router's own addresses
     */
    public static function keys(array $lines, array $sources, array $destinations, array $router): array
    {
        $in = function (string $ip, array $cidrs): bool {
            $a = [inet_pton($ip), strlen(inet_pton($ip)) * 8];
            foreach ($cidrs as $c) {
                if (($p = self::parse($c)) !== null && strlen($p[0]) === strlen($a[0]) && self::within($a, $p)) {
                    return true;
                }
            }
            return false;
        };
        $router = array_map(fn($ip) => @inet_pton($ip), $router);
        $keys = [];
        foreach ($lines as $line) {
            // "all tcp 203.0.113.5:443 <- 10.42.20.30:51234   ESTABLISHED:ESTABLISHED"; IPv6 "2001:db8::1[443]"
            if (preg_match('/^\S+\s+(\S+)\s+(\S+)\s+<-\s+(\S+)/', $line, $m) !== 1
                || ($to = self::host($m[2])) === null || ($from = self::host($m[3])) === null) {
                continue;
            }
            if ($in($from, $sources) && $in($to, $destinations) && !in_array(inet_pton($to), $router, true)) {
                $keys["$m[1] $m[2] <- $m[3]"] = true;
            }
        }
        return array_keys($keys);
    }

    /** everything outside the private ranges, as the stop, pause and offline rules block it */
    public static function internet(): array
    {
        $v6 = fn($c) => str_contains($c, ':');
        return array_merge(self::minus('0.0.0.0/0', array_filter(Rules::PRIVATE_NETS, fn($c) => !$v6($c))),
            self::minus('::/0', array_filter(Rules::PRIVATE_NETS, $v6)));
    }

    /** $cidr without $out, as the fewest CIDRs */
    private static function minus(string $cidr, array $out): array
    {
        [$base, $bits] = self::parse($cidr) ?? [null, 0];
        if ($base === null) {
            return [];
        }
        $inside = [];
        foreach ($out as $o) {
            $p = self::parse($o);
            if ($p === null || strlen($p[0]) !== strlen($base)) {
                continue;
            }
            if (self::within([$base, $bits], $p)) {
                return [];
            }
            if (self::within($p, [$base, $bits])) {
                $inside[] = $o;
            }
        }
        if ($inside === []) {
            return [self::format($base, $bits)];
        }
        $high = $base;
        $high[intdiv($bits, 8)] = chr(ord($high[intdiv($bits, 8)]) | (0x80 >> ($bits % 8)));
        return array_merge(self::minus(self::format($base, $bits + 1), $inside),
            self::minus(self::format($high, $bits + 1), $inside));
    }

    /** "10.0.0.1:443" or "2001:db8::1[443]" -> the address, null when it is none */
    private static function host(string $endpoint): ?string
    {
        $ip = str_contains($endpoint, '[') ? strstr($endpoint, '[', true) : preg_replace('/:\d+$/', '', $endpoint);
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    /** "10.42.20.0/24" -> [packed network address, prefix bits], null when it is none */
    private static function parse(string $cidr): ?array
    {
        [$net, $bits] = array_pad(explode('/', $cidr), 2, null);
        $base = @inet_pton((string)$net);
        if ($base === false) {
            return null;
        }
        $bits = $bits === null ? strlen($base) * 8 : (int)$bits;
        return [self::mask($base, $bits), $bits];
    }

    private static function within(array $inner, array $outer): bool
    {
        return $inner[1] >= $outer[1] && self::mask($inner[0], $outer[1]) === $outer[0];
    }

    private static function mask(string $addr, int $bits): string
    {
        $out = '';
        for ($i = 0; $i < strlen($addr); $i++) {
            $keep = max(0, min(8, $bits - 8 * $i));
            $out .= chr(ord($addr[$i]) & ((0xff << (8 - $keep)) & 0xff));
        }
        return $out;
    }

    private static function format(string $addr, int $bits): string
    {
        return inet_ntop(self::mask($addr, $bits)) . '/' . $bits;
    }
}
