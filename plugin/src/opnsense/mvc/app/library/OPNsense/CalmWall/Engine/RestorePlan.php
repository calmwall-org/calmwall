<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * restoring a backup; pure: inputs come from config.xml and the backup copy (Adapter\ConfigReader);
 * interfaces are torn down before the copy is loaded, while the current config still knows them
 */
final class RestorePlan
{
    private const IF_FIELDS = ['if', 'ipaddr', 'subnet', 'enable'];

    /** network fields people know, in the order they are listed */
    private const NET_FIELDS = [
        'name' => 'name', 'template' => 'type', 'access_level' => 'access level', 'tag' => 'VLAN tag',
        'subnet' => 'addresses', 'gateway' => 'addresses', 'dhcp_enabled' => 'DHCP', 'dhcp_start' => 'DHCP',
        'dhcp_end' => 'DHCP', 'dhcp_lease' => 'DHCP', 'search_domain' => 'DNS',
        'ipv6_mode' => 'IPv6',
    ];

    /** settings that are not part of history: protective switches */
    public const KEEP_SETTINGS = ['emergency_stop', 'emergency_since'];
    public const KEEP_NETWORK = ['paused', 'paused_since'];

    /** a rollback keeps Active Protection's Off and warnings-only marks made since its backup: not part of the change */
    /** OPNsense's list of VLAN devices to remove, without the lines one restore added (once each) */
    public static function withoutLines(string $list, array $lines): string
    {
        $kept = array_values(array_filter(explode("\n", $list), fn($l) => $l !== ''));
        foreach ($lines as $line) {
            $i = array_search((string)$line, $kept, true);
            if ($i !== false) {
                array_splice($kept, $i, 1);
            }
        }
        return $kept === [] ? '' : implode("\n", $kept) . "\n";
    }

    public static function marksSince(array $marks, int $since): array
    {
        $out = [];
        foreach (array_intersect_key($marks, array_flip(['ids_enabled', 'ids_fallback'])) as $k => $m) {
            if (is_array($m) && (int)($m['at'] ?? 0) >= $since) {
                $out[$k] = (string)($m['value'] ?? '');
            }
        }
        return $out;
    }

    /** the restore changes Active Protection's settings: Suricata has to follow */
    public static function idsChanged(array $current, array $backup): bool
    {
        foreach (IdsJob::FIELDS as $k) {
            if ((string)($current[$k] ?? '') !== (string)($backup[$k] ?? '')) {
                return true;
            }
        }
        return false;
    }

    public static function interfaces(array $current, array $backup): array
    {
        $cur = $current['interfaces'] ?? [];
        $old = $backup['interfaces'] ?? [];
        $reset = [];
        $configure = [];
        foreach ($cur as $key => $if) {
            if (!isset($old[$key])) {
                $reset[] = (string)$key;
            } elseif (self::pick($if, self::IF_FIELDS) !== self::pick($old[$key], self::IF_FIELDS)) {
                $reset[] = (string)$key;
                $configure[] = (string)$key;
            }
        }
        foreach ($old as $key => $if) {
            if (!isset($cur[$key])) {
                $configure[] = (string)$key;
            }
        }
        $removed = array_values(array_map('strval', array_diff(array_keys($current['vlans'] ?? []), array_keys($backup['vlans'] ?? []))));
        return ['reset' => $reset, 'configure' => $configure, 'vlans_removed' => $removed];
    }

    public static function describe(array $current, array $backup): array
    {
        $cur = $current['calmwall']['networks'] ?? [];
        $old = $backup['calmwall']['networks'] ?? [];
        $steps = [];
        foreach ($old as $uuid => $net) {
            if (!isset($cur[$uuid])) {
                $steps[] = Text::t('Network "%s" comes back (VLAN %s, %s)', $net['name'] ?? '?', $net['tag'] ?? '?', $net['subnet'] ?? '?');
            }
        }
        foreach ($cur as $uuid => $net) {
            if (!isset($old[$uuid])) {
                $steps[] = Text::t('Network "%s" is removed again', $net['name'] ?? '?');
                continue;
            }
            $what = [];
            foreach (self::NET_FIELDS as $field => $label) {
                if ((string)($net[$field] ?? '') !== (string)($old[$uuid][$field] ?? '')) {
                    $what[$label] = Text::t($label);
                }
            }
            foreach (Templates::TOGGLES as $toggle) {
                if ((string)($net[$toggle] ?? '') !== (string)($old[$uuid][$toggle] ?? '')) {
                    $what[$toggle] = Health::toggleLabel($toggle);
                }
            }
            if (!empty($what)) {
                $steps[] = (($old[$uuid]['name'] ?? '') !== ($net['name'] ?? '')
                    ? Text::t('Network "%s" gets its earlier name "%s" and settings back: %s', $net['name'] ?? '?', $old[$uuid]['name'] ?? '?', implode(', ', $what))
                    : Text::t('Network "%s" gets its earlier settings back: %s', $net['name'] ?? '?', implode(', ', $what)));
            }
        }
        $curEx = $current['calmwall']['exceptions'] ?? [];
        $oldEx = $backup['calmwall']['exceptions'] ?? [];
        foreach ($curEx as $id => $e) {
            if (!isset($oldEx[$id])) {
                $steps[] = Text::t('Exception %s is removed', self::exceptionText($e, $cur + $old));
            }
        }
        foreach ($oldEx as $id => $e) {
            if (!isset($curEx[$id])) {
                $steps[] = Text::t('Exception %s comes back', self::exceptionText($e, $old + $cur));
            }
        }
        $s1 = array_diff_key($current['calmwall']['settings'] ?? [], array_flip(self::KEEP_SETTINGS));
        $s2 = array_diff_key($backup['calmwall']['settings'] ?? [], array_flip(self::KEEP_SETTINGS));
        if ($s1 != $s2) {
            $steps[] = Text::t('Other CalmWall settings go back');
        }
        return $steps;
    }

    private static function exceptionText(array $e, array $networks): string
    {
        $name = fn(string $ref) => $ref === 'lan' ? 'LAN' : ($networks[$ref]['name'] ?? '?');
        $from = ($e['from_device'] ?? '') !== '' ? $e['from_device'] : $name((string)($e['from_network'] ?? ''));
        $to = ($e['to_device'] ?? '') !== '' ? $e['to_device'] : $name((string)($e['to_network'] ?? ''));
        $service = ($e['service'] ?? '') === 'custom' ? (string)($e['ports'] ?? '') : Services::shortName((string)($e['service'] ?? ''));
        return Text::t('"%s → %s: %s"', $from, $to, $service);
    }

    private static function pick(array $a, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = (string)($a[$k] ?? '');
        }
        return $out;
    }
}
