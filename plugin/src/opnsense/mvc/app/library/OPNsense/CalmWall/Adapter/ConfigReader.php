<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

/** the parts of a config.xml (current or a backup) that RestorePlan needs; never loads the copy */
class ConfigReader
{
    public static function file(string $path): ?array
    {
        $xml = is_readable($path) ? @simplexml_load_file($path) : false;
        return $xml === false ? null : self::xml($xml);
    }

    public static function string(string $content): ?array
    {
        $xml = @simplexml_load_string($content);
        return $xml === false ? null : self::xml($xml);
    }

    private static function xml(\SimpleXMLElement $xml): ?array
    {
        if ($xml->getName() !== 'opnsense') {
            return null;
        }
        $out = ['interfaces' => [], 'vlans' => [], 'calmwall' => ['settings' => [], 'networks' => [], 'exceptions' => []],
            'calmwall_version' => null];
        foreach ($xml->interfaces->children() ?? [] as $key => $node) {
            $out['interfaces'][$key] = ['if' => (string)$node->if, 'ipaddr' => (string)$node->ipaddr,
                'subnet' => (string)$node->subnet, 'enable' => (string)$node->enable, 'descr' => (string)$node->descr];
        }
        foreach ($xml->vlans->vlan ?? [] as $vlan) {
            $out['vlans'][(string)$vlan->vlanif] = ['if' => (string)$vlan->if, 'tag' => (string)$vlan->tag];
        }
        $cw = $xml->OPNsense->CalmWall ?? null;
        if ($cw !== null && $cw->count() > 0) {
            $out['calmwall_version'] = (string)$cw['version'];
            foreach ($cw->settings->children() ?? [] as $k => $v) {
                $out['calmwall']['settings'][$k] = (string)$v;
            }
            foreach (['networks' => 'network', 'exceptions' => 'exception'] as $list => $item) {
                foreach ($cw->$list->$item ?? [] as $node) {
                    $row = [];
                    foreach ($node->children() as $k => $v) {
                        $row[$k] = (string)$v;
                    }
                    $out['calmwall'][$list][(string)$node['uuid']] = $row;
                }
            }
        }
        return $out;
    }
}
