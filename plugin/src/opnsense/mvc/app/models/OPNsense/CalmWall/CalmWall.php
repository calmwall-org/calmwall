<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall;

use OPNsense\Base\BaseModel;

/**
 * The desired state and the links to the OPNsense objects; checks that need the rest of OPNsense
 * are in Engine\Preflight.
 */
class CalmWall extends BaseModel
{
    public const NETWORK_FIELDS = [
        'name', 'type', 'tag', 'subnet', 'gateway', 'dhcp_enabled', 'dhcp_start', 'dhcp_end',
        'dhcp_lease', 'dns1', 'dns2', 'search_domain', 'ipv6_mode', 'template', 'access_level',
        'block_to_other', 'block_from_other', 'block_from_trusted', 'block_admin', 'block_ping',
        'scan_protection', 'force_dns', 'dns_own', 'dns_filter', 'dns_allow', 'dns_block',
    ];
    public const BOOL_FIELDS = [
        'dhcp_enabled', 'block_to_other', 'block_from_other', 'block_from_trusted', 'block_admin',
        'block_ping', 'scan_protection', 'force_dns', 'dns_own',
    ];
    public const LINK_FIELDS = [
        'vlan_uuid', 'vlan_device', 'interface', 'dhcp_range_uuid', 'dhcp_option_uuid', 'state', 'state_message',
        'paused', 'paused_since',
    ];

    /** downgrade guard (Engine\Versions): null, or [stored, code] when the settings are newer */
    public static function newerSettings(): ?array
    {
        $node = \OPNsense\Core\Config::getInstance()->object()->OPNsense->CalmWall ?? null;
        $stored = $node !== null ? (string)($node->attributes()['version'] ?? '') : '';
        return \OPNsense\CalmWall\Engine\Versions::newer($stored, \OPNsense\CalmWall\Engine\Versions::code(__DIR__ . '/CalmWall.xml'));
    }

    /** View only: CalmWall writes nothing to OPNsense (read from the config, no model load) */
    public static function viewOnly(): bool
    {
        $node = \OPNsense\Core\Config::getInstance()->object()->OPNsense->CalmWall->settings ?? null;
        return $node !== null && (string)($node->mode ?? '') === 'view';
    }

    public static function newerSettingsText(array $v): string
    {
        return \OPNsense\CalmWall\Engine\Versions::text($v);
    }

    public function serializeToConfig($validateFullModel = false, $disable_validation = false)
    {
        if (($v = self::newerSettings()) !== null) {
            throw new \RuntimeException(self::newerSettingsText($v));
        }
        return parent::serializeToConfig($validateFullModel, $disable_validation);
    }

    public function settingsArray(): array
    {
        return [
            'trunk_interface' => (string)$this->settings->trunk_interface,
            'address_base' => (string)$this->settings->address_base,
            'emergency_stop' => (string)$this->settings->emergency_stop === '1',
            'emergency_since' => (int)(string)$this->settings->emergency_since,
            'update_mode' => (string)$this->settings->update_mode === 'auto' ? 'auto' : 'ask',
            'update_hour' => (int)(string)$this->settings->update_hour,
            'dns_upstream' => \OPNsense\CalmWall\Engine\Dns::mode(['dns_upstream' => (string)$this->settings->dns_upstream]),
            'dns_choice' => (string)$this->settings->dns_choice === 'person' ? 'person' : 'auto',
            'dot_cloudflare' => (string)$this->settings->dot_cloudflare === '1',
            'dot_quad9' => (string)$this->settings->dot_quad9 === '1',
            'dnssec' => (string)$this->settings->dnssec === '1',
            'dns_filter' => (string)$this->settings->dns_filter,
            'dns_allow' => (string)$this->settings->dns_allow,
            'dns_block' => (string)$this->settings->dns_block,
            'lan_dns_own' => (string)$this->settings->lan_dns_own === '1',
            'lan_dns_filter' => (string)$this->settings->lan_dns_filter,
            'lan_dns_allow' => (string)$this->settings->lan_dns_allow,
            'lan_dns_block' => (string)$this->settings->lan_dns_block,
            'threat_lists_off' => (string)$this->settings->threat_lists_off,
            'doh_strict' => (string)$this->settings->doh_strict === '1',
            'ids_enabled' => (string)$this->settings->ids_enabled === '1',
            'ids_level' => (int)(string)$this->settings->ids_level,
            'ids_mode' => (string)$this->settings->ids_mode === 'alert' ? 'alert' : 'block',
            'ids_where' => (string)$this->settings->ids_where === 'wan' ? 'wan' : 'home',
            'ids_off_ack' => (string)$this->settings->ids_off_ack === '1',
            'login_off_ack' => (string)$this->settings->login_off_ack === '1',
            'ids_fallback' => (string)$this->settings->ids_fallback === '1',
            'month_start_day' => (int)(string)$this->settings->month_start_day ?: 1,
            'gateway_monitor_ip' => (string)$this->settings->gateway_monitor_ip,
            'ids_allowed' => (string)$this->settings->ids_allowed,
            'setup_state' => (string)$this->settings->setup_state === 'done' ? 'done' : 'new',
            'mode' => (string)$this->settings->mode === 'view' ? 'view' : 'managed',
            'ui_mode' => (string)$this->settings->ui_mode === 'advanced' ? 'advanced' : 'simple',
            'simple_offer' => (string)$this->settings->simple_offer,
            'lan_move' => (string)$this->settings->lan_move,
            'lan_ipv6_off' => (string)$this->settings->lan_ipv6_off === '1',
            // read by the rule builder (Rules::desired); kept in the settings array on purpose
            'exceptions' => $this->exceptionsArray(),
            'reservations' => $this->reservationsArray(),
        ];
    }

    /** one network node as a plain array, as the engine expects it */
    public static function nodeToArray($node): array
    {
        $out = [];
        foreach (array_merge(self::NETWORK_FIELDS, self::LINK_FIELDS) as $field) {
            $out[$field] = (string)$node->$field;
        }
        $out['tag'] = (int)$out['tag'];
        $out['paused'] = $out['paused'] === '1';
        $out['paused_since'] = (int)$out['paused_since'];
        $out['dhcp_lease'] = (int)$out['dhcp_lease'];
        foreach (self::BOOL_FIELDS as $field) {
            $out[$field] = $out[$field] === '1';
        }
        return $out;
    }

    /** @return array uuid => exception (plain values) */
    public function exceptionsArray(): array
    {
        $out = [];
        foreach ($this->exceptions->exception->iterateItems() as $uuid => $node) {
            $out[$uuid] = [
                'enabled' => (string)$node->enabled === '1',
                'from_network' => (string)$node->from_network, 'from_device' => (string)$node->from_device,
                'to_network' => (string)$node->to_network, 'to_device' => (string)$node->to_device,
                'service' => (string)$node->service, 'protocol' => (string)$node->protocol,
                'ports' => (string)$node->ports, 'note' => (string)$node->note,
            ];
        }
        return $out;
    }

    /** @return array uuid => reservation */
    public function reservationsArray(): array
    {
        $out = [];
        foreach ($this->reservations->reservation->iterateItems() as $uuid => $node) {
            $out[$uuid] = ['network' => (string)$node->network, 'mac' => (string)$node->mac,
                'ip' => (string)$node->ip, 'name' => (string)$node->name];
        }
        return $out;
    }

    /** @return array key => ['item' => item uuid, 'kind', 'ref' => OPNsense uuid, 'want', 'have'] */
    public function managedArray(): array
    {
        $result = [];
        foreach ($this->managed->object->iterateItems() as $item => $node) {
            $result[(string)$node->key] = ['item' => $item, 'kind' => (string)$node->kind,
                'ref' => (string)$node->ref, 'want' => (string)$node->want, 'have' => (string)$node->have];
        }
        return $result;
    }

    /** @return array uuid => network array */
    public function networksArray(): array
    {
        $result = [];
        foreach ($this->networks->network->iterateItems() as $uuid => $node) {
            $result[$uuid] = self::nodeToArray($node);
        }
        uasort($result, [self::class, 'byName']);
        return $result;
    }

    /** one order for every list of networks: the LAN first (callers put it there), then by name */
    public static function byName(array $a, array $b): int
    {
        return strnatcasecmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''))
            ?: strcmp((string)($a['uuid'] ?? ''), (string)($b['uuid'] ?? ''));
    }
}
