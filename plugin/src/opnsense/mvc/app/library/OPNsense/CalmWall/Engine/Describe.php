<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Engine;

/**
 * Planner actions as plain steps for the "What will be done in OPNsense" panel; technical
 * apply/reload steps fold into the step they belong to.
 */
final class Describe
{
    /**
     * @param array $actions planner actions (any networks)
     * @param string $uuid network the panel is about
     * @param array $net that network (desired state) for context
     * @param string $trunkDevice device of the home port, e.g. vtnet1
     * @return string[] numbered by the caller
     */
    public static function steps(array $actions, string $uuid, array $net, string $trunkDevice = ''): array
    {
        $steps = [];
        $name = (string)($net['name'] ?? '');
        $deleting = false;
        foreach ($actions as $a) {
            $deleting = $deleting || (($a['network'] ?? null) === $uuid && $a['op'] === 'network.remove');
        }
        foreach ($actions as $a) {
            if (($a['network'] ?? null) !== $uuid && !in_array($uuid, $a['about'] ?? [], true)) {
                continue;
            }
            $step = self::step($a, $net, $name, $trunkDevice, $deleting);
            if ($step !== null && !in_array($step, $steps, true)) {
                $steps[] = $step;
            }
        }
        return $steps;
    }

    private static function step(array $a, array $net, string $name, string $trunkDevice, bool $deleting): ?string
    {
        switch ($a['op']) {
            case 'fw.rule_add':
            case 'fw.rule_set':
            case 'fw.nat_add':
            case 'fw.nat_set':
                return Text::t('Firewall: %s', $a['step']);
            case 'fw.nat_del':
                return $deleting ? Text::t('Remove the firewall rules of this network') : Text::t('Firewall: let devices use any DNS server again');
            case 'fw.dot_add':
            case 'fw.dot_set':
            case 'dns.setting':
                return !empty($a['quiet']) ? null : Text::t('DNS: %s', $a['step']);
            case 'fw.dnsbl_add':
            case 'fw.dnsbl_set':
                return Text::t('DNS: %s', $a['step']);
            case 'fw.dnsbl_del':
                return $deleting ? null : Text::t('DNS: remove the old filter "%s"', trim(str_replace(Names::MARKER, '', (string)($a['what'] ?? ''))));
            case 'gw.set':
                return !empty($a['quiet']) ? null : Text::t('Internet: %s', $a['step']);
            case 'dns.dnsbl_apply':
                return Text::t('Download the blocklists and turn the filter on (up to a minute; DNS pauses for a few seconds)');
            case 'fw.dot_del':
                return Text::t('DNS: stop sending DNS questions to "%s"', trim(str_replace(Names::MARKER, '', (string)($a['what'] ?? ''))));
            case 'fw.rule_del':
                if ($deleting) {
                    return Text::t('Remove the firewall rules of this network');
                }
                return Text::t('Firewall: remove "%s"', trim(str_replace(Names::MARKER, '', (string)($a['what'] ?? ''))));
            case 'vlan.add':
                return $trunkDevice !== ''
                    ? Text::t('Create VLAN %d on the home port (%s)', (int)$a['tag'], $trunkDevice)
                    : Text::t('Create VLAN %d on the home port', (int)$a['tag']);
            case 'vlan.set':
                return Text::t('Rename the VLAN device to "%s"', $a['fields']['descr'] ?? '');
            case 'vlan.del':
                return $deleting
                    ? Text::t('Remove the VLAN device %s', $a['vlanif'])
                    : Text::t('Remove the old VLAN device %s', $a['vlanif']);
            case 'if.add':
                return Text::t('New interface "%s" with address %s', $a['descr'], $a['ipaddr']);
            case 'if.set':
                $parts = [];
                if (isset($a['fields']['if'])) {
                    $parts[] = Text::t('Move the interface to the new VLAN device');
                }
                if (isset($a['fields']['ipaddr'])) {
                    $parts[] = Text::t('Change the address of the interface to %s', $a['fields']['ipaddr']);
                }
                if (isset($a['fields']['descr'])) {
                    $parts[] = Text::t('Rename the interface to "%s"', $a['fields']['descr']);
                }
                if (isset($a['fields']['enable'])) {
                    $parts[] = Text::t('Enable the interface');
                }
                return empty($parts) ? null : implode('; ', $parts);
            case 'if.del':
                return Text::t('Remove the interface');
            case 'group.add_member':
                return Text::t('Add the network to the group of CalmWall networks');
            case 'group.del_member':
                return Text::t('Remove the network from the group of CalmWall networks');
            case 'dhcp.listen_add':
                return Text::t('Let the DHCP server answer in this network');
            case 'dhcp.listen_del':
                return Text::t('Stop the DHCP server in this network');
            case 'dhcp.range_add':
                return Text::t(
                    'DHCP: give out %s to %s, DNS: %s',
                    $a['start'],
                    $a['end'],
                    self::dnsText($net)
                );
            case 'dhcp.range_set':
                return Text::t('Update the DHCP settings (%s to %s, lease %s)', $net['dhcp_start'] ?? '',
                    $net['dhcp_end'] ?? '', self::leaseText((int)($net['dhcp_lease'] ?? 0)));
            case 'dhcp.range_del':
                return Text::t('Stop giving out addresses');
            case 'dhcp.option_add':
            case 'dhcp.option_set':
                return Text::t('Tell devices to use the DNS servers %s', str_replace(',', ', ', self::servers($net)));
            case 'dhcp.option_del':
                return $deleting
                    ? Text::t('Remove the DNS server setting')
                    : Text::t('Tell devices to use this router as DNS server again');
            case 'network.remove':
                return Text::t('Remove network "%s" from CalmWall', $name);
            default:
                return null; // vlan.configure, if.apply, group.apply, dhcp.apply, network.state
        }
    }

    private static function servers(array $net): string
    {
        return implode(',', array_filter([(string)($net['dns1'] ?? ''), (string)($net['dns2'] ?? '')]));
    }

    public static function dnsText(array $net): string
    {
        $servers = self::servers($net);
        return $servers !== '' ? str_replace(',', ', ', $servers) : Text::t('this router (%s)', (string)($net['gateway'] ?? ''));
    }

    public static function leaseText(int $seconds): string
    {
        if ($seconds > 0 && $seconds % 86400 === 0) {
            return $seconds === 86400 ? Text::t('1 day') : Text::t('%d days', $seconds / 86400);
        }
        if ($seconds > 0 && $seconds % 3600 === 0) {
            return $seconds === 3600 ? Text::t('1 hour') : Text::t('%d hours', $seconds / 3600);
        }
        return Text::t('%d seconds', $seconds);
    }
}
