<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Backups;
use OPNsense\CalmWall\Adapter\DnsTest;
use OPNsense\CalmWall\Adapter\Executor;
use OPNsense\CalmWall\Adapter\Facts;
use OPNsense\CalmWall\Adapter\Media;
use OPNsense\CalmWall\Adapter\Snapshots;
use OPNsense\CalmWall\Adapter\WizardLease;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Dns;
use OPNsense\CalmWall\Engine\Existing;
use OPNsense\CalmWall\Engine\Hardware;
use OPNsense\CalmWall\Engine\Ids;
use OPNsense\CalmWall\Engine\Ip4;
use OPNsense\CalmWall\Engine\Preflight;
use OPNsense\CalmWall\Engine\Planner;
use OPNsense\CalmWall\Engine\Setup;
use OPNsense\CalmWall\Engine\Templates;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Config;

/** Setup wizard (its answers: Engine\Setup) and the Simple / Advanced modes. */
class SetupController extends ApiControllerBase
{
    use ReadOnlyGuard;

    public function factsAction()
    {
        $mdl = new CalmWall();
        $s = $mdl->settingsArray();
        $facts = Facts::collect();
        $wanKey = 'wan';
        $home = (string)$s['trunk_interface'];
        $ports = [];
        $ether = preg_split('/\s+/', trim((string)@shell_exec('/sbin/ifconfig -l ether 2>/dev/null')), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($facts['interfaces'] as $key => $if) {
            if ($key !== $wanKey && !Setup::isPort((string)$if['if'], $ether)) {
                continue; // physical ports only (the VLANs are CalmWall's networks)
            }
            if (isset(array_column($mdl->networksArray(), 'interface', 'interface')[$key])) {
                continue;
            }
            $ports[] = ['key' => $key, 'device' => $if['if'], 'name' => $if['descr'] !== '' ? $if['descr'] : strtoupper($key),
                'role' => $key === $wanKey ? 'internet' : ($key === $home ? 'home' : ''),
                'dhcp' => $if['type4'] === 'dhcp', 'addresses' => array_map(fn($a) => $a[0] . '/' . $a[1], $if['ipv4'])];
        }
        $wan = $facts['interfaces'][$wanKey]['ipv4'] ?? [];
        $lan = Facts::lanSubnet();
        $used = array_merge($wan, $lan !== null ? [Ip4::parseCidr($lan)] : []);
        $cpu = trim((string)@shell_exec('/sbin/sysctl -n hw.model 2>/dev/null'));
        $cores = (int)trim((string)@shell_exec('/sbin/sysctl -n hw.ncpu 2>/dev/null'));
        $recommend = Hardware::recommend($cpu, $cores, (int)($facts['ram_mb'] ?? 0));
        // the answers of a first setup that is not confirmed yet, or was put back
        $last = $s['setup_state'] !== 'done' ? json_decode((string)$mdl->settings->setup_answers, true) : null;
        $kept = (string)$s['address_base'] !== '' ? (string)$s['address_base'] : (string)($last['address_base'] ?? '');
        $base = $kept === '' || Setup::baseClashes($kept, $used) || ($s['setup_state'] !== 'done' && !is_array($last))
            ? Setup::suggestBase($used) : $kept;
        return [
            'status' => 'ok',
            'setup_state' => $s['setup_state'],
            // a router set up by hand: CalmWall only looks at it (View only)
            'existing' => self::existing($mdl, $facts),
            // running from the install stick: a setup there would be gone with the next restart
            'live' => Media::live(),
            'fresh' => $s['setup_state'] !== 'done',
            // an OPNsense that cannot set an interface's address: the wizard asks for the update first
            'opnsense_too_old' => !Executor::interfaceApi(),
            'opnsense_version' => Snapshots::opnsenseVersion(),
            // the LAN on the internet side's addresses: it moves, whatever the person chooses
            'lan_forced' => ($f = Setup::lanMove(true, 'keep', $lan, $wan, $base)) !== null && $f['reason'] === 'conflict',
            'ui_mode' => $s['ui_mode'],
            'ports' => $ports,
            'lan_subnet' => $lan,
            'wan_addresses' => array_map(fn($a) => $a[0] . '/' . $a[1], $wan),
            'address_base' => $base,
            'last' => is_array($last) ? Setup::keep($last) + ['put_back' => !empty($last['put_back'])] : null,
            'card' => Setup::card($mdl->networksArray()),
            // the last screen at the new address: the wizard's answers are gone by then
            'protection' => ['ads' => (string)$s['dns_filter'] !== 'malware', 'ids' => (string)$s['ids_enabled'] === '1'],
            'networks' => array_map(fn($t) => ['id' => $t, 'name' => Templates::networkName($t),
                'tag' => \OPNsense\CalmWall\Engine\AddressPlan::TEMPLATE_TAGS[$t] ?? null,
                'exists' => in_array($t, array_column($mdl->networksArray(), 'template'), true)], Setup::OFFER),
            'recommend' => ['ids' => Setup::idsSuggestion($recommend), 'level' => $recommend['level'],
                'line' => Setup::idsSuggestion($recommend) === 'recommended'
                    ? Text::t('Your router (%s) handles this at full speed.', trim(sprintf('%d cores, %s', $cores,
                        \OPNsense\CalmWall\Engine\Filters::size((int)($facts['ram_mb'] ?? 0)))))
                    : Text::t('For your router (%s) we suggest Minimal: higher levels may slow the internet down.', trim(sprintf('%d cores, %s', $cores,
                        \OPNsense\CalmWall\Engine\Filters::size((int)($facts['ram_mb'] ?? 0)))))],
            'safety' => Ids::safetyLines(),
        ];
    }

    /** the answers as one desired state; [desired, settings', networks', facts, lanConflict] */
    private function candidate(): array
    {
        $answers = (array)$this->request->getPost('answers');
        $answers['vlans'] = in_array($answers['vlans'] ?? false, [true, 1, '1', 'true'], true);
        $answers['gateway_monitor'] = in_array($answers['gateway_monitor'] ?? false, [true, 1, '1', 'true'], true);
        $mdl = new CalmWall();
        $s = $mdl->settingsArray();
        $networks = $mdl->networksArray();
        $facts = Facts::collect();
        $wan = $facts['interfaces']['wan']['ipv4'] ?? [];
        $lan = Facts::lanSubnet();
        $d = Setup::desired($answers, $networks, array_merge($wan, $lan !== null ? [Ip4::parseCidr($lan)] : []));
        // a fresh install gets one address plan, the LAN included (or keeps it; a LAN on
        // the internet side's addresses moves anyway); an existing install never moves its LAN
        $d['lan'] = Setup::lanMove($s['setup_state'] !== 'done', (string)($answers['lan'] ?? 'plan'), $lan, $wan,
            (string)$d['settings']['address_base']);
        if ($d['lan'] !== null) {
            $d['settings']['lan_move'] = $d['lan']['to'];
        } elseif (($c = Setup::lanConflict($lan, $wan, (string)$d['settings']['address_base'], array_column($d['networks'], 'subnet'))) !== null) {
            $d['problems'][] = $c; // an existing install: CalmWall does not move it (Advanced, later)
        }
        if ($s['setup_state'] !== 'done') {
            // a fresh install: the first DNS that works, tested now (dot -> plain -> recursive); when
            // none works, Unbound stays as OPNsense set it up (recursive)
            $dns = DnsTest::find(['dot_cloudflare' => true, 'dot_quad9' => true] + $s, 300);
            if ($dns['chosen'] !== null) {
                $d['dns'] = $dns['line'];
            } else {
                $d['warnings'][] = Dns::noneBeforeApply();
            }
            $d['settings'] += ['dns_upstream' => $dns['chosen'] ?? 'recursive', 'dns_choice' => 'auto', 'dot_cloudflare' => true, 'dot_quad9' => true];
        }
        $s2 = array_merge($s, $d['settings']);
        if ($s2['trunk_interface'] !== $s['trunk_interface']) {
            if ($s['setup_state'] === 'done') {
                // after the first setup the home port is kept: the wizard's other answers still apply
                $s2['trunk_interface'] = $s['trunk_interface'];
                $d['settings']['trunk_interface'] = $s['trunk_interface'];
            } elseif (($p = Preflight::trunkProblem((string)$s2['trunk_interface'], $facts, $networks)) !== null
                || ($p = Preflight::trunkChange((string)$s['trunk_interface'], (string)$s2['trunk_interface'], $networks,
                    $this->request->getClientAddress() ?: null)) !== null) {
                $d['problems'][] = $p;
            }
        }
        if ($d['lan'] !== null && ($p = Preflight::moveGui((string)$s2['trunk_interface'], $facts['webgui'] ?? [])) !== null) {
            $d['problems'][] = $p;
        }
        $n2 = $networks;
        foreach ($d['networks'] as $i => $n) {
            $n2["new:$i"] = $n + ['type' => 'vlan', 'dns1' => '', 'dns2' => '', 'search_domain' => 'lan', 'ipv6_mode' => 'off',
                'dns_allow' => '', 'dns_block' => '', 'state' => 'pending', 'paused' => false, 'interface' => '', 'vlan_uuid' => ''];
        }
        return [$d, $s, $s2, $n2, $facts];
    }

    public function previewAction()
    {
        [$d, $s, $s2, $n2, $facts] = $this->candidate();
        $plan = Planner::plan($s2, $n2, $facts, $this->request->getClientAddress());
        foreach ($plan['errors'] as $uuid => $errors) {
            $d['problems'][] = sprintf('%s: %s', $n2[$uuid]['name'] ?? 'LAN', implode(' ', (array)$errors));
        }
        return [
            'status' => $d['problems'] === [] ? 'ok' : 'failed',
            'problems' => $d['problems'],
            'warnings' => $d['warnings'] ?? [],
            'steps' => Setup::steps($d, $s),
            'card' => $d['card'],
            'safety' => !empty($d['settings']['ids_enabled']) ? Ids::safetyLines() : [],
            'lan' => $d['lan'],
            'actions' => array_values(array_filter($plan['actions'], fn($a) => $a['op'] !== 'network.state')),
        ];
    }

    public function saveAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        if (self::existing(new CalmWall(), Facts::collect())['found'] !== []) {
            return ['status' => 'failed', 'message' => self::byHandText()];
        }
        if (Media::live()) {
            return ['status' => 'failed', 'message' => self::installFirstText()];
        }
        [$d] = $this->candidate();
        if ($d['problems'] !== []) {
            return ['status' => 'failed', 'message' => implode(' ', $d['problems'])];
        }
        if (!Backups::beforeChange()) {
            return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        Config::getInstance()->lock();
        $mdl = new CalmWall();
        foreach ($d['settings'] as $k => $v) {
            $mdl->settings->$k = is_bool($v) ? ($v ? '1' : '0') : (string)$v;
        }
        if ((string)$mdl->settings->setup_state !== 'done') {
            $mdl->settings->setup_answers = json_encode(Setup::keep((array)$this->request->getPost('answers')));
        }
        foreach ($d['networks'] as $n) {
            $node = $mdl->networks->network->Add();
            $node->setNodes(array_map(fn($v) => is_bool($v) ? ($v ? '1' : '0') : (string)$v, $n)
                + ['state' => 'pending', 'paused' => '0', 'search_domain' => 'lan']);
        }
        $messages = $mdl->performValidation();
        if ($messages->count() > 0) {
            $out = [];
            foreach ($messages as $m) {
                $out[] = $m->getField() . ': ' . $m->getMessage();
            }
            return ['status' => 'failed', 'message' => implode(' ', $out)];
        }
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        return ['status' => 'ok', 'card' => $d['card']];
    }

    public function modeAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $mode = (string)$this->request->getPost('ui_mode') === 'advanced' ? 'advanced' : 'simple';
        Config::getInstance()->lock();
        $mdl = new CalmWall();
        $mdl->settings->ui_mode = $mode;
        if ((string)$mdl->settings->simple_offer === 'show') {
            $mdl->settings->simple_offer = 'dismissed';
        }
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        return ['status' => 'ok', 'ui_mode' => $mode];
    }

    /** "Just look" on a router set up by hand: never switched back; only CalmWall's own settings change */
    public function lookAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        Config::getInstance()->lock();
        try {
            $mdl = new CalmWall();
            if ((string)$mdl->settings->setup_state === 'done' || self::existing($mdl, Facts::collect())['found'] === []) {
                return ['status' => 'failed', 'message' => Text::t('CalmWall set up this router, so it manages it.')];
            }
            $mdl->settings->mode = 'view';
            $mdl->serializeToConfig();
            Config::getInstance()->save();
        } finally {
            Config::getInstance()->unlock();
        }
        return ['status' => 'ok', 'mode' => 'view'];
    }

    /** what this router has that CalmWall did not make, while CalmWall has not set anything up here */
    private static function existing(CalmWall $mdl, array $facts): array
    {
        $calmWall = (string)$mdl->settings->setup_state === 'done' || $mdl->managedArray() !== []
            || (string)$mdl->settings->setup_answers !== '' || is_file(\OPNsense\CalmWall\Adapter\SetupLast::FILE);
        return Existing::found($facts, $calmWall);
    }

    private static function installFirstText(): string
    {
        return Text::t('OPNsense is running from the install stick. Install it first, then set up CalmWall.');
    }

    private static function byHandText(): string
    {
        return Text::t('CalmWall can manage a router it set up itself. For this one it shows what you have.');
    }

    public function moveAction()
    {
        return Backups::call('lan_move_state');
    }

    /** start cannot cut access (only the lease time changes), so no confirm window; a no-op on an existing install */
    public function leaseAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $start = (string)$this->request->getPost('action') === 'start';
        if ($start && self::existing(new CalmWall(), Facts::collect())['found'] !== []) {
            return ['status' => 'failed', 'message' => self::byHandText()];
        }
        if ($start && Media::live()) {
            return ['status' => 'failed', 'message' => self::installFirstText()];
        }
        return ['status' => 'ok', 'changed' => $start ? WizardLease::start() : WizardLease::settle(true)];
    }

    public function offerAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        Config::getInstance()->lock();
        $mdl = new CalmWall();
        $mdl->settings->simple_offer = 'dismissed';
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        return ['status' => 'ok'];
    }
}
