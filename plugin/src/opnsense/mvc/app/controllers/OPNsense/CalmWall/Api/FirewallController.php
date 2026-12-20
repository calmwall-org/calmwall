<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Api;

use OPNsense\CalmWall\Adapter\Backups;
use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Facts;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\AccessMap;
use OPNsense\CalmWall\Engine\DeviceName;
use OPNsense\CalmWall\Engine\Health;
use OPNsense\CalmWall\Engine\Devices;
use OPNsense\CalmWall\Engine\Ip4;
use OPNsense\CalmWall\Engine\Planner;
use OPNsense\CalmWall\Engine\Services;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;

/** Firewall page: access map and exceptions; saving does not apply; the app then runs networks/apply */
class FirewallController extends ApiControllerBase
{
    use ApplyAfterSave;

    use ReadOnlyGuard;

    public function mapAction()
    {
        $mdl = new CalmWall();
        $map = AccessMap::build($mdl->settingsArray(), $mdl->networksArray());
        $facts = Facts::collect();
        $plan = Planner::plan($mdl->settingsArray(), $mdl->networksArray(), $facts);
        $drifted = array_keys($plan['rule_drift']);
        foreach ($map['rows'] as &$row) {
            foreach ($row['cells'] as &$cell) {
                // a rule behind this box was changed in OPNsense: the box shows CalmWall's settings, not what happens
                if (array_intersect($cell['keys'], $drifted) !== []) {
                    $cell['drifted'] = true;
                    $cell['note'] = Text::t('Changed in OPNsense, so this may not be what happens. Repair on the Health page.');
                }
                $cell['rules'] = [];
                foreach ($cell['keys'] as $key) {
                    $ref = $facts['managed'][$key]['ref'] ?? null;
                    if ($ref !== null && isset($facts['fw_rules'][$ref])) {
                        $cell['rules'][] = ['uuid' => $ref, 'description' => $facts['fw_rules'][$ref]['description']];
                    }
                }
                unset($cell['keys']);
            }
        }
        $map['manual_rules'] = $facts['manual_rules'] ?? [];
        $map['manual_aliases'] = $facts['other']['aliases'] ?? [];
        $map['open_inbound'] = Health::openToInternet($facts['inbound'] ?? [], $facts);
        // rules CalmWall would write now (a new version's rules, a changed list): applied from the bar
        $map['rules_update'] = ($mdl->settingsArray()['setup_state'] ?? '') === 'done'
            ? count(array_filter($plan['actions'], fn($a) => str_starts_with($a['op'], 'fw.') && $a['op'] !== 'fw.apply')) : 0;
        return $map;
    }

    public function exceptionsAction()
    {
        $mdl = new CalmWall();
        $networks = $mdl->networksArray();
        $name = fn(string $ref) => $ref === 'lan' ? 'LAN' : ($networks[$ref]['name'] ?? '?');
        $exceptions = $mdl->exceptionsArray();
        // "Main → NAS (10.42.10.20)": the reservation name, else the lease hostname
        $deviceNames = [];
        if (!empty(array_filter($exceptions, fn($e) => $e['from_device'] !== '' || $e['to_device'] !== ''))) {
            foreach ($this->leases() as $l) {
                if (($l['hostname'] ?? '*') !== '*' && ($l['hostname'] ?? '') !== '') {
                    $deviceNames[(string)$l['address']] = DeviceName::clean((string)$l['hostname']);
                }
            }
            foreach ($mdl->reservationsArray() as $r) {
                if ($r['name'] !== '') {
                    $deviceNames[$r['ip']] = DeviceName::clean($r['name']);
                }
            }
        }
        $side = fn(string $ip, string $ref) => $ip === ''
            ? $name($ref)
            : (isset($deviceNames[$ip]) ? Text::t('%s (%s)', $deviceNames[$ip], $ip) : Text::t('%s in %s', $ip, $name($ref)));
        $rows = [];
        foreach ($exceptions as $uuid => $e) {
            $from = $side($e['from_device'], $e['from_network']);
            $to = $side($e['to_device'], $e['to_network']);
            $rows[] = array_merge(['uuid' => $uuid, 'from_name' => $from, 'to_name' => $to,
                'service_name' => $e['service'] === 'custom'
                    ? Text::t('%s port %s', strtoupper(str_replace('_', '+', $e['protocol'])), $e['ports'])
                    : Services::name($e['service']),
                'text' => Text::t('%s → %s: %s', $from, $to, $e['service'] === 'custom' ? $e['ports'] : Services::shortName($e['service']))], $e);
        }
        $services = [];
        foreach (array_merge(array_keys(Services::PRESETS), ['custom']) as $id) {
            $services[] = ['id' => $id, 'name' => Services::name($id)];
        }
        $networkList = [['uuid' => 'lan', 'name' => 'LAN']];
        foreach ($networks as $uuid => $net) {
            $networkList[] = ['uuid' => $uuid, 'name' => $net['name'], 'subnet' => $net['subnet']];
        }
        return ['exceptions' => $rows, 'services' => $services, 'networks' => $networkList];
    }

    /** devices seen in a CalmWall network or the LAN, never the router itself */
    public function devicesAction()
    {
        $mdl = new CalmWall();
        $nets = [];
        $own = [];
        $leaseTimes = [];
        foreach ($mdl->networksArray() as $uuid => $net) {
            if (($parsed = Ip4::parseCidr($net['subnet'])) !== null) {
                $nets[$uuid] = $parsed;
                $leaseTimes[$uuid] = (int)$net['dhcp_lease'];
            }
            $own[] = $net['gateway'];
        }
        if (($lan = $this->lanNet()) !== null) {
            $nets['lan'] = $lan;
        }
        foreach (Facts::collect()['interfaces'] as $iface) {
            foreach ($iface['ipv4'] as [$addr]) {
                $own[] = $addr;
            }
        }
        $backend = new Backend();
        $arp = json_decode((string)$backend->configdRun('interface list arp json'), true);
        $macdb = null;
        // the IEEE OUI list that ships with OPNsense; loaded only for a MAC the ARP table did not name
        $vendorOf = function (string $mac) use ($backend, &$macdb): string {
            if ($macdb === null) {
                $macdb = json_decode((string)$backend->configdRun('interface list macdb json'), true) ?: [];
            }
            return (string)($macdb[strtoupper(substr(str_replace(':', '', $mac), 0, 6))] ?? '');
        };
        return ['devices' => Devices::list($nets, $this->leases(), is_array($arp) ? $arp : [], $own, $leaseTimes,
            array_values($mdl->reservationsArray()), time(), $vendorOf)];
    }

    private function leases(): array
    {
        $records = json_decode((string)(new Backend())->configdRun('dnsmasq list leases'), true)['records'] ?? [];
        return is_array($records) ? $records : [];
    }

    public function addExceptionAction()
    {
        return $this->saveAndApply(fn() => $this->addException(), fn($a) => ($a['result'] ?? '') === 'saved');
    }

    private function addException(): array
    {
        if (!$this->request->isPost()) {
            return ['result' => 'failed'];
        }
        $e = array_merge(['enabled' => '1', 'from_device' => '', 'to_device' => '', 'protocol' => 'tcp', 'ports' => '', 'note' => ''],
            array_map('strval', (array)$this->request->getPost('exception')));
        $mdl = new CalmWall();
        $errors = Services::validate($e, $mdl->networksArray(), $this->lanNet());
        if (!empty($errors)) {
            $validations = [];
            foreach ($errors as $field => $message) {
                $validations["exception.$field"] = $message;
            }
            return ['result' => 'failed', 'validations' => $validations];
        }
        if (!Backups::beforeChange()) {
            return ['result' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        $uuid = null;
        $config = Config::getInstance();
        $config->lock();
        try {
            $mdl = new CalmWall();
            $node = $mdl->exceptions->exception->Add();
            $node->setNodes(array_intersect_key($e, array_flip(['enabled', 'from_network', 'from_device', 'to_network',
                'to_device', 'service', 'protocol', 'ports', 'note'])));
            // a device picked from the DHCP leases keeps its address
            foreach (['from', 'to'] as $side) {
                $mac = strtolower((string)$this->request->getPost("{$side}_mac"));
                if ($e["{$side}_device"] !== '' && preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/', $mac) &&
                    !in_array($mac, array_column($mdl->reservationsArray(), 'mac'), true)) {
                    $res = $mdl->reservations->reservation->Add();
                    $res->setNodes(['network' => $e["{$side}_network"], 'mac' => $mac, 'ip' => $e["{$side}_device"],
                        'name' => DeviceName::stored((string)$this->request->getPost("{$side}_name"))]); // the device chose it
                }
            }
            $result = $mdl->performValidation();
            if (count($result) > 0) {
                return ['result' => 'failed', 'message' => (string)$result[0]->getMessage()];
            }
            $mdl->serializeToConfig(false, true);
            $config->save();
            $uuid = $node->getAttribute('uuid');
        } finally {
            $config->unlock();
        }
        return ['result' => 'saved', 'uuid' => $uuid];
    }

    public function delExceptionAction()
    {
        return $this->saveAndApply(fn() => $this->delException(), fn($a) => ($a['result'] ?? '') === 'deleted');
    }

    private function delException(): array
    {
        if (!$this->request->isPost()) {
            return ['result' => 'failed'];
        }
        // several at once ("Back to the default" of one box): one save, one apply
        $uuids = array_values(array_unique(array_map('strval', (array)($this->request->getPost('uuids') ?: [$this->request->getPost('uuid')]))));
        $keep = (string)$this->request->getPost('keep_reservation') !== '0';
        if (!Backups::beforeChange()) {
            return ['result' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        $config = Config::getInstance();
        $config->lock();
        try {
            $mdl = new CalmWall();
            $all = $mdl->exceptionsArray();
            if (array_diff($uuids, array_keys($all)) !== []) {
                return ['result' => 'failed', 'message' => Text::t('This exception does not exist (any more).')];
            }
            $gone = array_intersect_key($all, array_flip($uuids));
            foreach ($uuids as $uuid) {
                $mdl->exceptions->exception->del($uuid);
            }
            if (!$keep) {
                $all = array_diff_key($all, $gone);
                $stillUsed = array_merge(array_column($all, 'from_device'), array_column($all, 'to_device'));
                $devices = array_merge(array_column($gone, 'from_device'), array_column($gone, 'to_device'));
                foreach ($mdl->reservationsArray() as $rid => $r) {
                    if (in_array($r['ip'], $devices, true) && !in_array($r['ip'], $stillUsed, true)) {
                        $mdl->reservations->reservation->del($rid);
                    }
                }
            }
            $mdl->serializeToConfig(false, true);
            $config->save();
        } finally {
            $config->unlock();
        }
        return ['result' => 'deleted'];
    }

    private function lanNet(): ?array
    {
        $settings = (new CalmWall())->settingsArray();
        $iface = Facts::collect()['interfaces'][$settings['trunk_interface']] ?? null;
        foreach ($iface['ipv4'] ?? [] as [$addr, $bits]) {
            return [Ip4::network($addr, (int)$bits), (int)$bits, $addr];
        }
        return null;
    }
}
