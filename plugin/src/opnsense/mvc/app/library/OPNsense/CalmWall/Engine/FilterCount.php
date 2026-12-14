<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/** the real number of names per DNS filter policy, counted in the list file Unbound loads */
final class FilterCount
{
    /**
     * CalmWall's filter policies from the file's config part and `uniq -c` lines ("  123 <uuid>");
     * null when the file does not look as expected (then no number is shown, never a wrong one)
     */
    public static function policies(string $counts, ?array $config): ?array
    {
        if (!is_array($config)) {
            return null;
        }
        $n = [];
        foreach (preg_split('/\n/', trim($counts), -1, PREG_SPLIT_NO_EMPTY) as $line) {
            if (preg_match('/^\s*(\d+)\s+([0-9a-f-]{36})$/', $line, $m)) {
                $n[$m[2]] = (int)$m[1];
            }
        }
        $out = [];
        foreach ($config as $uuid => $p) {
            if (is_array($p) && str_starts_with((string)($p['description'] ?? ''), Names::MARKER . ' DNS filter: ')) {
                $out[$uuid] = ['count' => $n[$uuid] ?? 0, 'nets' => array_values(array_map('strval', (array)($p['source_nets'] ?? [])))];
            }
        }
        // filter policies without a single name: the names part is not the one counted here
        return array_sum(array_column($out, 'count')) > 0 ? $out : null;
    }

    /** a subnet that uses the router-wide level as it is (not Kids, which adds lists); null when none does */
    public static function routerWideSubnet(array $sources, array $settings, array $networks): ?string
    {
        foreach ($sources as $id => $src) {
            $own = $id === 'lan' ? !empty($settings['lan_dns_own'])
                : !empty($networks[$id]['dns_own']) || ($networks[$id]['template'] ?? '') === 'kids';
            if (!$own && ($src['net']['dns_filter'] ?? 'off') !== 'off') {
                return (string)$src['subnet'];
            }
        }
        return null;
    }

    /** the policy that holds this network: one of its source nets is the subnet or lies inside it */
    public static function forSubnet(array $policies, string $subnet): ?array
    {
        $want = Ip4::parseCidr($subnet);
        if ($want === null) {
            return null;
        }
        foreach ($policies as $p) {
            foreach ($p['nets'] as $net) {
                $c = Ip4::parseCidr($net);
                if ($c !== null && $c[1] >= $want[1] && Ip4::contains($want[0], $want[1], $c[0])) {
                    return $p;
                }
            }
        }
        return null;
    }

    /**
     * the line under the level in use: "330,259 names · 12 Dec 2026", or what keeps the number back,
     * and whether it is still on its way (the page asks again); null when there is nothing to say
     */
    public static function line(string $listsState, ?array $cache, string $key, string $subnet, ?string $want, int $built, string $with = ''): array
    {
        $loading = [Text::t('Loading the list…'), true];
        if (in_array($listsState, ['first', 'loading'], true)) {
            return $loading;
        }
        if ($listsState === 'stuck') {
            return [Text::t('The new list is not loaded yet. Health shows why.'), false];
        }
        if ($listsState !== 'ok') {
            return [null, false];
        }
        if ($cache === null || ($cache['key'] ?? '') !== $key) {
            return [Text::t('Counting…'), true];
        }
        if (!is_array($cache['policies'] ?? null)) {
            return [null, false];
        }
        $p = self::forSubnet($cache['policies'], $subnet);
        if ($p === null) {
            return $want === null ? [null, false] : $loading;
        }
        // the file on disk was built from other settings: its number is not this level's
        if (($p['from'] ?? null) !== $want) {
            return $loading;
        }
        $names = number_format($p['count']);
        $date = Text::date($built);
        return [match ($with) {
            'kids' => Text::t('%s names (with the Kids lists) · %s', $names, $date),
            'exceptions' => Text::t("%s names (with this network's exceptions) · %s", $names, $date),
            default => Text::t('%s names · %s', $names, $date),
        }, false];
    }
}
