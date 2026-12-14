<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\Ip4;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Dns;
use OPNsense\CalmWall\Engine\Filters;
use OPNsense\CalmWall\Engine\Names;
use OPNsense\CalmWall\Engine\Rules;
use OPNsense\Firewall\Alias;
use OPNsense\Firewall\DNat;
use OPNsense\Firewall\Filter;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;
use OPNsense\Dnsmasq\Dnsmasq;
use OPNsense\Firewall\Group;
use OPNsense\Interfaces\Vlan;
use OPNsense\Unbound\Unbound;

/** the current OPNsense state in the plain-array shape Engine\Planner expects; read only */
class Facts
{
    public const TODO_FILE = '/tmp/.interfaces.todo';
    /** DHCP option 6: domain name servers */
    public const DNS_OPTION = '6';
    /** rules OPNsense creates on install; not counted as "not created by CalmWall" */
    private const DEFAULT_RULES = ['Default allow LAN to any rule', 'Default allow LAN IPv6 to any rule'];

    /** rule sections that may reference an interface (same list as core AssignmentController::cleanRules) */
    private const RULE_PATHS = [
        ['filter', 'rule'],
        ['nat', 'rule'],
        ['nat', 'outbound', 'rule'],
        ['OPNsense', 'Firewall', 'Filter', 'rules', 'rule'],
        ['OPNsense', 'Firewall', 'Filter', 'snatrules', 'rule'],
        ['OPNsense', 'Firewall', 'Filter', 'npt', 'rule'],
        ['OPNsense', 'Firewall', 'Filter', 'onetoone', 'rule'],
    ];

    /** what this router has that CalmWall did not make, while CalmWall has not set anything up here */
    public static function existing(CalmWall $mdl, array $facts): array
    {
        $calmWall = (string)$mdl->settings->setup_state === 'done' || $mdl->managedArray() !== []
            || (string)$mdl->settings->setup_answers !== '' || is_file(SetupLast::FILE);
        return \OPNsense\CalmWall\Engine\Existing::found($facts, $calmWall);
    }

    public static function collect(): array
    {
        Executor::resetFieldCaches();
        $cfg = Config::getInstance()->object();
        $live = json_decode((new Backend())->configdRun('interface list ifconfig', false, 30), true) ?? [];

        $interfaces = [];
        foreach ($cfg->interfaces->children() as $key => $node) {
            $device = (string)$node->if;
            $ipaddr = (string)$node->ipaddr;
            $static = Ip4::isAddress($ipaddr);
            $ipv4 = [];
            if ($static && is_numeric((string)$node->subnet)) {
                $ipv4[] = [$ipaddr, (int)(string)$node->subnet];
            }
            foreach ($live[$device]['ipv4'] ?? [] as $addr) {
                if (!empty($addr['ipaddr']) && empty($addr['tunnel'])) {
                    $ipv4[] = [$addr['ipaddr'], (int)$addr['subnetbits']];
                }
            }
            $ipv6 = [];
            foreach ($live[$device]['ipv6'] ?? [] as $addr) {
                if (!empty($addr['ipaddr']) && empty($addr['tunnel'])) {
                    $ipv6[] = [strtok((string)$addr['ipaddr'], '%'), (int)$addr['subnetbits']];
                }
            }
            $interfaces[$key] = [
                'if' => $device,
                'descr' => (string)$node->descr,
                'enable' => !empty((string)$node->enable),
                'type4' => $static ? 'staticv4' : $ipaddr,
                'ipaddr' => $ipaddr,
                'subnet' => (string)$node->subnet,
                // IPv6 mode as config.xml holds it (idassoc6, track6, dhcp6, an address); '' = none
                'ipv6' => (string)$node->ipaddrv6,
                'gateway' => (string)$node->gateway,
                'ipv4' => array_values(array_unique($ipv4, SORT_REGULAR)),
                'addr6' => $ipv6,
            ];
        }

        $vlans = [];
        foreach ((new Vlan())->vlan->iterateItems() as $uuid => $node) {
            $vlans[$uuid] = [
                'if' => (string)$node->if,
                'tag' => (int)(string)$node->tag,
                'vlanif' => (string)$node->vlanif,
                'descr' => (string)$node->descr,
            ];
        }

        $groups = [];
        foreach ((new Group())->ifgroupentry->iterateItems() as $uuid => $node) {
            $groups[$uuid] = [
                'ifname' => (string)$node->ifname,
                'members' => array_values(array_filter(explode(',', (string)$node->members))),
                'descr' => (string)$node->descr,
            ];
        }

        $dnsmasq = new Dnsmasq();
        $ranges = [];
        foreach ($dnsmasq->dhcp_ranges->iterateItems() as $uuid => $node) {
            $ranges[$uuid] = [
                'interface' => (string)$node->interface,
                'start' => (string)$node->start_addr,
                'end' => (string)$node->end_addr,
                'lease' => (string)$node->lease_time,
                'domain' => (string)$node->domain,
                'description' => (string)$node->description,
            ];
        }
        $options = [];
        foreach ($dnsmasq->dhcp_options->iterateItems() as $uuid => $node) {
            if ((string)$node->option !== self::DNS_OPTION) {
                continue;
            }
            $options[$uuid] = [
                'interface' => (string)$node->interface,
                'value' => (string)$node->value,
                'description' => (string)$node->description,
            ];
        }

        $web = $cfg->system->webgui ?? null;
        return [
            'interfaces' => $interfaces,
            // for Preflight::moveGui
            'webgui' => ['antilockout' => !isset($web->noantilockout),
                'interfaces' => array_values(array_filter(explode(',', (string)($web->interfaces ?? ''))))],
            'vlans' => $vlans,
            'groups' => $groups,
            'dnsmasq' => [
                'listen' => array_values(array_filter(explode(',', (string)$dnsmasq->interface))),
                'ranges' => $ranges,
                'options' => $options,
            ],
            'reserved_subnets' => self::reservedSubnets($cfg),
            'foreign_rule_refs' => self::foreignRuleRefs($cfg),
            'pending_interfaces' => is_file(self::TODO_FILE),
            // for the RAM guard of the DNS filter
            'ram_mb' => (int)round((int)trim((string)@shell_exec('/sbin/sysctl -n hw.physmem 2>/dev/null')) / 1048576),
            'ids' => self::ids(),
            'gateway' => self::wanGateway(),
            'other' => self::other($cfg),
        ] + self::firewall($cfg);
    }

    /**
     * what a hand-built router may have that CalmWall does not manage; read from config.xml directly:
     * the plugins behind some of them may not be installed
     */
    private static function other($cfg): array
    {
        $on = fn(string $path) => array_filter($cfg->xpath($path) ?: [], fn($n) => (string)$n === '1') !== [];
        $vpns = count(array_filter($cfg->xpath('/*/OPNsense/OpenVPN/Instances/Instance') ?: [], fn($n) => (string)$n->enabled === '1'))
            + count(array_filter(array_merge($cfg->xpath('/*/openvpn/openvpn-server') ?: [], $cfg->xpath('/*/openvpn/openvpn-client') ?: []),
                fn($n) => !isset($n->disable)))
            + ($on('/*/OPNsense/wireguard/general/enabled') ? 1 : 0)
            + ($on('/*/OPNsense/IPsec/general/enabled') || ($cfg->xpath('/*/ipsec/enable') ?: []) !== [] ? 1 : 0)
            + ($on('/*/OPNsense/tailscale/settings/enabled') ? 1 : 0);
        $aliases = [];
        foreach ($cfg->xpath('/*/OPNsense/Firewall/Alias/aliases/alias') ?: [] as $a) {
            if (!Names::isManaged((string)$a->description) && !str_starts_with((string)$a->name, '__')) {
                $aliases[] = (string)$a->name;
            }
        }
        $isc = array_filter($cfg->xpath('/*/dhcpd/*') ?: [], fn($n) => isset($n->enable) && (string)$n->enable !== '0') !== [];
        return [
            'dhcp' => $isc ? 'isc' : ($on('/*/OPNsense/Kea/dhcp4/general/enabled') ? 'kea' : 'dnsmasq'),
            'vpns' => $vpns,
            'aliases' => $aliases,
        ];
    }

    /** the user's own Monit checks that would start Suricata again after CalmWall turned it off */
    public static function monitSuricata(): array
    {
        if (!class_exists(\OPNsense\Monit\Monit::class)) {
            return [];
        }
        $monit = new \OPNsense\Monit\Monit();
        if ((string)$monit->general->enabled !== '1') {
            return [];
        }
        $out = [];
        foreach ($monit->service->iterateItems() as $node) {
            $what = strtolower((string)$node->pidfile . ' ' . (string)$node->match . ' ' . (string)$node->name);
            if ((string)$node->enabled === '1' && str_contains($what, 'suricata')) {
                $out[] = (string)$node->name;
            }
        }
        return $out;
    }

    /** the untagged LAN's subnet ("192.168.1.0/24"), from the home port's address; null without one */
    public static function lanSubnet(): ?string
    {
        $key = (string)(new CalmWall())->settings->trunk_interface;
        $if = Config::getInstance()->object()->interfaces->$key ?? null;
        $ip = (string)($if->ipaddr ?? '');
        $bits = (int)(string)($if->subnet ?? 0);
        return Ip4::isAddress($ip) && $bits > 0 ? Ip4::network($ip, $bits) . '/' . $bits : null;
    }

    /**
     * the stored IPv4 gateway, or OPNsense's virtual one for a DHCP WAN (uuid ''), with the fields
     * CalmWall copies when it stores it to turn on monitoring
     */
    public static function wanGateway(): ?array
    {
        $gws = (new \OPNsense\Routing\Gateways())->gatewaysIndexedByName(true, false, true);
        $pick = null;
        foreach ($gws as $name => $g) {
            if (($g['interface'] ?? '') !== 'wan' || ($g['ipprotocol'] ?? '') !== 'inet' || !empty($g['disabled'])) {
                continue;
            }
            if ($pick === null || !empty($g['defaultgw'])) {
                $pick = ['name' => (string)$name] + $g;
            }
        }
        if ($pick === null) {
            return null;
        }
        $flag = fn($v) => !empty($v) && (string)$v !== '0' ? '1' : '0';
        return [
            'uuid' => !empty($pick['virtual']) ? '' : (string)($pick['uuid'] ?? ''),
            'name' => (string)$pick['name'],
            'descr' => (string)($pick['descr'] ?? ''),
            'gateway' => !empty($pick['dynamic']) ? 'dynamic' : (string)($pick['gateway'] ?? ''),
            'defaultgw' => $flag($pick['defaultgw'] ?? ''),
            'priority' => (string)($pick['priority'] ?? '255'),
            'weight' => (string)($pick['weight'] ?? '1'),
            'monitor_disable' => $flag($pick['monitor_disable'] ?? '1'),
            'monitor' => (string)($pick['monitor'] ?? ''),
            'interval' => (string)($pick['interval'] ?? ''),
        ];
    }

    /**
     * the IDS state in the shape of Ids::desired: general, files, policies, rules, offload and crons
     * (the [CalmWall] jobs and the job IDS uses for its updates)
     */
    public static function ids(): array
    {
        if (!class_exists(\OPNsense\IDS\IDS::class)) {
            return [];
        }
        $ids = new \OPNsense\IDS\IDS();
        $g = $ids->general;
        $csv = function (string $v): string {
            $parts = array_filter(array_map('trim', explode(',', $v)));
            sort($parts);
            return implode(',', $parts);
        };
        $files = [];
        $byUuid = [];
        foreach ($ids->files->file->iterateItems() as $uuid => $node) {
            $files[(string)$node->filename] = ['uuid' => $uuid, 'enabled' => (string)$node->enabled];
            $byUuid[$uuid] = (string)$node->filename;
        }
        $policies = [];
        foreach ($ids->policies->policy->iterateItems() as $uuid => $node) {
            $rulesets = array_values(array_filter(array_map(fn($u) => $byUuid[$u] ?? '', explode(',', (string)$node->rulesets))));
            $policies[$uuid] = ['enabled' => (string)$node->enabled, 'prio' => (string)$node->prio,
                'action' => $csv((string)$node->action), 'rulesets' => implode(',', $rulesets),
                'new_action' => (string)$node->new_action, 'description' => (string)$node->description];
        }
        $rules = [];
        foreach ($ids->rules->rule->iterateItems() as $node) {
            $rules[(string)$node->sid] = ['sid' => (string)$node->sid, 'enabled' => (string)$node->enabled, 'action' => (string)$node->action];
        }
        $set = new \OPNsense\Interfaces\Settings();
        $crons = [];
        $update = (string)$g->UpdateCron;
        foreach ((new \OPNsense\Cron\Cron())->jobs->job->iterateItems() as $uuid => $node) {
            if (str_starts_with((string)$node->description, Names::MARKER) || $uuid === $update) {
                $crons[$uuid] = [];
                foreach (['enabled', 'minutes', 'hours', 'days', 'months', 'weekdays', 'command', 'parameters', 'description', 'origin'] as $f) {
                    $crons[$uuid][$f] = (string)$node->$f;
                }
            }
        }
        return [
            'general' => ['enabled' => (string)$g->enabled, 'mode' => (string)$g->mode, 'interfaces' => $csv((string)$g->interfaces),
                'homenet' => $csv((string)$g->homenet), 'syslog_eve' => (string)$g->syslog_eve, 'promisc' => (string)$g->promisc],
            'files' => $files,
            'policies' => $policies,
            'rules' => $rules,
            'offload' => ['disablechecksumoffloading' => (string)$set->disablechecksumoffloading,
                'disablesegmentationoffloading' => (string)$set->disablesegmentationoffloading,
                'disablelargereceiveoffloading' => (string)$set->disablelargereceiveoffloading,
                'disablevlanhwfilter' => (string)$set->disablevlanhwfilter],
            'crons' => $crons,
            // the job IDS runs its rule updates with, and this router's random number for its time
            'update_cron' => $update,
            'cron_seed' => RuleUpdates::seed(),
        ];
    }

    /** CalmWall rules and aliases (by description marker), the links, and the other rules */
    private static function firewall($cfg): array
    {
        $rules = [];
        $manual = [];
        $manualIfs = [];
        $manualPass = [];
        $inbound = [];
        $csv = fn(string $v) => array_values(array_filter(explode(',', $v), 'strlen'));
        foreach ((new Filter())->rules->rule->iterateItems() as $uuid => $node) {
            $descr = (string)$node->description;
            if ((string)$node->enabled === '1' && (string)$node->action === 'pass' && (string)$node->direction !== 'out') {
                $inbound[] = ['kind' => 'rule', 'name' => $descr, 'interfaces' => $csv((string)$node->interface)];
            }
            if (Names::isManaged($descr)) {
                $rules[$uuid] = self::ruleFields($node);
            } elseif (!in_array($descr, self::DEFAULT_RULES, true)) {
                $manual[] = $descr !== '' ? $descr : '(no description)';
                $manualIfs[] = $csv((string)$node->interface);
                if ((string)$node->enabled === '1' && (string)$node->action === 'pass' && (string)$node->direction !== 'out') {
                    $manualPass[] = ['name' => $descr, 'interfaces' => $csv((string)$node->interface)];
                }
            }
        }
        foreach ((new Filter())->onetoone->rule->iterateItems() as $node) {
            if ((string)$node->enabled === '1') {
                $inbound[] = ['kind' => 'onetoone', 'name' => (string)$node->external, 'interfaces' => $csv((string)$node->interface)];
            }
        }
        foreach ($cfg->xpath('/*/nat/onetoone') as $rule) {
            if (!isset($rule->disabled)) {
                $inbound[] = ['kind' => 'onetoone', 'name' => (string)$rule->external, 'interfaces' => $csv((string)$rule->interface)];
            }
        }
        foreach ($cfg->xpath('/*/filter/rule') as $rule) {
            $descr = (string)$rule->descr;
            if (!isset($rule->disabled) && in_array((string)$rule->type, ['', 'pass'], true) && (string)$rule->direction !== 'out') {
                $inbound[] = ['kind' => 'rule', 'name' => $descr, 'interfaces' => $csv((string)$rule->interface)];
            }
            if (!Names::isManaged($descr) && !in_array($descr, self::DEFAULT_RULES, true)) {
                $manual[] = $descr !== '' ? $descr : '(no description)';
                $manualIfs[] = $csv((string)$rule->interface);
                if (!isset($rule->disabled) && in_array((string)$rule->type, ['', 'pass'], true) && (string)$rule->direction !== 'out') {
                    $manualPass[] = ['name' => $descr, 'interfaces' => $csv((string)$rule->interface)];
                }
            }
        }
        $aliases = [];
        foreach ((new Alias())->aliases->alias->iterateItems() as $uuid => $node) {
            if (Names::isManaged((string)$node->description)) {
                $aliases[$uuid] = self::aliasFields($node);
            }
        }
        $hosts = [];
        foreach ((new Dnsmasq())->hosts->iterateItems() as $uuid => $node) {
            if (Names::isManaged((string)$node->descr)) {
                $hosts[$uuid] = [];
                foreach (Rules::HOST_FIELDS as $f) {
                    $hosts[$uuid][$f] = (string)$node->{$f};
                }
            }
        }
        // Force DNS redirects: Destination NAT rules, flattened like Rules::NAT_FIELDS
        $nats = [];
        foreach ((new DNat())->rule->iterateItems() as $uuid => $node) {
            if ((string)$node->disabled !== '1') {
                $inbound[] = ['kind' => 'forward', 'name' => (string)$node->descr, 'interfaces' => $csv((string)$node->interface)];
            }
            if (Names::isManaged((string)$node->descr)) {
                $nats[$uuid] = self::natFields($node);
            }
        }
        $unbound = new Unbound();
        $dots = [];
        foreach ($unbound->dots->dot->iterateItems() as $uuid => $node) {
            if (Names::isManaged((string)$node->description)) {
                $dots[$uuid] = [];
                foreach (Dns::DOT_FIELDS as $f) {
                    $dots[$uuid][$f] = (string)$node->{$f};
                }
            }
        }
        // DNS filter policies: the selected list keys as a sorted comma list
        $dnsbl = [];
        foreach ($unbound->dnsbl->blocklist->iterateItems() as $uuid => $node) {
            if (Names::isManaged((string)$node->description)) {
                $dnsbl[$uuid] = self::dnsblFields($node);
            }
        }
        return [
            'fw_rules' => $rules,
            'unbound_dnsbl' => $dnsbl,
            'fw_aliases' => $aliases,
            'dhcp_hosts' => $hosts,
            'fw_nats' => $nats,
            'unbound_dots' => $dots,
            'unbound' => ['dnssec' => (string)$unbound->general->dnssec === '1' ? '1' : '0',
                'forwarding' => (string)$unbound->forwarding->enabled === '1', 'enabled' => (string)$unbound->general->enabled === '1'],
            'manual_rules' => $manual,
            'manual_rule_interfaces' => $manualIfs,
            'manual_pass' => $manualPass,
            'inbound' => $inbound,
            'managed' => (new CalmWall())->managedArray(),
            'created' => Created::all(),
        ];
    }

    /** the compared fields of a DNSBL policy node, normalised like Filters::desired writes them */
    public static function dnsblFields($node): array
    {
        $out = [];
        foreach (Filters::FIELDS as $f) {
            $v = (string)$node->{$f};
            if (in_array($f, ['type', 'lists', 'allowlists', 'source_nets'], true)) {
                $parts = array_filter(array_map('trim', preg_split('/[,\n]/', $v)), fn($x) => $x !== '');
                sort($parts);
                $v = implode(',', $parts);
            }
            $out[$f] = $v;
        }
        return $out;
    }

    /** the compared fields of a Destination NAT rule node (nested source/destination flattened) */
    public static function natFields($node): array
    {
        $out = [];
        foreach (Rules::NAT_FIELDS as $f) {
            if (preg_match('/^(source|destination)_(network|not|port)$/', $f, $m)) {
                $out[$f] = (string)$node->{$m[1]}->{$m[2]};
            } elseif ($f === 'local_port') {
                $out[$f] = (string)$node->{'local-port'};
            } else {
                $out[$f] = (string)$node->{$f};
            }
        }
        return $out;
    }

    /** the compared fields of a filter rule node, as stored by the model */
    public static function ruleFields($node): array
    {
        $out = [];
        foreach (Rules::RULE_FIELDS as $f) {
            $out[$f] = (string)$node->{$f};
        }
        return $out;
    }

    public static function aliasFields($node): array
    {
        $out = [];
        foreach (Rules::ALIAS_FIELDS as $f) {
            $out[$f] = (string)$node->{$f};
        }
        return $out;
    }

    private static function reservedSubnets($cfg): array
    {
        $result = [];
        foreach ($cfg->xpath('/*/staticroutes/route') as $route) {
            $parts = explode('/', (string)$route->network);
            if (count($parts) == 2 && Ip4::isAddress($parts[0]) && empty((string)$route->disabled)) {
                $result[] = [$parts[0], (int)$parts[1], sprintf('static route "%s"', (string)$route->descr)];
            }
        }
        foreach ($cfg->xpath('/*/virtualip/vip') as $vip) {
            if (Ip4::isAddress((string)$vip->subnet)) {
                $result[] = [(string)$vip->subnet, (int)(string)$vip->subnet_bits,
                    sprintf('virtual IP "%s"', (string)$vip->descr)];
            }
        }
        return $result;
    }

    private static function foreignRuleRefs($cfg): array
    {
        $refs = [];
        foreach (self::RULE_PATHS as $path) {
            $section = $cfg;
            foreach ($path as $step) {
                $section = $section !== null ? $section->$step : null;
            }
            if ($section === null) {
                continue;
            }
            foreach ($section as $rule) {
                $descr = (string)($rule->description ?? '') ?: (string)($rule->descr ?? '');
                if (Names::isManaged($descr)) {
                    continue;
                }
                foreach (array_filter(explode(',', (string)$rule->interface)) as $key) {
                    $refs[$key][] = $descr !== '' ? $descr : '(no description)';
                }
            }
        }
        return $refs;
    }
}
