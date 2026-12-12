<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * What Repair sets back on a network changed in OPNsense, in words, so the person sees each
 * field and its value first.
 */
final class NetworkDrift
{
    /** @return array{parts:list<string>,complete:bool} complete: every action could be named */
    public static function what(array $actions): array
    {
        $parts = [];
        $complete = true;
        foreach ($actions as $a) {
            $op = (string)($a['op'] ?? '');
            if (preg_match('/\.(apply|configure)$/', $op)) {
                continue;
            }
            $words = match ($op) {
                'vlan.add' => [Text::t('a VLAN device with tag %d', (int)($a['tag'] ?? 0))],
                'vlan.set' => [Text::t('the description of its VLAN')],
                'vlan.del' => [Text::t('its old VLAN device removed')],
                'if.add' => [Text::t('an interface of its own with the address %s', (string)($a['ipaddr'] ?? ''))],
                'if.set' => self::fields($a['fields'] ?? [], [
                    'if' => fn() => Text::t('its interface on its own VLAN device'),
                    'ipaddr' => fn($v) => Text::t('the address %s', $v),
                    'type4' => fn() => null,
                    'enable' => fn() => Text::t('its interface turned on'),
                    'descr' => fn($v) => Text::t('the interface name %s', $v),
                ]),
                'group.add_member' => [Text::t('its place in the group of CalmWall networks')],
                'dhcp.listen_add' => [Text::t('DHCP answering on its interface')],
                'dhcp.listen_del' => [Text::t('DHCP no longer answering on its interface')],
                'dhcp.range_add' => [Text::t('its DHCP range %s – %s', (string)($a['start'] ?? ''), (string)($a['end'] ?? ''))],
                'dhcp.range_set' => self::fields($a['fields'] ?? [], [
                    'start' => fn($v) => Text::t('the start of its DHCP range: %s', $v),
                    'end' => fn($v) => Text::t('the end of its DHCP range: %s', $v),
                    'lease' => fn($v) => Text::t('the DHCP lease time: %s seconds', $v),
                    'domain' => fn($v) => $v === '' ? Text::t('no DHCP search domain') : Text::t('the DHCP search domain: %s', $v),
                    'description' => fn() => Text::t('the description of its DHCP range'),
                    'interface' => fn() => Text::t('its DHCP range on its own interface'),
                ]),
                'dhcp.range_del' => [Text::t('its DHCP range removed (DHCP is off in CalmWall)')],
                'dhcp.option_add', 'dhcp.option_set', 'dhcp.option_del' => [Text::t('the DNS servers that DHCP hands out')],
                default => null,
            };
            if ($words === null || in_array(null, $words, true)) {
                $complete = false;
            }
            foreach ($words ?? [] as $w) {
                if ($w !== null && !in_array($w, $parts, true)) {
                    $parts[] = $w;
                }
            }
        }
        return ['parts' => $parts, 'complete' => $complete && $parts !== []];
    }

    /** a field without words makes the list incomplete; type4 needs none */
    private static function fields(array $fields, array $words): array
    {
        $out = [];
        foreach ($fields as $field => $value) {
            if (!isset($words[$field])) {
                $out[] = null;
                continue;
            }
            $w = $words[$field]((string)$value);
            if ($w !== null) {
                $out[] = $w;
            }
        }
        return $out;
    }
}
