<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Api;

use OPNsense\CalmWall\Adapter\Backups;
use OPNsense\Base\ApiMutableModelControllerBase;
use OPNsense\CalmWall\Adapter\Facts;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\AddressPlan;
use OPNsense\CalmWall\Engine\Describe;
use OPNsense\CalmWall\Engine\Health;
use OPNsense\CalmWall\Engine\Ip4;
use OPNsense\CalmWall\Engine\Names;
use OPNsense\CalmWall\Engine\Planner;
use OPNsense\CalmWall\Engine\Preflight;
use OPNsense\CalmWall\Engine\Services;
use OPNsense\CalmWall\Engine\Templates;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;
use OPNsense\CalmWall\Engine\Secrets;

/**
 * add/set/del change only the desired state (CalmWall model); "apply" runs the engine through
 * configd (scripts/calmwall/apply.php), "plan" is its dry run
 */
class NetworksController extends ApiMutableModelControllerBase
{
    use ApplyAfterSave;

    use ReadOnlyGuard;

    protected static $internalModelName = 'calmwall';
    protected static $internalModelClass = 'OPNsense\CalmWall\CalmWall';

    /** what a caller may send: the network's own fields, never a link to an OPNsense object or a state */
    public static function formFields($posted): array
    {
        return is_array($posted) ? array_intersect_key($posted, array_flip(array_diff(CalmWall::NETWORK_FIELDS, CalmWall::KEPT_FIELDS))) : [];
    }

    public function searchAction()
    {
        $result = $this->searchBase(
            'networks.network',
            array_merge(['name', 'tag', 'subnet', 'gateway', 'dhcp_enabled', 'access_level', 'template', 'interface',
                'vlan_device', 'state', 'state_message', 'paused'], Templates::TOGGLES),
            'name'
        );
        foreach ($result['rows'] as &$row) {
            $row['paused'] = (string)($row['paused'] ?? '0') === '1';
            $row = array_merge($row, self::meta($row));
        }
        unset($row);
        usort($result['rows'], [CalmWall::class, 'byName']);
        // the LAN is the first row of every list of networks; not a CalmWall network
        $lan = Config::getInstance()->object()->interfaces->lan ?? null;
        $ip = $lan !== null ? (string)$lan->ipaddr : '';
        $mdl = $this->getModel();
        $s = $mdl->settingsArray();
        // the sentence says what CalmWall's rules do: none in View only or before the first setup
        $managed = !CalmWall::viewOnly() && ($s['setup_state'] ?? '') === 'done';
        $result['lan'] = ['name' => Text::t('LAN'), 'access' => 'trusted', 'template_name' => Templates::name('trusted'),
            'access_summary' => $managed ? \OPNsense\CalmWall\Engine\AccessMap::lanSummary($s, $mdl->networksArray()) : '',
            'subnet' => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                ? Ip4::network($ip, (int)$lan->subnet) . '/' . (int)$lan->subnet : ''];
        return $result;
    }

    /**
     * GET networks/info/{uuid}: plain values (no OPNsense option lists) + plain-language meta,
     * for the CalmWall app and any other API client
     */
    public function infoAction($uuid = null)
    {
        $node = $uuid !== null ? $this->getModel()->getNodeByReference('networks.network.' . $uuid) : null;
        if ($node === null) {
            return ['result' => 'not found'];
        }
        $net = CalmWall::nodeToArray($node);
        // interface name in OPNsense (read only, shown under Advanced)
        $facts = Facts::collect();
        $all = $this->getModel()->networksArray();
        $slug = Names::assignSlugs($all, $facts)[$uuid] ?? '';
        // "Active Protection ✓" on the network page
        $settings = $this->getModel()->settingsArray();
        $watch = json_decode(trim((string)(new \OPNsense\Core\Backend())->configdRun('calmwall ids_status', false, 20)), true);
        $state = \OPNsense\CalmWall\Engine\IdsStatus::view($settings, $watch['watch'] ?? [], time())['state'];
        $ids = array_column(\OPNsense\CalmWall\Engine\Ids::coverage($settings, $all, $facts, $state), null, 'uuid')[$uuid] ?? null;
        return ['network' => array_merge(['uuid' => $uuid, 'slug' => $slug,
            // the same list as the Overview's count and "Who is online"
            'devices' => count(array_filter(\OPNsense\CalmWall\Adapter\Stats::online(false), fn($d) => $d['network'] === $uuid && $d['online'])),
            'ids' => $ids !== null ? array_intersect_key($ids, array_flip(['tone', 'checked', 'line', 'short'])) : null,
            // the level in use: the network's own, or the router-wide one it follows
            'dns_filter_in_use' => $level = (string)\OPNsense\CalmWall\Engine\Filters::effective($net, $settings)['dns_filter'],
            'dns_count' => ($count = self::dnsCount($net, $level, $settings, $all, $facts))[0],
            'dns_count_pending' => $count['pending']],
            $net, self::meta($net))];
    }

    /** its Kids lists or own exceptions make its own list, so its number can differ from the DNS page's */
    private static function dnsCount(array $net, string $level, array $settings, array $all, array $facts): array
    {
        $with = ($net['template'] ?? '') === 'kids' ? 'kids'
            : (!empty($net['dns_own']) && \OPNsense\CalmWall\Engine\Filters::domains((string)$net['dns_allow']) !== [] ? 'exceptions' : '');
        return \OPNsense\CalmWall\Adapter\Dnsbl::countLines([[$level !== 'off' ? (string)$net['subnet'] : null, $with]],
            Planner::filterSources($settings, $all, $facts));
    }

    private static function meta(array $net): array
    {
        return [
            'access_summary' => Templates::summary($net),
            'level_changes' => Templates::levelChangeLines($net),
            'template_name' => Templates::name((string)($net['template'] ?? '')),
            'template_changed' => Templates::isChanged($net),
            'level_name' => Templates::levelName((string)($net['access_level'] ?? '')),
        ];
    }

    public function getAction($uuid = null)
    {
        $result = $this->getBase('network', 'networks.network', $uuid);
        if ($uuid === null && isset($result['network'])) {
            foreach ($this->suggestion() as $field => $value) {
                if ($value !== null && isset($result['network'][$field]) && !is_array($result['network'][$field])) {
                    $result['network'][$field] = (string)$value;
                }
            }
        }
        return $result;
    }

    /** suggested tag, subnet, gateway and DHCP range for a new network */
    public function suggestAction()
    {
        $facts = Facts::collect();
        return array_merge(['address_base' => (string)$this->getModel()->settings->address_base,
            // the network page says "nobody on the internet can connect" only when that is so
            'open_inbound' => Health::openToInternet($facts['inbound'] ?? [], $facts)], $this->suggestion());
    }

    public function addAction()
    {
        return $this->saveAndApply(fn() => $this->addNetwork(), fn($a) => ($a['result'] ?? '') === 'saved');
    }

    private function addNetwork(): array
    {
        if (!$this->request->isPost() || !$this->request->hasPost('network')) {
            return ['result' => 'failed'];
        }
        if (!Backups::beforeChange()) {
            return ['result' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        Config::getInstance()->lock();
        $node = $this->getModel()->networks->network->Add();
        $node->setNodes($this->withTemplateDefaults(self::formFields($this->request->getPost('network')), true));
        $overlay = array_fill_keys(CalmWall::LINK_FIELDS, '');
        $overlay['state'] = 'pending';
        $overlay['paused'] = '0';
        $node->setNodes($overlay);
        $result = $this->validate($node, 'network');
        if (!empty($result['validations'])) {
            $result['result'] = 'failed';
            return $result;
        }
        $this->save(false, true);
        return ['result' => 'saved', 'uuid' => $node->getAttribute('uuid')];
    }

    /** live pre-flight for a form state; nothing is saved */
    public function checkAction()
    {
        [$node, $result] = $this->candidate();
        if ($node === null) {
            return $result;
        }
        return empty($result['validations']) ? ['result' => 'ok'] : $result;
    }

    /** "What will be done in OPNsense" for a form state or a delete, by the same planner as apply; nothing is saved */
    public function previewAction()
    {
        [$node, $result] = $this->candidate();
        if ($node === null || !empty($result['validations'])) {
            return $result;
        }
        $uuid = $node->getAttribute('uuid');
        $mdl = $this->getModel();
        $networks = $mdl->networksArray();
        $deleting = $this->request->getPost('delete') === '1';
        // allow/block changes as plain steps, against the saved network
        $saved = (new \OPNsense\CalmWall\CalmWall())->networksArray()[$uuid] ?? [];
        $settings = $mdl->settingsArray();
        $F = \OPNsense\CalmWall\Engine\Filters::class;
        // the lists the network uses, its own or the router-wide ones
        $listSteps = $deleting ? [] : $F::listSteps((string)$networks[$uuid]['name'],
            $saved === [] ? [] : $F::effective($saved, $settings), $F::effective($networks[$uuid], $settings));
        $ownSteps = [];
        if (!$deleting && $saved !== [] && !empty($saved['dns_own']) !== !empty($networks[$uuid]['dns_own'])) {
            $ownSteps[] = !empty($networks[$uuid]['dns_own'])
                ? Text::t('DNS filter: own settings for this network (%s)', $F::levelName((string)$networks[$uuid]['dns_filter']))
                : Text::t('DNS filter: use the router-wide settings (%s)', $F::levelName((string)($settings['dns_filter'] ?? $F::DEFAULT)));
        }
        $networks[$uuid]['state'] = $deleting ? 'deleting' : 'pending';
        $facts = Facts::collect();
        $plan = Planner::plan($settings, $networks, $facts, $this->request->getClientAddress());
        if (!empty($plan['errors'][$uuid])) {
            return ['result' => 'failed', 'message' => implode(' ', $plan['errors'][$uuid])];
        }
        // this network's actions, and firewall rules of other networks it affects (protection)
        $actions = array_values(array_filter($plan['actions'], fn($a) => ($a['network'] ?? null) === $uuid ||
            in_array($uuid, $a['about'] ?? [], true)));
        $trunkDev = $facts['interfaces'][$settings['trunk_interface']]['if'] ?? '';
        $notes = [Text::t('You can undo this change on the Backups page.')];
        return [
            'result' => 'ok',
            // removed together with a deleted network: listed before the user confirms
            'removed' => $this->request->getPost('delete') === '1' ? self::removedWith($uuid, $mdl, $networks) : null,
            'steps' => array_merge($deleting ? [] : Templates::typeSteps($saved, $networks[$uuid]), $ownSteps, $listSteps,
                Describe::steps($actions, $uuid, $networks[$uuid], $trunkDev)),
            // live "Access: ..." line of the form, from the toggles as they are in the form
            'access_summary' => Templates::summary($networks[$uuid]),
            'level_changes' => Templates::levelChangeLines($networks[$uuid]),
            'template_changed' => Templates::isChanged($networks[$uuid]),
            // "Own settings for this network use about +X MB of memory"
            'dns_own_line' => $deleting ? '' : self::ownCost($uuid, $networks, $settings, $facts),
            'notes' => $notes,
            'actions' => array_values(array_filter($actions, fn($a) => $a['op'] !== 'network.state')),
        ];
    }

    /**
     * what "Own DNS filter settings" costs this network: the memory of the DNS filter policies with
     * them minus without them (measured numbers; shared lists count once); empty when it is off
     */
    private static function ownCost(string $uuid, array $networks, array $settings, array $facts): string
    {
        $F = \OPNsense\CalmWall\Engine\Filters::class;
        if (empty($networks[$uuid]['dns_own']) || !$F::hasRouterWide($settings)) {
            return '';
        }
        $with = $F::memoryMb($F::desired(Planner::filterSources($settings, $networks, $facts)));
        $networks[$uuid]['dns_own'] = false;
        $without = $F::memoryMb($F::desired(Planner::filterSources($settings, $networks, $facts)));
        $mb = $with - $without;
        return $mb > 0 ? Text::t('Own settings for this network use about +%s of memory.', $F::size($mb))
            : Text::t('Own settings for this network need no extra memory: the same lists are already loaded.');
    }

    /** exceptions and device reservations that go away with network $uuid (Executor network.remove) */
    private static function removedWith(string $uuid, CalmWall $mdl, array $networks): array
    {
        $resName = [];
        foreach ($mdl->reservationsArray() as $r) {
            $resName[$r['ip']] = $r['name'];
        }
        $side = function (string $ref, string $device) use ($networks, $resName): string {
            if ($device !== '') {
                return ($resName[$device] ?? '') !== '' ? Text::t('%s (%s)', $resName[$device], $device) : $device;
            }
            return $ref === 'lan' ? 'LAN' : (string)($networks[$ref]['name'] ?? '?');
        };
        $exceptions = [];
        foreach ($mdl->exceptionsArray() as $e) {
            if ($e['from_network'] === $uuid || $e['to_network'] === $uuid) {
                $service = $e['service'] === 'custom' ? Text::t('port %s', $e['ports']) : Services::shortName($e['service']);
                $exceptions[] = Text::t('%s → %s (%s)', $side($e['from_network'], $e['from_device']),
                    $side($e['to_network'], $e['to_device']), $service);
            }
        }
        $reservations = [];
        foreach ($mdl->reservationsArray() as $r) {
            if ($r['network'] === $uuid) {
                $reservations[] = $r['name'] !== '' ? Text::t('%s (%s)', $r['name'], $r['ip']) : $r['ip'];
            }
        }
        return ['exceptions' => $exceptions, 'reservations' => $reservations];
    }

    /** build the network a form describes inside the (unsaved) model and validate it */
    private function candidate(): array
    {
        if (!$this->request->isPost()) {
            return [null, ['result' => 'failed']];
        }
        $uuid = (string)$this->request->getPost('uuid');
        $data = self::formFields($this->request->getPost('network'));
        $mdl = $this->getModel();
        if ($uuid !== '') {
            $node = $mdl->getNodeByReference('networks.network.' . $uuid);
            if ($node === null) {
                return [null, ['result' => 'failed', 'message' => Text::t('Network not found.')]];
            }
            $node->setNodes($this->withTemplateDefaults($data, false));
        } else {
            $node = $mdl->networks->network->Add();
            $node->setNodes($this->withTemplateDefaults($data, true));
        }
        if ($this->request->getPost('delete') === '1') {
            return [$node, ['result' => 'ok']];
        }
        return [$node, $this->validate($node, 'network')];
    }

    /** new networks: fill level and toggles from the template where the request does not set them */
    private function withTemplateDefaults(array $data, bool $isNew): array
    {
        $template = (string)($data['template'] ?? '');
        if (!$isNew || $template === '') {
            return $data; // edits: the form sends the full state, no hidden changes
        }
        $defaults = [];
        foreach (Templates::defaults($template) as $field => $value) {
            $defaults[$field] = is_bool($value) ? ($value ? '1' : '0') : $value;
        }
        return array_merge($defaults, $data);
    }

    public function setAction($uuid = null)
    {
        return $this->saveAndApply(fn() => $this->setNetwork($uuid), fn($a) => ($a['result'] ?? '') === 'saved');
    }

    private function setNetwork($uuid): array
    {
        if (!$this->request->isPost()) {
            return ['result' => 'failed'];
        }
        $node = $uuid !== null ? $this->getModel()->getNodeByReference('networks.network.' . $uuid) : null;
        if ($node === null) {
            return ['result' => 'failed', 'message' => Text::t('Network not found.')];
        }
        if ((string)$node->state === 'deleting') {
            return ['result' => 'failed', 'message' => Text::t('This network is being deleted.')];
        }
        $overlay = [];
        // setBase takes the posted fields itself: the links and the kept fields are put back as stored
        foreach (array_merge(CalmWall::LINK_FIELDS, CalmWall::KEPT_FIELDS) as $field) {
            $overlay[$field] = (string)$node->$field;
        }
        $overlay['state'] = 'pending';
        $overlay['state_message'] = '';
        if (!Backups::beforeChange()) {
            return ['result' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        return $this->setBase('network', 'networks.network', $uuid, $overlay);
    }

    public function delAction($uuid = null)
    {
        return $this->saveAndApply(fn() => $this->delNetwork($uuid), fn($a) => ($a['result'] ?? '') === 'deleted');
    }

    private function delNetwork($uuid): array
    {
        if (!$this->request->isPost()) {
            return ['result' => 'failed'];
        }
        if (!Backups::beforeChange()) {
            return ['result' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        Config::getInstance()->lock();
        try {
            return $this->markDeleted($uuid);
        } finally {
            Config::getInstance()->unlock();
        }
    }

    private function markDeleted(?string $uuid): array
    {
        $mdl = $this->getModel();
        $node = $uuid !== null ? $mdl->getNodeByReference('networks.network.' . $uuid) : null;
        if ($node === null) {
            return ['result' => 'not found'];
        }
        $net = CalmWall::nodeToArray($node);
        if ($net['vlan_uuid'] === '' && $net['interface'] === '' && $net['dhcp_range_uuid'] === '') {
            // never applied: nothing exists in OPNsense yet
            $mdl->networks->network->del($uuid);
            $this->save(false, true);
            return ['result' => 'deleted'];
        }
        $errors = Preflight::forDelete(
            $uuid,
            $mdl->networksArray(),
            $mdl->settingsArray(),
            Facts::collect(),
            $this->request->getClientAddress()
        );
        if (!empty($errors)) {
            return ['result' => 'failed', 'message' => implode(' ', $errors)];
        }
        $node->state = 'deleting';
        $node->state_message = '';
        $this->save(false, true);
        return ['result' => 'deleted'];
    }

    public function applyAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $result = $this->engine('apply', 600);
        if (($result['status'] ?? '') !== 'ok') {
            // shown by the standard apply button
            $result['status_msg'] = $result['message'] ?? implode("\n", array_values($result['errors'] ?? []));
        }
        return $result;
    }

    /**
     * POST networks/end_again: "End open connections again" where an apply or stop said that some
     * could not be ended; only ends connections the rules in place already block
     */
    public function endAgainAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $out = trim((string)(new Backend())->configdRun('calmwall end_again', false, 120));
        $result = json_decode($out, true);
        return is_array($result) ? $result : ['status' => 'error', 'message' => Text::t('The CalmWall engine did not answer: %s', Secrets::said((string)$out))];
    }

    /** the backup is taken before the setting is saved, so Undo brings back both */
    public function ipv6OffAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $r = $this->saveAndApply(function () {
            if (!Backups::beforeChange()) {
                return ['status' => 'failed', 'status_msg' => Text::t('No backup could be made, so nothing was saved.')];
            }
            Config::getInstance()->lock();
            $mdl = $this->getModel();
            $mdl->settings->lan_ipv6_off = '1';
            $mdl->serializeToConfig();
            Config::getInstance()->save();
            return ['status' => 'ok'];
        }, fn($a) => $a['status'] === 'ok', true);
        return $r['apply'] ?? $r;
    }

    public function planAction()
    {
        return $this->engine('plan', 120);
    }

    /**
     * GET networks/repair_preview: CalmWall rules changed or deleted outside CalmWall, and what
     * Repair would do; nothing is changed
     */
    public function repairPreviewAction()
    {
        $mdl = $this->getModel();
        $settings = $mdl->settingsArray();
        $networks = $mdl->networksArray();
        $facts = Facts::collect();
        $plan = Planner::plan($settings, $networks, $facts, $this->request->getClientAddress(), true);
        $fixes = array_values(array_filter($plan['actions'], fn($a) => in_array($a['op'], ['fw.rule_add', 'fw.rule_set',
            'fw.alias_add', 'fw.alias_set'], true)));
        $plain = Planner::plan($settings, $networks, $facts);
        $drift = $plain['rule_drift'];
        $steps = [];
        if (($gaps = Planner::protectionGaps($plain, $networks)) !== []) {
            $steps[] = Text::t('Block the internet again in: %s (its Emergency stop or Pause rule is missing)', implode(', ', $gaps));
        }
        foreach ($plain['drift'] as $uuid => $actions) {
            $name = (string)($networks[$uuid]['name'] ?? $uuid);
            $what = \OPNsense\CalmWall\Engine\NetworkDrift::what($actions);
            $steps[] = in_array($uuid, $plain['lost'], true)
                ? Text::t('Network "%s": %s, and its firewall rules moved there; anything that is not CalmWall\'s own stays.', $name, implode('; ', $what['parts']))
                : ($what['complete']
                    ? Text::t('Network "%s": %s; anything that is not CalmWall\'s own stays.', $name, implode('; ', $what['parts']))
                    : Text::t('Set network "%s" again as CalmWall set it (its VLAN, interface and DHCP); anything that is not CalmWall\'s own stays.', $name));
        }
        foreach ($drift as $key => $d) {
            // the same words as Health: what it is, where, what is different now
            $steps[] = $d['reason'] === 'deleted'
                ? Text::t('Create again: %s', \OPNsense\CalmWall\Engine\Health::driftLine($d, $networks))
                : Text::t('Restore: %s', \OPNsense\CalmWall\Engine\Health::driftLine($d, $networks));
        }
        return ['result' => 'ok', 'drift' => count($drift) + count($plain['drift']), 'steps' => $steps, 'actions' => $fixes];
    }

    /** POST networks/repair: apply + replace drifted CalmWall rules */
    public function repairAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        return $this->engine('repair', 600);
    }

    /** add pre-flight checks to the standard field validation of add/set */
    protected function validate($node = null, $prefix = null, $validateFullModel = false)
    {
        $result = parent::validate($node, $prefix, $validateFullModel);
        if ($node === null || $prefix !== 'network') {
            return $result;
        }
        $mdl = $this->getModel();
        $uuid = $node->getAttribute('uuid');
        $errors = Preflight::forSave(
            $uuid,
            CalmWall::nodeToArray($node),
            $mdl->networksArray(),
            $mdl->settingsArray(),
            Facts::collect(),
            $this->request->getClientAddress() ?: null
        );
        foreach ($errors as $field => $message) {
            $key = 'network.' . ($field === '__global' ? 'name' : $field);
            if (empty($result['validations'][$key])) {
                $result['validations'][$key] = $message;
            }
            $result['result'] = 'failed';
        }
        return $result;
    }

    /**
     * suggestion for a new network; with ?template=<id> the tag of that template
     * (AddressPlan::TEMPLATE_TAGS), skipping tags and subnets already in use
     */
    private function suggestion(): array
    {
        $mdl = $this->getModel();
        $settings = $mdl->settingsArray();
        $networks = $mdl->networksArray();
        $used = array_column($networks, 'tag');
        $facts = Facts::collect();
        $trunkDev = $facts['interfaces'][$settings['trunk_interface']]['if'] ?? '';
        foreach ($facts['vlans'] as $vlan) {
            if ($vlan['if'] === $trunkDev) {
                $used[] = $vlan['tag'];
            }
        }
        $template = (string)$this->request->get('template');
        if (!AddressPlan::isValidBase($settings['address_base'])) {
            return ['tag' => $template !== '' ? AddressPlan::suggestForTemplate('', $template, $used, [])['tag']
                : AddressPlan::nextTag($used)];
        }
        if ($template === '') {
            return AddressPlan::suggest($settings['address_base'], $used);
        }
        $subnets = $facts['reserved_subnets'] ?? [];
        foreach ($networks as $net) {
            if (($parsed = Ip4::parseCidr((string)($net['subnet'] ?? ''))) !== null) {
                $subnets[] = $parsed;
            }
        }
        foreach ($facts['interfaces'] as $if) {
            foreach ($if['ipv4'] ?? [] as [$addr, $bits]) {
                $subnets[] = [Ip4::network($addr, (int)$bits), (int)$bits];
            }
        }
        return AddressPlan::suggestForTemplate($settings['address_base'], $template, $used, $subnets);
    }

    private function engine(string $mode, int $timeout): array
    {
        $caller = $this->request->getClientAddress() ?: '-';
        // apply and repair open the confirm window of this caller
        $source = Backups::source($this->getUserName(), (string)$this->request->getHeader('X-CalmWall-Tab')) ?: '-';
        $args = $mode === 'apply' ? [$caller, Backups::callerTag(), Backups::userTag() ?: '-', $source, '-']
            : ($mode === 'repair' ? [$caller, Backups::callerTag(), $source] : [$caller]);
        $out = (new Backend())->configdpRun("calmwall $mode", $args, false, $timeout);
        $result = json_decode(trim((string)$out), true);
        if (!is_array($result)) {
            return ['status' => 'error', 'message' => Text::t('The CalmWall engine did not answer: %s', Secrets::said((string)$out))];
        }
        return $result;
    }
}
