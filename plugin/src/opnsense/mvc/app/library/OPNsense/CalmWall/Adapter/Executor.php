<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Adapter;

use OPNsense\Base\FieldTypes\BaseListField;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Configd;
use OPNsense\CalmWall\Engine\Dns;
use OPNsense\CalmWall\Engine\Filters;
use OPNsense\CalmWall\Engine\Names;
use OPNsense\CalmWall\Engine\Planner;
use OPNsense\CalmWall\Engine\Rules;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Firewall\Alias;
use OPNsense\Firewall\DNat;
use OPNsense\Firewall\Filter;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;
use OPNsense\Dnsmasq\Dnsmasq;
use OPNsense\Firewall\Group;
use OPNsense\Interfaces\NetworkInterface;
use OPNsense\Interfaces\Vlan;
use OPNsense\Unbound\Unbound;

/**
 * Executes planner actions through the core MVC models and configd. Links to new objects land in
 * the same config save as the object, so an interrupted apply can always be continued.
 */
class Executor
{
    private const VLANS_REMOVED = '/tmp/.vlans.removed';
    /** exception code: the step failed before it changed anything on the router */
    public const UNTOUCHED = 4201;
    /** configd actions that answer with their output, not "OK" */
    private const OUTPUT_ACTIONS = ['!interface list assign-opts'];

    private Backend $backend;
    /** @var array log of executed actions */
    public array $log = [];
    /** @var array uuid => technical error text (for the event log) */
    public array $details = [];
    /** @var string[] non-OK answers of tolerated configd calls in the current action */
    private array $warnings = [];

    public function __construct()
    {
        $this->backend = new Backend();
    }

    /** older interface models "succeed" in setting an address without changing anything */
    public static function interfaceApi(): bool
    {
        $xml = dirname((string)(new \ReflectionClass(NetworkInterface::class))->getFileName()) . '/NetworkInterface.xml';
        return str_contains((string)@file_get_contents($xml), '<ipaddr');
    }

    /**
     * List fields cache their options per process, so interfaces made in this apply would not be
     * valid options; reset to the declared defaults (some fields test `=== null`).
     */
    public static function resetFieldCaches(): void
    {
        foreach (get_declared_classes() as $class) {
            if ($class !== BaseListField::class && !is_subclass_of($class, BaseListField::class)) {
                continue;
            }
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $prop) {
                if ($prop->getDeclaringClass()->getName() === $class && $prop->hasDefaultValue()) {
                    $prop->setValue(null, $prop->getDefaultValue());
                }
            }
        }
    }

    /**
     * A failing action marks its network "error" and skips its other actions; other networks continue.
     * @return array uuid => error message
     */
    public function run(array $actions): array
    {
        $failed = [];
        $todoAtStart = is_file(Facts::TODO_FILE);
        foreach ($actions as $action) {
            $uuid = $action['network'] ?? null;
            if ($uuid !== null && isset($failed[$uuid])) {
                continue;
            }
            $this->warnings = [];
            try {
                $this->execute($action);
                $warning = $this->warningText();
                $this->log[] = ['op' => $action['op'], 'network' => $uuid, 'result' => 'ok'] + ($warning !== '' ? ['warning' => $warning] : []);
            } catch (\Throwable $e) {
                $message = trim($e->getMessage());
                $this->log[] = ['op' => $action['op'], 'network' => $uuid, 'result' => 'failed', 'message' => $message]
                    + ($e->getCode() === self::UNTOUCHED ? ['untouched' => true] : []);
                Config::getInstance()->unlock();
                if ($uuid !== null) {
                    $failed[$uuid] = self::plainError($action['op']);
                    $this->details[$uuid] = sprintf('%s: %s', $action['op'], $message);
                    try {
                        $this->setNetworkFields($uuid, ['state' => 'error', 'state_message' => $failed[$uuid]]);
                    } catch (\Throwable $ignored) {
                        // keep the original error
                    }
                }
            }
        }
        // never leave our own unapplied interface changes behind (they would block the next apply)
        if (!$todoAtStart && is_file(Facts::TODO_FILE)) {
            try {
                $this->ifApply();
                $this->log[] = ['op' => 'if.apply', 'network' => null, 'result' => 'ok (cleanup)'];
            } catch (\Throwable $e) {
                $this->log[] = ['op' => 'if.apply', 'network' => null, 'result' => 'failed', 'message' => $e->getMessage()];
            }
        }
        return $failed;
    }

    /** plain words for the person, never exception text */
    public static function plainError(string $op): string
    {
        $area = explode('.', $op)[0];
        $what = match ($area) {
            'vlan' => Text::t('OPNsense did not accept the VLAN device.'),
            'if' => Text::t('OPNsense did not accept the interface settings.'),
            'group' => Text::t('The group of CalmWall networks could not be updated.'),
            'dhcp' => Text::t('The DHCP settings could not be saved.'),
            'fw' => Text::t('The firewall rules could not be saved.'),
            default => Text::t('CalmWall could not save the network.'),
        };
        return $what . ' ' . Text::t('Nothing else was changed for this network. Details are in the event log.');
    }

    private function execute(array $a): void
    {
        $this->executeOne($a);
        if (preg_match('/[._]del$/', $a['op']) === 1 && !empty($a['uuid'])) {
            Created::forget((string)$a['uuid']);
        }
    }

    private function executeOne(array $a): void
    {
        $uuid = $a['network'] ?? null;
        $resolve = function ($value) use ($uuid) {
            if (is_string($value) && strpos($value, '@') === 0) {
                $field = substr($value, 1);
                $resolved = $this->networkField($uuid, $field);
                if ($resolved === '') {
                    throw new \RuntimeException("unresolved reference $value");
                }
                return $resolved;
            }
            return $value;
        };

        switch ($a['op']) {
            case 'vlan.add':
                $this->mutate(function () use ($a, $uuid) {
                    $mdl = new Vlan();
                    $node = $mdl->vlan->Add();
                    Created::add((string)$node->getAttribute('uuid'));
                    $vlanif = $this->nextVlanIf($mdl);
                    $node->setNodes(['if' => $a['if'], 'tag' => (string)$a['tag'], 'pcp' => '0',
                        'descr' => $a['descr'], 'vlanif' => $vlanif]);
                    $mdl->serializeToConfig();
                    $this->linkNetwork($uuid, ['vlan_uuid' => $node->getAttribute('uuid'), 'vlan_device' => $vlanif]);
                });
                break;
            case 'vlan.set':
                $this->mutate(function () use ($a) {
                    $mdl = new Vlan();
                    $node = $mdl->getNodeByReference('vlan.' . $a['uuid']);
                    if ($node === null) {
                        throw new \RuntimeException('VLAN not found');
                    }
                    if (!Names::isManaged((string)$node->descr)) {
                        throw new \RuntimeException('VLAN not made by CalmWall');
                    }
                    $node->setNodes($a['fields']);
                    $mdl->serializeToConfig();
                });
                break;
            case 'vlan.del':
                $this->mutate(function () use ($a, $uuid) {
                    $mdl = new Vlan();
                    $node = $mdl->getNodeByReference('vlan.' . $a['uuid']);
                    if ($node !== null && Names::isManaged((string)$node->descr)) {
                        $mdl->vlan->del($a['uuid']);
                        $mdl->serializeToConfig();
                        RootFile::append(self::VLANS_REMOVED, $a['vlanif'] . "\n");
                    }
                    if ($uuid !== null && $this->networkField($uuid, 'vlan_uuid') === $a['uuid']) {
                        $this->linkNetwork($uuid, ['vlan_uuid' => '', 'vlan_device' => '']);
                    }
                });
                break;
            case 'vlan.configure':
                $this->configd('interface vlan configure');
                $this->registerInterfaces();
                break;

            case 'if.add':
                $this->mutate(function () use ($a, $uuid, $resolve) {
                    $mdl = new NetworkInterface();
                    $node = $mdl->interface->Add();
                    $node->setNodes(['if' => $resolve($a['device']), 'descr' => $a['descr'], 'enable' => '1',
                        'lock' => '1', 'type4' => 'staticv4', 'ipaddr' => $a['ipaddr']]);
                    $this->assertValid($mdl, $node);
                    $mdl->serializeToConfig(false, true);
                    // newer models put the identifier (optN) in the uuid attribute; else look it up by device
                    $key = (string)$node->getAttribute('uuid');
                    if (preg_match('/^(lan|wan|opt\d+)$/', $key) !== 1) {
                        $key = $this->interfaceKey((string)$resolve($a['device']));
                    }
                    $this->linkNetwork($uuid, ['interface' => $key]);
                });
                break;
            case 'if.set':
                $this->mutate(function () use ($a, $resolve) {
                    $key = $resolve($a['key']);
                    $mdl = new NetworkInterface();
                    $node = $mdl->interface->$key;
                    if ($node === null) {
                        throw new \RuntimeException("interface $key not found");
                    }
                    $this->assertDevice($node, $a);
                    $node->setNodes(array_map($resolve, $a['fields']));
                    // only the fields set here: an untouched one may not validate (a fresh LAN's IPv6 tracking)
                    $this->assertValid($mdl, $node, array_keys($a['fields']));
                    $mdl->serializeToConfig(false, true);
                });
                break;
            case 'if.del':
                $key = $a['key'];
                $this->mutate(function () use ($key, $a) {
                    $mdl = new NetworkInterface();
                    if ($mdl->interface->$key !== null) {
                        $this->assertDevice($mdl->interface->$key, $a);
                        $mdl->interface->$key->lock = '0'; // saved directly (no interface apply needed)
                        $mdl->serializeToConfig(false, true);
                    }
                });
                $this->mutate(function () use ($key, $uuid) {
                    $mdl = new NetworkInterface();
                    if ($mdl->interface->$key !== null) {
                        $mdl->interface->del($key);
                        $mdl->serializeToConfig(false, true);
                    }
                    if ($uuid !== null) {
                        $this->linkNetwork($uuid, ['interface' => '']);
                    }
                });
                break;
            case 'if.apply':
                $this->ifApply();
                break;

            case 'group.add_member':
                $this->mutate(function () use ($a, $resolve) {
                    $key = $resolve($a['key']);
                    $mdl = new Group();
                    $node = $this->findGroup($mdl);
                    if ($node === null) {
                        $node = $mdl->ifgroupentry->Add();
                        $node->setNodes(['ifname' => Names::GROUP, 'members' => $key, 'nogroup' => '1',
                            'sequence' => '0', 'descr' => Names::GROUP_DESCR]);
                    } else {
                        $members = array_filter(explode(',', (string)$node->members));
                        if (!in_array($key, $members, true)) {
                            $members[] = $key;
                        }
                        $node->members = implode(',', $members);
                    }
                    $mdl->serializeToConfig();
                });
                break;
            case 'group.del_member':
                $this->mutate(function () use ($a) {
                    $mdl = new Group();
                    $node = $this->findGroup($mdl);
                    if ($node === null) {
                        return;
                    }
                    $members = array_values(array_diff(array_filter(explode(',', (string)$node->members)), [$a['key']]));
                    if (empty($members)) {
                        if (!empty($mdl->whereUsed(Names::GROUP))) {
                            throw new \RuntimeException(sprintf('group %s is still used by rules', Names::GROUP));
                        }
                        $mdl->ifgroupentry->del($node->getAttribute('uuid'));
                    } else {
                        $node->members = implode(',', $members);
                    }
                    $mdl->serializeToConfig();
                });
                break;
            case 'group.apply':
                $this->registerInterfaces();
                $this->configd('filter reload skip_alias');
                break;

            case 'dhcp.listen_add':
            case 'dhcp.listen_del':
                $this->mutate(function () use ($a, $resolve) {
                    $key = $resolve($a['key']);
                    $mdl = new Dnsmasq();
                    $listen = array_values(array_filter(explode(',', (string)$mdl->interface)));
                    if ($a['op'] === 'dhcp.listen_add') {
                        if (empty($listen)) {
                            return; // empty = all interfaces: never restrict it
                        }
                        if (!in_array($key, $listen, true)) {
                            $listen[] = $key;
                        }
                    } else {
                        $listen = array_values(array_diff($listen, [$key]));
                        if (empty($listen)) {
                            return; // never turn a list into "all interfaces"
                        }
                    }
                    $mdl->interface = implode(',', $listen);
                    $mdl->serializeToConfig();
                });
                break;
            case 'dhcp.range_add':
                $this->mutate(function () use ($a, $uuid, $resolve) {
                    $mdl = new Dnsmasq();
                    $node = $mdl->dhcp_ranges->Add();
                    Created::add((string)$node->getAttribute('uuid'));
                    $node->setNodes(['interface' => $resolve($a['interface']), 'start_addr' => $a['start'],
                        'end_addr' => $a['end'], 'lease_time' => $a['lease'], 'domain_type' => 'range',
                        'domain' => $a['domain'] ?? '', 'description' => $a['description']]);
                    $mdl->serializeToConfig();
                    $this->linkNetwork($uuid, ['dhcp_range_uuid' => $node->getAttribute('uuid')]);
                });
                break;
            case 'dhcp.range_set':
                $this->mutate(function () use ($a, $resolve) {
                    $mdl = new Dnsmasq();
                    $node = $mdl->getNodeByReference('dhcp_ranges.' . $a['uuid']);
                    if ($node === null) {
                        throw new \RuntimeException('DHCP range not found');
                    }
                    // the setup wizard's LAN move is the one change to OPNsense's own range (the person confirmed it)
                    if (!Names::isManaged((string)$node->description) && ($a['key'] ?? '') !== 'lan:move') {
                        throw new \RuntimeException('DHCP range not made by CalmWall');
                    }
                    $map = ['interface' => 'interface', 'start' => 'start_addr', 'end' => 'end_addr',
                        'lease' => 'lease_time', 'domain' => 'domain', 'description' => 'description'];
                    $fields = [];
                    foreach ($a['fields'] as $k => $v) {
                        $fields[$map[$k]] = $resolve($v);
                    }
                    $node->setNodes($fields);
                    $mdl->serializeToConfig();
                });
                break;
            case 'dhcp.range_del':
                $this->mutate(function () use ($a, $uuid) {
                    $mdl = new Dnsmasq();
                    $node = $mdl->getNodeByReference('dhcp_ranges.' . $a['uuid']);
                    if ($node !== null && Names::isManaged((string)$node->description)) {
                        $mdl->dhcp_ranges->del($a['uuid']);
                        $mdl->serializeToConfig();
                    }
                    if ($uuid !== null && $this->networkField($uuid, 'dhcp_range_uuid') === $a['uuid']) {
                        $this->linkNetwork($uuid, ['dhcp_range_uuid' => '']);
                    }
                });
                break;
            case 'dhcp.option_add':
                $this->mutate(function () use ($a, $uuid, $resolve) {
                    $mdl = new Dnsmasq();
                    $node = $mdl->dhcp_options->Add();
                    Created::add((string)$node->getAttribute('uuid'));
                    $node->setNodes(['type' => 'set', 'option' => Facts::DNS_OPTION,
                        'interface' => $resolve($a['interface']), 'value' => $a['value'],
                        'description' => $a['description']]);
                    $mdl->serializeToConfig();
                    $this->linkNetwork($uuid, ['dhcp_option_uuid' => $node->getAttribute('uuid')]);
                });
                break;
            case 'dhcp.option_set':
                $this->mutate(function () use ($a, $resolve) {
                    $mdl = new Dnsmasq();
                    $node = $mdl->getNodeByReference('dhcp_options.' . $a['uuid']);
                    if ($node === null) {
                        throw new \RuntimeException('DHCP option not found');
                    }
                    // CalmWall changes only what it made: a link can never point it at another object
                    if (!Names::isManaged((string)$node->description)) {
                        throw new \RuntimeException('DHCP option not made by CalmWall');
                    }
                    $node->setNodes(array_map($resolve, $a['fields']));
                    $mdl->serializeToConfig();
                });
                break;
            case 'dhcp.option_del':
                $this->mutate(function () use ($a, $uuid) {
                    $mdl = new Dnsmasq();
                    $node = $mdl->getNodeByReference('dhcp_options.' . $a['uuid']);
                    if ($node !== null && Names::isManaged((string)$node->description)) {
                        $mdl->dhcp_options->del($a['uuid']);
                        $mdl->serializeToConfig();
                    }
                    if ($uuid !== null && $this->networkField($uuid, 'dhcp_option_uuid') === $a['uuid']) {
                        $this->linkNetwork($uuid, ['dhcp_option_uuid' => '']);
                    }
                });
                break;
            case 'dhcp.apply':
                $this->configd('filter reload skip_alias');
                if ((string)(new Dnsmasq())->enable === '1') {
                    $this->configd('dnsmasq restart');
                }
                break;

            case 'fw.group_ensure':
                $this->mutate(function () use ($a) {
                    $mdl = new Group();
                    $node = $this->findGroup($mdl, $a['ifname']);
                    if ($node === null) {
                        $node = $mdl->ifgroupentry->Add();
                        $node->setNodes(['ifname' => $a['ifname'], 'nogroup' => '1', 'sequence' => '0',
                            'descr' => $a['descr']]);
                    }
                    $node->members = implode(',', $a['members']);
                    $mdl->serializeToConfig();
                    $this->setManaged($a['key'], 'group', $node->getAttribute('uuid'), '', '');
                });
                break;
            case 'fw.group_del':
                $this->mutate(function () use ($a) {
                    $mdl = new Group();
                    $node = $mdl->getNodeByReference('ifgroupentry.' . $a['uuid']);
                    if ($node !== null && Names::isManaged((string)$node->descr)) {
                        if (!empty($mdl->whereUsed((string)$node->ifname))) {
                            throw new \RuntimeException(sprintf('group %s is still used by rules', (string)$node->ifname));
                        }
                        $mdl->ifgroupentry->del($a['uuid']);
                        $mdl->serializeToConfig();
                    }
                    $this->delManaged($a['key']);
                });
                break;
            case 'fw.alias_add':
            case 'fw.alias_set':
            case 'fw.rule_add':
            case 'fw.rule_set':
                $this->mutate(function () use ($a) {
                    $isRule = strpos($a['op'], 'fw.rule') === 0;
                    $fields = $this->resolveFw($a['fields']);
                    $mdl = $isRule ? new Filter() : new Alias();
                    $items = $isRule ? $mdl->rules->rule : $mdl->aliases->alias;
                    if (str_ends_with($a['op'], '_add')) {
                        $node = $items->Add();
                        Created::add((string)$node->getAttribute('uuid'));
                    } else {
                        $node = $mdl->getNodeByReference(($isRule ? 'rules.rule.' : 'aliases.alias.') . $a['uuid']);
                        if ($node === null) {
                            throw new \RuntimeException('firewall object not found');
                        }
                    }
                    $node->setNodes($fields);
                    // alias names validate against a cached list that must hold aliases added in this apply
                    \OPNsense\Firewall\Util::attachAliasObject($isRule ? new Alias() : $mdl);
                    try {
                        $this->assertValid($mdl, $node);
                    } finally {
                        \OPNsense\Firewall\Util::attachAliasObject(null);
                    }
                    $names = $isRule ? Rules::RULE_FIELDS : Rules::ALIAS_FIELDS;
                    $have = Rules::fingerprint($isRule ? Facts::ruleFields($node) : Facts::aliasFields($node), $names);
                    $mdl->serializeToConfig(false, true);
                    $this->setManaged($a['key'], $isRule ? 'rule' : 'alias', $node->getAttribute('uuid'),
                        Rules::fingerprint($fields, $names), $have);
                });
                break;
            case 'fw.alias_del':
            case 'fw.rule_del':
                $this->mutate(function () use ($a) {
                    $isRule = $a['op'] === 'fw.rule_del';
                    $mdl = $isRule ? new Filter() : new Alias();
                    $node = $mdl->getNodeByReference(($isRule ? 'rules.rule.' : 'aliases.alias.') . $a['uuid']);
                    if ($node !== null && Names::isManaged((string)$node->description)) {
                        ($isRule ? $mdl->rules->rule : $mdl->aliases->alias)->del($a['uuid']);
                        $mdl->serializeToConfig(false, true);
                    }
                    if ($a['key'] !== null) {
                        $this->delManaged($a['key']);
                    }
                });
                break;
            case 'fw.host_add':
            case 'fw.host_set':
                $this->mutate(function () use ($a) {
                    $mdl = new Dnsmasq();
                    if ($a['op'] === 'fw.host_add') {
                        $node = $mdl->hosts->Add();
                        Created::add((string)$node->getAttribute('uuid'));
                    } else {
                        $node = $mdl->getNodeByReference('hosts.' . $a['uuid']);
                        if ($node === null) {
                            throw new \RuntimeException('DHCP reservation not found');
                        }
                    }
                    $node->setNodes($a['fields']);
                    $this->assertValid($mdl, $node);
                    $have = [];
                    foreach (Rules::HOST_FIELDS as $f) {
                        $have[$f] = (string)$node->{$f};
                    }
                    $mdl->serializeToConfig(false, true);
                    $this->setManaged($a['key'], 'host', $node->getAttribute('uuid'),
                        Rules::fingerprint($a['fields'], Rules::HOST_FIELDS), Rules::fingerprint($have, Rules::HOST_FIELDS));
                });
                break;
            case 'fw.host_del':
                $this->mutate(function () use ($a) {
                    $mdl = new Dnsmasq();
                    $node = $mdl->getNodeByReference('hosts.' . $a['uuid']);
                    if ($node !== null && Names::isManaged((string)$node->descr)) {
                        $mdl->hosts->del($a['uuid']);
                        $mdl->serializeToConfig(false, true);
                    }
                    if ($a['key'] !== null) {
                        $this->delManaged($a['key']);
                    }
                });
                break;
            case 'fw.apply':
                // full reload: new aliases (tables) and NAT rules are loaded too
                $this->configd('filter reload');
                break;

            // Force DNS redirect: Destination NAT, nested source/destination
            case 'fw.nat_add':
            case 'fw.nat_set':
                $this->mutate(function () use ($a) {
                    $fields = $this->resolveFw($a['fields']);
                    $mdl = new DNat();
                    if ($a['op'] === 'fw.nat_add') {
                        $node = $mdl->rule->Add();
                        Created::add((string)$node->getAttribute('uuid'));
                    } else {
                        $node = $mdl->getNodeByReference('rule.' . $a['uuid']);
                        if ($node === null) {
                            throw new \RuntimeException('NAT rule not found');
                        }
                    }
                    $node->setNodes([
                        'disabled' => $fields['disabled'], 'interface' => $fields['interface'], 'ipprotocol' => $fields['ipprotocol'],
                        'protocol' => $fields['protocol'], 'target' => $fields['target'], 'local-port' => $fields['local_port'],
                        'pass' => $fields['pass'], 'descr' => $fields['descr'],
                        'source' => ['network' => $fields['source_network'], 'not' => $fields['source_not']],
                        'destination' => ['network' => $fields['destination_network'], 'not' => $fields['destination_not'],
                            'port' => $fields['destination_port']],
                    ]);
                    $this->assertValid($mdl, $node);
                    $have = Rules::fingerprint(Facts::natFields($node), Rules::NAT_FIELDS);
                    $mdl->serializeToConfig(false, true);
                    $this->setManaged($a['key'], 'nat', $node->getAttribute('uuid'), Rules::fingerprint($fields, Rules::NAT_FIELDS), $have);
                });
                break;
            case 'fw.nat_del':
                $this->mutate(function () use ($a) {
                    $mdl = new DNat();
                    $node = $mdl->getNodeByReference('rule.' . $a['uuid']);
                    if ($node !== null && Names::isManaged((string)$node->descr)) {
                        $mdl->rule->del($a['uuid']);
                        $mdl->serializeToConfig(false, true);
                    }
                    if ($a['key'] !== null) {
                        $this->delManaged($a['key']);
                    }
                });
                break;

            case 'fw.dot_add':
            case 'fw.dot_set':
                $this->mutate(function () use ($a) {
                    $mdl = new Unbound();
                    if ($a['op'] === 'fw.dot_add') {
                        $node = $mdl->dots->dot->Add();
                        Created::add((string)$node->getAttribute('uuid'));
                    } else {
                        $node = $mdl->getNodeByReference('dots.dot.' . $a['uuid']);
                        if ($node === null) {
                            throw new \RuntimeException('DNS over TLS server not found');
                        }
                    }
                    $node->setNodes($a['fields']);
                    $this->assertValid($mdl, $node);
                    $have = [];
                    foreach (Dns::DOT_FIELDS as $f) {
                        $have[$f] = (string)$node->{$f};
                    }
                    $mdl->serializeToConfig(false, true);
                    $this->setManaged($a['key'], 'dot', $node->getAttribute('uuid'),
                        Rules::fingerprint($a['fields'], Dns::DOT_FIELDS), Rules::fingerprint($have, Dns::DOT_FIELDS));
                });
                break;
            case 'fw.dot_del':
                $this->mutate(function () use ($a) {
                    $mdl = new Unbound();
                    $node = $mdl->getNodeByReference('dots.dot.' . $a['uuid']);
                    if ($node !== null && Names::isManaged((string)$node->description)) {
                        $mdl->dots->dot->del($a['uuid']);
                        $mdl->serializeToConfig(false, true);
                    }
                    if ($a['key'] !== null) {
                        $this->delManaged($a['key']);
                    }
                });
                break;
            case 'fw.dnsbl_add':
            case 'fw.dnsbl_set':
                $this->mutate(function () use ($a) {
                    $mdl = new Unbound();
                    if ($a['op'] === 'fw.dnsbl_add') {
                        $node = $mdl->dnsbl->blocklist->Add();
                        Created::add((string)$node->getAttribute('uuid'));
                    } else {
                        $node = $mdl->getNodeByReference('dnsbl.blocklist.' . $a['uuid']);
                        if ($node === null) {
                            throw new \RuntimeException('DNS filter not found');
                        }
                    }
                    $node->setNodes($a['fields']);
                    $this->assertValid($mdl, $node);
                    $have = Rules::fingerprint(Facts::dnsblFields($node), Filters::FIELDS);
                    $mdl->serializeToConfig(false, true);
                    $this->setManaged($a['key'], 'dnsbl', $node->getAttribute('uuid'), Rules::fingerprint($a['fields'], Filters::FIELDS), $have);
                });
                break;
            case 'fw.dnsbl_del':
                $this->mutate(function () use ($a) {
                    $mdl = new Unbound();
                    $node = $mdl->getNodeByReference('dnsbl.blocklist.' . $a['uuid']);
                    if ($node !== null && Names::isManaged((string)$node->description)) {
                        $mdl->dnsbl->blocklist->del($a['uuid']);
                        $mdl->serializeToConfig(false, true);
                    }
                    if ($a['key'] !== null) {
                        $this->delManaged($a['key']);
                    }
                });
                break;
            case 'dns.dnsbl_apply':
                // like Unbound's own "Apply" of the blocklists: the templates, then download + build
                $this->configd('template reload OPNsense/Unbound/*');
                $this->configd('unbound dnsbl', false);
                break;
            case 'dns.setting':
                $this->mutate(function () use ($a) {
                    $mdl = new Unbound();
                    $mdl->general->dnssec = $a['fields']['dnssec'];
                    $mdl->serializeToConfig(false, true);
                    $fp = Rules::fingerprint(['dnssec' => (string)$mdl->general->dnssec], ['dnssec']);
                    $this->setManaged($a['key'], 'setting', 'dnssec', Rules::fingerprint($a['fields'], ['dnssec']), $fp);
                });
                break;
            case 'dns.setting_forget':
                $this->mutate(function () use ($a) {
                    $this->delManaged($a['key']);
                });
                break;
            case 'dns.apply':
                // like Unbound's own "Apply": the templates, then a restart (only when it is enabled)
                $this->configd('template reload OPNsense/Unbound/*');
                if ((string)(new Unbound())->general->enabled === '1') {
                    $this->configd('unbound restart');
                }
                break;

            // threat protection: OPNsense's IDS settings, written like its own pages do
            case 'ids.set':
                if ($a['kind'] !== 'cron') {
                    $this->idsKeepOld();
                }
                $this->mutate(function () use ($a) {
                    [$ref, $have] = $this->idsWrite($a);
                    $names = array_keys($a['fields']);
                    $this->setManaged($a['key'], 'ids', $ref, Rules::fingerprint($a['fields'], $names), Rules::fingerprint($have, $names));
                });
                $this->idsChanged[$a['kind']] = true;
                if ($a['kind'] === 'cron') {
                    $this->cronReload();
                }
                break;
            case 'ids.unlink':
                $this->mutate(fn() => $this->delManaged($a['key']));
                break;
            case 'ids.del':
                if ($a['key'] === 'ids:cron') {
                    $this->mutate(fn() => $this->cronDel((string)$a['ref'], (string)($a['have'] ?? '')));
                    $this->cronReload();
                    break;
                }
                $this->idsKeepOld();
                $this->mutate(function () use ($a) {
                    $ids = new \OPNsense\IDS\IDS();
                    if (str_starts_with($a['key'], 'ids:file:')) {
                        $ids->getFileNode(substr($a['key'], 9))->enabled = '0';
                    } elseif (str_starts_with($a['key'], 'ids:rule:')) {
                        $ids->removeRule((string)$a['ref']);
                    } elseif (str_starts_with($a['key'], 'ids:policy')) {
                        $ids->policies->policy->del((string)$a['ref']);
                    }
                    $ids->serializeToConfig(false, true);
                    $this->delManaged($a['key']);
                });
                $this->idsChanged['file'] = true;
                break;
            case 'ids.apply':
                $this->idsApply(!empty($a['enabled']));
                break;

            // connection quality: OPNsense's gateway monitor, like its own gateway page
            case 'gw.set':
                $this->mutate(function () use ($a) {
                    $mdl = new \OPNsense\Routing\Gateways();
                    $gw = $a['gateway'];
                    $node = $gw['uuid'] !== '' ? $mdl->getNodeByReference('gateway_item.' . $gw['uuid']) : null;
                    if ($node === null && empty($a['quiet'])) {
                        // the virtual gateway of a DHCP WAN: stored with its current values, as OPNsense's page does
                        $node = $mdl->gateway_item->Add();
                        $node->setNodes(['name' => $gw['name'], 'descr' => $gw['descr'], 'interface' => 'wan', 'ipprotocol' => 'inet',
                            'gateway' => $gw['gateway'], 'defaultgw' => $gw['defaultgw'], 'priority' => $gw['priority'],
                            'weight' => $gw['weight']]);
                    }
                    if ($node !== null && empty($a['quiet'])) {
                        $node->setNodes($a['fields']);
                        $this->assertValid($mdl, $node);
                        $mdl->serializeToConfig(false, true);
                    }
                    $names = Planner::GW_FIELDS;
                    if (!empty($a['forget'])) {
                        $this->delManaged($a['key']);
                    } else {
                        $have = Rules::fingerprint(array_merge($gw, $a['fields']), $names);
                        $this->setManaged($a['key'], 'setting', $node !== null ? (string)$node->getAttribute('uuid') : 'virtual',
                            Rules::fingerprint($a['fields'], $names), $have);
                    }
                });
                break;
            case 'gw.apply':
                $this->configd('interface routes configure');
                break;

            case 'network.state':
                $this->mutate(function () use ($a, $uuid) {
                    $this->linkNetwork($uuid, ['state' => $a['state'], 'state_message' => '']);
                });
                break;
            case 'network.remove':
                $this->mutate(function () use ($uuid) {
                    $mdl = new CalmWall();
                    $mdl->networks->network->del($uuid);
                    // its exceptions and DHCP reservations go with it (their rules are already gone)
                    foreach ($mdl->exceptionsArray() as $id => $e) {
                        if ($e['from_network'] === $uuid || $e['to_network'] === $uuid) {
                            $mdl->exceptions->exception->del($id);
                        }
                    }
                    foreach ($mdl->reservationsArray() as $id => $r) {
                        if ($r['network'] === $uuid) {
                            $mdl->reservations->reservation->del($id);
                        }
                    }
                    $mdl->serializeToConfig(false, true);
                });
                break;
            default:
                throw new \RuntimeException('unknown action ' . $a['op']);
        }
    }

    /** the steps of core AssignmentController::reconfigureAction, which exists only as an HTTP action */
    private function ifApply(): void
    {
        $this->configd('interface apply');
        $config = Config::getInstance();
        $config->lock();
        try {
            self::resetFieldCaches();
            $mdl = new NetworkInterface();
            foreach ($mdl->get_if_todo() as $key => $props) {
                if (!isset($config->object()->interfaces->$key)) {
                    continue;
                }
                if (($props['pending_action'] ?? '') == 'delete') {
                    unset($config->object()->interfaces->$key);
                    continue;
                }
                $pending = $mdl->interface->$key?->toLegacy() ?? null;
                if ($pending === null) {
                    continue;
                }
                $removals = ['adv_dhcp6_config_advanced', 'adv_dhcp6_config_file_override',
                    'adv_dhcp_config_advanced', 'adv_dhcp_config_file_override'];
                foreach ($config->object()->interfaces->$key->children() as $child) {
                    if (!in_array($child->getName(), array_keys($pending))) {
                        $removals[] = $child->getName();
                    }
                }
                foreach ($removals as $remove) {
                    if (isset($config->object()->interfaces->$key->$remove)) {
                        unset($config->object()->interfaces->$key->$remove);
                    }
                }
                foreach ($pending as $akey => $avalue) {
                    $config->object()->interfaces->$key->$akey = $avalue;
                }
            }
            $config->save();
            $mdl->flush_todo();
        } finally {
            $config->unlock();
        }
        $this->configd('filter reload skip_alias');
    }

    /**
     * As core runInterfaceRegistration(): "!" flushes configd's 60 s cache, else a VLAN made seconds
     * ago is not yet a valid interface option.
     */
    private function registerInterfaces(): void
    {
        $this->configd('interface invoke registration', false);
        $this->configd('!interface list assign-opts', false);
    }

    /** @var \DOMNode|null the IDS settings before this apply, written back when Suricata rejects the new ones */
    private $idsOld = null;
    private array $idsOldLinks = [];
    /** @var array kinds of IDS objects written in this apply */
    private array $idsChanged = [];

    private function idsKeepOld(): void
    {
        if ($this->idsOld !== null) {
            return;
        }
        $node = Config::getInstance()->object()->OPNsense->IDS ?? null;
        $this->idsOld = $node !== null ? dom_import_simplexml($node)->cloneNode(true) : false;
        // CalmWall's IDS links go back with the IDS settings, or they would look like drift
        $mdl = new CalmWall();
        $this->idsOldLinks = array_filter($mdl->managedArray(), fn($k) => str_starts_with($k, 'ids:'), ARRAY_FILTER_USE_KEY);
    }

    /** one IDS object -> [ref, the fields as now stored] */
    private function idsWrite(array $a): array
    {
        $f = $a['fields'];
        switch ($a['kind']) {
            case 'general':
                $ids = new \OPNsense\IDS\IDS();
                foreach ($f as $k => $v) {
                    $ids->general->$k = $v;
                }
                $ids->serializeToConfig(false, true);
                return ['general', Facts::ids()['general']];
            case 'file':
                $ids = new \OPNsense\IDS\IDS();
                $ids->getFileNode($f['filename'])->enabled = $f['enabled'];
                $ids->serializeToConfig(false, true);
                return [$f['filename'], ['filename' => $f['filename'], 'enabled' => $f['enabled']]];
            case 'policy':
                $ids = new \OPNsense\IDS\IDS();
                $uuids = [];
                foreach (array_filter(explode(',', $f['rulesets'])) as $file) {
                    $uuids[] = $ids->getFileNode($file)->getAttribute('uuid');
                }
                $node = !empty($a['uuid']) ? $ids->getNodeByReference('policies.policy.' . $a['uuid']) : null;
                $node ??= $ids->policies->policy->Add();
                $node->setNodes(['enabled' => $f['enabled'], 'prio' => $f['prio'], 'action' => $f['action'],
                    'rulesets' => implode(',', $uuids), 'new_action' => $f['new_action'], 'description' => $f['description']]);
                $this->assertValid($ids, $node);
                $ids->serializeToConfig(false, true);
                $uuid = $node->getAttribute('uuid');
                return [$uuid, Facts::ids()['policies'][$uuid] ?? []];
            case 'rule':
                $ids = new \OPNsense\IDS\IDS();
                $rule = $f['enabled'] === '1' ? $ids->enableRule($f['sid']) : $ids->disableRule($f['sid']);
                $ids->setAction($f['sid'], $f['action']);
                $ids->serializeToConfig(false, true);
                return [$f['sid'], Facts::ids()['rules'][$f['sid']] ?? []];
            case 'cron':
                $cron = new \OPNsense\Cron\Cron();
                $node = !empty($a['uuid']) ? $cron->getNodeByReference('jobs.job.' . $a['uuid']) : null;
                $node ??= $cron->jobs->job->Add();
                $node->setNodes($f + ['origin' => 'IDS']);
                $cron->serializeToConfig(false, true);
                $uuid = $node->getAttribute('uuid');
                $ids = new \OPNsense\IDS\IDS();
                $ids->general->UpdateCron = $uuid; // OPNsense's IDS page shows and links it
                $ids->serializeToConfig(false, true);
                return [$uuid, Facts::ids()['crons'][$uuid] ?? []];
            case 'offload':
                $set = new \OPNsense\Interfaces\Settings();
                foreach ($f as $k => $v) {
                    $set->$k = $v;
                }
                $set->serializeToConfig(false, true);
                return ['offload', Facts::ids()['offload']];
        }
        throw new \RuntimeException('unknown threat protection object ' . $a['kind']);
    }

    /** OPNsense's IDS "Apply" with a "suricata -T" pre-flight: on failure the old settings go back */
    private function idsApply(bool $enabled): void
    {
        // the file first, so a failed write leaves the network ports alone; Off does not need it
        if (!SuricataInclude::sync($enabled)) {
            if ($enabled) {
                $this->idsRestoreOld();
                throw new \RuntimeException(Text::t('The Active Protection watchdog file %s could not be written, so nothing was changed.', SuricataInclude::FILE), self::UNTOUCHED);
            }
            $this->warnings[] = Text::t('The Active Protection watchdog file %s could not be removed.', SuricataInclude::FILE);
        }
        if (!empty($this->idsChanged['offload'])) {
            $this->configd('interface settings configure');
        }
        $this->configd('template reload OPNsense/IDS');
        if (!$enabled) {
            $this->configd('ids stop', false);
            RuleUpdates::running(false);
            return;
        }
        if (!empty($this->idsChanged['file'])) {
            $warned = count($this->warnings);
            $this->configd('ids update', false);
            RuleUpdates::record(count($this->warnings) === $warned ? null : (string)end($this->warnings));
        } else {
            $this->configd('ids install rules', false);
        }
        exec('/usr/bin/timeout -f 300 /usr/local/bin/suricata -T -c /usr/local/etc/suricata/suricata.yaml 2>&1', $out, $rc);
        if ($rc !== 0) {
            $this->idsRestoreOld();
            $this->configd('template reload OPNsense/IDS');
            $this->configd('ids install rules', false); // the rule files of the old settings again
            $last = trim((string)end($out));
            throw new \RuntimeException(Text::t('Suricata did not accept the new settings, so nothing was changed. %s', $last), self::UNTOUCHED);
        }
        $this->configd('ids restart');
        IdsWatch::markStarting();
        RuleUpdates::running(true);
    }

    private function cronReload(): void
    {
        $this->configd('template reload OPNsense/Cron');
        $this->configd('cron restart');
    }

    /** CalmWall's update job goes only while it is still exactly what CalmWall wrote; the link goes always */
    private function cronDel(string $uuid, string $have): void
    {
        $cron = new \OPNsense\Cron\Cron();
        $job = Facts::ids()['crons'][$uuid] ?? null;
        if ($job !== null && Rules::fingerprint($job, array_keys(\OPNsense\CalmWall\Engine\IdsRules::job(false, 0, 3))) === $have) {
            $cron->jobs->job->del($uuid);
            $cron->serializeToConfig(false, true);
            $ids = new \OPNsense\IDS\IDS();
            if ((string)$ids->general->UpdateCron === $uuid) {
                $ids->general->UpdateCron = '';
                $ids->serializeToConfig(false, true);
            }
        }
        $this->delManaged('ids:cron');
    }

    private function idsRestoreOld(): void
    {
        if (!$this->idsOld) {
            return;
        }
        $this->mutate(function () {
            $current = Config::getInstance()->object()->OPNsense->IDS;
            $dom = dom_import_simplexml($current);
            $dom->parentNode->replaceChild($dom->ownerDocument->importNode($this->idsOld, true), $dom);
        });
        $this->mutate(function () {
            $mdl = new CalmWall();
            foreach ($mdl->managed->object->iterateItems() as $uuid => $item) {
                if (str_starts_with((string)$item->key, 'ids:')) {
                    $mdl->managed->object->del($uuid);
                }
            }
            foreach ($this->idsOldLinks as $key => $l) {
                $mdl->managed->object->Add()->setNodes(['key' => $key, 'kind' => $l['kind'], 'ref' => $l['ref'],
                    'want' => $l['want'], 'have' => $l['have']]);
            }
            // the saved setting stays a pending change: the page shows the error, nothing in OPNsense changed
            $mdl->serializeToConfig(false, true);
        });
    }

    private function mutate(callable $fn): void
    {
        $config = Config::getInstance();
        $config->lock(); // reloads config.xml when not locked yet
        try {
            self::resetFieldCaches();
            $fn();
            $config->save();
        } finally {
            $config->unlock();
        }
    }

    private function warningText(): string
    {
        return implode('; ', $this->warnings);
    }

    /** $expectOk false: the step may fail (a download, an already stopped service); it is kept as a warning */
    private function configd(string $action, bool $expectOk = true): void
    {
        $answer = (string)$this->backend->configdRun($action, false, 300); // hard timeout
        $problem = in_array($action, self::OUTPUT_ACTIONS, true) ? Configd::outputProblem($action, $answer) : Configd::problem($action, $answer);
        if ($problem === null) {
            return;
        }
        if ($expectOk) {
            throw new \RuntimeException($problem);
        }
        $this->warnings[] = $problem;
        syslog(LOG_WARNING, 'calmwall: ' . $problem);
    }

    /** as the core API controllers: only messages for the changed node count */
    private function assertValid($mdl, $node, ?array $only = null): void
    {
        $messages = [];
        foreach ($mdl->performValidation() as $msg) {
            $field = substr($msg->getField(), strlen($node->__reference) + 1);
            if ($only !== null && !in_array($field, $only, true)) {
                continue;
            }
            if (strpos($msg->getField(), $node->__reference) === 0) {
                $messages[] = $msg->getField() . ': ' . $msg->getMessage();
            }
        }
        if (!empty($messages)) {
            throw new \RuntimeException(implode('; ', $messages));
        }
    }

    private function nextVlanIf(Vlan $mdl): string
    {
        // same naming as core VlanSettingsController::generateVlanIfName (vlan01, vlan02, ...)
        $id = 0;
        foreach ($mdl->vlan->iterateItems() as $node) {
            if (preg_match('/^vlan(\d+)$/', (string)$node->vlanif, $m)) {
                $id = max($id, (int)$m[1]);
            }
        }
        return sprintf('vlan0%d', $id + 1);
    }

    private function findGroup(Group $mdl, string $ifname = Names::GROUP)
    {
        foreach ($mdl->ifgroupentry->iterateItems() as $node) {
            if ((string)$node->ifname === $ifname) {
                return $node;
            }
        }
        return null;
    }

    private function networkField(?string $uuid, string $field): string
    {
        if ($uuid === null) {
            return '';
        }
        $node = (new CalmWall())->getNodeByReference('networks.network.' . $uuid);
        return $node !== null ? (string)$node->$field : '';
    }

    /** a key OPNsense gave to another interface is never touched */
    private function assertDevice($node, array $a): void
    {
        if ((string)($a['device'] ?? '') === '' || (string)$node->if !== (string)$a['device']) {
            throw new \RuntimeException('interface ' . $a['key'] . ' is no longer on device ' . ($a['device'] ?? '?'));
        }
    }

    /** runs inside mutate(), so it lands in the same save */
    private function linkNetwork(?string $uuid, array $fields): void
    {
        if ($uuid === null) {
            return;
        }
        $mdl = new CalmWall();
        $node = $mdl->getNodeByReference('networks.network.' . $uuid);
        if ($node === null) {
            return;
        }
        foreach ($fields as $k => $v) {
            $node->$k = $v;
        }
        $mdl->serializeToConfig(false, true);
    }

    /** the identifier (optN) of the interface on this device, from the configuration */
    private function interfaceKey(string $device): string
    {
        foreach (Config::getInstance()->object()->interfaces->children() as $key => $node) {
            if ((string)$node->if === $device) {
                return (string)$key;
            }
        }
        throw new \RuntimeException("no interface on device $device");
    }

    /** "@net:<uuid>" -> that network's interface, "@alias:scanners" -> the alias uuid */
    private function resolveFw(array $fields): array
    {
        $managed = (new CalmWall())->managedArray();
        foreach ($fields as $k => $v) {
            if (strpos((string)$v, '@net:') === 0) {
                $fields[$k] = $this->networkField(substr($v, 5), 'interface');
                if ($fields[$k] === '') {
                    throw new \RuntimeException("unresolved reference $v");
                }
            } elseif ($v === '@alias:scanners') {
                $fields[$k] = $managed['alias:scanners']['ref'] ?? '';
                if ($fields[$k] === '') {
                    throw new \RuntimeException('scan protection alias missing');
                }
            }
        }
        return $fields;
    }

    /** runs inside mutate(): the link lands in the same config save as the object */
    private function setManaged(string $key, string $kind, string $ref, string $want, string $have): void
    {
        $mdl = new CalmWall();
        $node = null;
        foreach ($mdl->managed->object->iterateItems() as $item) {
            if ((string)$item->key === $key) {
                $node = $item;
            }
        }
        if ($node === null) {
            $node = $mdl->managed->object->Add();
        }
        $node->setNodes(['key' => $key, 'kind' => $kind, 'ref' => $ref, 'want' => $want, 'have' => $have]);
        $mdl->serializeToConfig(false, true);
    }

    private function delManaged(string $key): void
    {
        $mdl = new CalmWall();
        foreach ($mdl->managed->object->iterateItems() as $uuid => $item) {
            if ((string)$item->key === $key) {
                $mdl->managed->object->del($uuid);
            }
        }
        $mdl->serializeToConfig(false, true);
    }

    private function setNetworkFields(string $uuid, array $fields): void
    {
        $this->mutate(function () use ($uuid, $fields) {
            $this->linkNetwork($uuid, $fields);
        });
    }
}
