<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\AsIs;
use OPNsense\Core\Config;
use OPNsense\Firewall\DNat;
use OPNsense\Firewall\Filter;

/** View only: what the router has, read from OPNsense and nothing else (Engine\AsIs formats it) */
final class ViewFacts
{
    public static function networks(array $facts): array
    {
        $cfg = Config::getInstance()->object();
        $isc = [];
        foreach ($cfg->xpath('/*/dhcpd/*') ?: [] as $node) {
            if (isset($node->enable) && (string)$node->enable !== '0' && isset($node->range)) {
                $isc[$node->getName()] = [(string)$node->range->from, (string)$node->range->to];
            }
        }
        $kea = [];
        foreach ($cfg->xpath('/*/OPNsense/Kea/dhcp4/subnets/subnet4') ?: [] as $node) {
            $kea[] = [(string)$node->subnet, trim((string)$node->pools)];
        }
        return AsIs::networks($facts, ['isc' => $isc, 'kea' => $kea]);
    }

    /** the firewall rules in OPNsense's order, and the port forwards */
    public static function rules(array $facts): array
    {
        $names = AsIs::names($facts);
        $rules = [];
        foreach ((new Filter())->rules->rule->iterateItems() as $node) {
            $f = [];
            foreach (['sequence', 'enabled', 'action', 'interface', 'direction', 'ipprotocol', 'protocol', 'source_net', 'source_not',
                'destination_net', 'destination_not', 'destination_port', 'description'] as $k) {
                $f[$k] = (string)$node->{$k};
            }
            $rules[] = AsIs::rule($f, $names);
        }
        // an older configuration may still have rules in the legacy <filter> section
        $n = 0;
        foreach (Config::getInstance()->object()->xpath('/*/filter/rule') ?: [] as $node) {
            $side = fn($s) => isset($s->any) ? 'any' : ((string)$s->network !== '' ? (string)$s->network : (string)$s->address);
            $rules[] = AsIs::rule(['sequence' => (string)(++$n), 'enabled' => isset($node->disabled) ? '0' : '1',
                'action' => (string)$node->type !== '' ? (string)$node->type : 'pass',
                'interface' => (string)$node->floating === 'yes' && strpos((string)$node->interface, ',') === false
                    ? (string)$node->interface . ',' : (string)$node->interface,
                'direction' => (string)$node->direction, 'ipprotocol' => (string)$node->ipprotocol, 'protocol' => (string)$node->protocol,
                'source_net' => $side($node->source), 'source_not' => isset($node->source->not) ? '1' : '0',
                'destination_net' => $side($node->destination), 'destination_not' => isset($node->destination->not) ? '1' : '0',
                'destination_port' => (string)$node->destination->port, 'description' => (string)$node->descr], $names);
        }
        usort($rules, fn($a, $b) => [$a['floating'] ? 0 : 1, $a['order']] <=> [$b['floating'] ? 0 : 1, $b['order']]);
        $forwards = [];
        foreach ((new DNat())->rule->iterateItems() as $node) {
            $forwards[] = [
                'enabled' => (string)$node->disabled !== '1',
                'interface' => implode(', ', array_map(fn($i) => $names[$i] ?? $i, array_filter(explode(',', (string)$node->interface), 'strlen'))),
                'protocol' => strtoupper((string)$node->protocol),
                'destination' => AsIs::net((string)$node->destination->network, $names) . ((string)$node->destination->port !== ''
                    ? ':' . (string)$node->destination->port : ''),
                'target' => (string)$node->target . ((string)$node->{'local-port'} !== '' ? ':' . (string)$node->{'local-port'} : ''),
                'description' => (string)$node->descr,
            ];
        }
        return ['rules' => $rules, 'forwards' => $forwards];
    }
}
