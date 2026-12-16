<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * the Firewall page's access map, built from the same settings as the rules (one source of truth);
 * colours show safety: each cell is compared with what the network's type intends
 */
final class AccessMap
{
    private const OPEN = ['blocked' => 0, 'partial' => 1, 'allowed' => 2, 'self' => -1];

    public static function build(array $settings, array $networks): array
    {
        $map = self::grid($settings, $networks);
        $intended = [];
        foreach ($networks as $id => $n) {
            $intended[$id] = array_merge($n, Templates::reference($n), ['paused' => false]);
        }
        $ref = self::grid(['emergency_stop' => false, 'exceptions' => []], $intended);
        $refCells = [];
        foreach ($ref['rows'] as $row) {
            $refCells[$row['id']] = $row['cells'];
        }
        $typeName = fn(string $id) => $id === 'lan' ? '' : Templates::name((string)($networks[$id]['template'] ?? ''));
        foreach ($map['rows'] as &$row) {
            foreach ($row['cells'] as $col => &$cell) {
                $want = $refCells[$row['id']][$col] ?? $cell;
                $note = '';
                if ($cell['state'] === 'self') {
                    $safety = 'self';
                } elseif (in_array($cell['text'], [Text::t('Emergency stop'), Text::t('Paused')], true) && $col === 'internet') {
                    $safety = 'paused';
                } elseif (!empty(array_filter($cell['keys'], fn($k) => str_starts_with($k, 'exc:')))) {
                    $safety = 'exception';
                } elseif (self::OPEN[$cell['state']] > self::OPEN[$want['state']]) {
                    $safety = 'less_safe';
                    // whose setting made it more open: the source's, else the target's
                    $who = $row['id'];
                    $src = $networks[$row['id']] ?? null;
                    if ($src === null || Templates::lessSafe($src) === [] && ($src['access_level'] ?? '') === ($intended[$row['id']]['access_level'] ?? '')) {
                        $who = isset($networks[$col]) ? $col : $row['id'];
                    }
                    $type = $typeName($who);
                    $note = $type !== '' ? Text::t('Less safe than %s', $type) : Text::t('Less safe than its type');
                } else {
                    $safety = 'intended';
                }
                $cell['safety'] = $safety;
                $cell['note'] = $note;
            }
            unset($cell);
        }
        unset($row);
        return $map;
    }

    /** more names than this: a count ("4 of 6 networks") */
    private const NAMES = 3;

    /** Emergency stop and pause are left out: they have their own banners */
    public static function lanSummary(array $settings, array $networks): string
    {
        $calm = array_map(fn($n) => array_merge($n, ['paused' => false]), $networks);
        $map = self::grid(['emergency_stop' => false] + $settings, $calm);
        $rows = array_column($map['rows'], null, 'id');
        $ids = array_values(array_filter(array_keys($rows), fn($id) => $id !== 'lan'));
        if ($ids === []) {
            return Text::t('Internet; no other networks yet');
        }
        $names = fn(array $list) => count($list) > self::NAMES
            ? Text::t('%d of %d networks', count($list), count($ids))
            : implode(', ', array_map(fn($id) => $rows[$id]['name'], $list));
        $closed = array_values(array_filter($ids, fn($id) => $rows['lan']['cells'][$id]['state'] !== 'allowed'));
        $reach = match (true) {
            $closed === [] => Text::t('Internet and all networks'),
            count($closed) === count($ids) => Text::t('Internet only'),
            default => Text::t('Internet and all networks except %s', $names($closed)),
        };
        $from = fn(string $state) => array_values(array_filter($ids, fn($id) => $rows[$id]['cells']['lan']['state'] === $state));
        [$all, $some] = [$from('allowed'), $from('partial')];
        $by = match (true) {
            count($all) === count($ids) => Text::t('reachable from all networks'),
            $all === [] && $some === [] => Text::t('not reachable from other networks'),
            $some === [] => Text::t('reachable from %s', $names($all)),
            $all === [] => Text::t('reachable from %s for some services', $names($some)),
            default => Text::t('reachable from %s, and from %s for some services', $names($all), $names($some)),
        };
        return $reach . '; ' . $by;
    }

    private static function grid(array $settings, array $networks): array
    {
        $live = array_filter($networks, fn($n) => ($n['state'] ?? '') !== 'deleting');
        $stop = !empty($settings['emergency_stop']);
        $ids = array_keys($live);
        // the same order for rows and columns keeps the "Inside" diagonal straight
        $sources = array_merge(['lan'], $ids);
        $name = fn(string $id) => $id === 'lan' ? 'LAN' : (string)$live[$id]['name'];
        $trusted = fn(string $id) => $id === 'lan' || ($live[$id]['access_level'] ?? '') === 'trusted';
        $exceptions = array_filter($settings['exceptions'] ?? [], fn($e) => !empty($e['enabled']));

        $rows = [];
        foreach ($sources as $s) {
            $net = $live[$s] ?? [];
            $cells = [];

            if ($stop) {
                $cells['internet'] = self::cell('blocked', Text::t('Emergency stop'), [$s === 'lan' ? 'lan:stop' : "$s:stop"]) + ['why' => 'stop'];
            } elseif (!empty($net['paused'])) {
                $cells['internet'] = self::cell('blocked', Text::t('Paused'), ["$s:pause"]) + ['why' => 'pause'];
            } elseif (($net['access_level'] ?? '') === 'offline') {
                $cells['internet'] = self::cell('blocked', '', ["$s:internet"]) + ['why' => 'level'];
            } else {
                $cells['internet'] = self::cell('allowed', '', $s === 'lan' ? [] : ["$s:internet"]) + ['why' => 'allowed'];
            }

            if ($s !== 'lan' && !empty($net['block_admin'])) {
                $cells['router'] = self::cell('partial', empty($net['block_ping']) ? Text::t('DHCP, DNS, time, ping') : Text::t('DHCP, DNS, time'),
                    ["$s:dns", "$s:ntp", "$s:ping", "$s:admin"]);
            } else {
                $cells['router'] = self::cell('allowed', '', $s === 'lan' ? [] : ["$s:admin"]);
            }

            foreach ($sources as $t) {
                if ($t === $s) {
                    $cells[$t] = self::cell('self', Text::t('Devices inside one network talk directly; the router cannot block that.'), []);
                    continue;
                }
                $keys = [];
                $blocked = false;
                // the source's "closed" rule and alias block it (Rules::desired)
                if ($s !== 'lan' && !empty($net['block_to_other'])) {
                    $blocked = true;
                } elseif ($t !== 'lan') {
                    $target = $live[$t];
                    $blocked = $trusted($s) ? !empty($target['block_from_trusted']) : !empty($target['block_from_other']);
                }
                if ($blocked) {
                    array_push($keys, "$s:closed", "alias:closed:$s");
                }
                $allowedBy = [];
                $whole = false;
                foreach ($exceptions as $id => $e) {
                    if ($e['from_network'] === $s && $e['to_network'] === $t) {
                        $keys[] = "exc:$id";
                        if ($e['service'] === 'all' && $e['from_device'] === '') {
                            array_push($keys, "$s:access", "alias:access:$s");
                        }
                        $what = Services::shortName((string)$e['service'], $e);
                        if ((string)$e['to_device'] !== '') {
                            $what = Text::t('%s to %s', $what, $e['to_device']);
                        }
                        if ((string)$e['from_device'] !== '') {
                            $what = Text::t('%s from %s', $what, $e['from_device']);
                        }
                        $allowedBy[] = $what;
                        $whole = $whole || ($e['service'] === 'all' && $e['to_device'] === '' && $e['from_device'] === '');
                    }
                }
                if (!$blocked || $whole) {
                    $cells[$t] = self::cell('allowed', '', $keys);
                } elseif (!empty($allowedBy)) {
                    $cells[$t] = self::cell('partial', Text::t('%s only', implode(', ', $allowedBy)), $keys);
                } else {
                    $cells[$t] = self::cell('blocked', '', $keys);
                }
            }
            $rows[] = ['id' => $s, 'name' => $name($s), 'cells' => $cells];
        }
        $columns = array_merge([['id' => 'internet', 'name' => Text::t('Internet')], ['id' => 'router', 'name' => Text::t('Router')]],
            array_map(fn($id) => ['id' => $id, 'name' => $name($id)], $sources));
        return ['columns' => $columns, 'rows' => $rows];
    }

    private static function cell(string $state, string $text, array $keys): array
    {
        return ['state' => $state, 'text' => $text, 'keys' => $keys];
    }
}
