<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Backups;
use OPNsense\CalmWall\Adapter\Dnsbl;
use OPNsense\CalmWall\Adapter\DnsTest;
use OPNsense\CalmWall\Adapter\Facts;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Describe;
use OPNsense\CalmWall\Engine\Dns;
use OPNsense\CalmWall\Engine\FilterCount;
use OPNsense\CalmWall\Engine\Filters;
use OPNsense\CalmWall\Engine\Planner;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;

/** Protection & DNS page, DNS part */
class DnsController extends ApiControllerBase
{
    use ApplyAfterSave;

    use ReadOnlyGuard;

    private static function view(array $s, array $facts): array
    {
        return [
            'upstream' => Dns::mode($s), 'choice' => $s['dns_choice'], 'cloudflare' => (bool)$s['dot_cloudflare'], 'quad9' => (bool)$s['dot_quad9'],
            'dnssec' => (bool)$s['dnssec'], 'upstream_text' => Dns::upstreamText($s), 'mode_title' => Dns::modeTitle($s, !empty($facts['unbound']['forwarding'])),
            // Force router DNS, Advanced: DoH servers on shared CDN addresses too
            'doh_strict' => (bool)$s['doh_strict'],
            'force_dns_networks' => count(array_filter((new CalmWall())->networksArray(), fn($n) => !empty($n['force_dns']) && $n['state'] !== 'deleting')),
            // OPNsense's own "use system nameservers" switch: CalmWall does not change it, but says so
            'forwarding' => !empty($facts['unbound']['forwarding']),
            'enabled' => !empty($facts['unbound']['enabled']),
            'other_forwarders' => count(array_filter(self::foreignForwarders(), fn($f) => $f !== '')),
            // DNS filter: the router-wide settings, the LAN's own ones, one row per network
            'filter' => $s['dns_filter'],
            'allow' => Filters::domains($s['dns_allow']),
            'block' => Filters::domains($s['dns_block']),
            'lan_own' => (bool)$s['lan_dns_own'],
            'lan_filter' => $s['lan_dns_filter'],
            'lan_allow' => Filters::domains($s['lan_dns_allow']),
            'lan_block' => Filters::domains($s['lan_dns_block']),
            'list_info' => Filters::listInfo(),
            'filters' => Filters::choices((int)($facts['ram_mb'] ?? 0)),
            // the real names of the levels in use: "330,259 names · 12 Dec 2026", or what keeps them back
            ...self::counts($s, $facts),
            'networks' => array_values(array_map(fn($uuid, $n) => self::row($uuid, $n, $s),
                array_keys($nets = array_filter((new CalmWall())->networksArray(), fn($n) => $n['state'] !== 'deleting')), $nets)),
        ];
    }

    private static function counts(array $s, array $facts): array
    {
        $nets = (new CalmWall())->networksArray();
        $sources = Planner::filterSources($s, $nets, $facts);
        $c = Dnsbl::countLines(['filter_count' => [FilterCount::routerWideSubnet($sources, $s, $nets), ''],
            'lan_count' => [!empty($s['lan_dns_own']) && $s['lan_dns_filter'] !== 'off' ? ($sources['lan']['subnet'] ?? null) : null, '']], $sources);
        // the page asks again until the new list is counted
        return ['filter_count' => $c['filter_count'], 'lan_count' => $c['lan_count'], 'count_pending' => $c['pending']];
    }

    /** one network in the list at the bottom: "Router-wide" or "Own: Strict" */
    private static function row(string $uuid, array $n, array $s): array
    {
        $e = Filters::effective($n, $s);
        return ['uuid' => $uuid, 'name' => $n['name'], 'own' => !empty($n['dns_own']), 'source' => Filters::sourceText($n, $s),
            'filter' => $e['dns_filter'], 'filter_name' => Filters::levelName($e['dns_filter']),
            'kids' => $n['template'] === 'kids', 'allow' => count(Filters::domains($e['dns_allow'])),
            'block' => count(Filters::domains($e['dns_block']))];
    }

    /** forwarders that are not CalmWall's (e.g. home.arpa), so the page can say they stay */
    private static function foreignForwarders(): array
    {
        $out = [];
        foreach ((new \OPNsense\Unbound\Unbound())->dots->dot->iterateItems() as $node) {
            if (strpos((string)$node->description, '[CalmWall]') !== 0) {
                $out[] = (string)$node->domain !== '' ? (string)$node->domain : (string)$node->server;
            }
        }
        return $out;
    }

    /** the posted DNS settings over the saved ones */
    private function candidate(): array
    {
        $s = (new CalmWall())->settingsArray();
        $in = (array)$this->request->getPost('dns');
        if (isset($in['upstream'])) {
            $s['dns_upstream'] = Dns::mode(['dns_upstream' => (string)$in['upstream']]);
        }
        foreach (['cloudflare' => 'dot_cloudflare', 'quad9' => 'dot_quad9', 'dnssec' => 'dnssec', 'doh_strict' => 'doh_strict'] as $k => $f) {
            if (isset($in[$k])) {
                $s[$f] = in_array($in[$k], [true, 1, '1', 'true'], true);
            }
        }
        foreach (['filter' => 'dns_filter', 'lan_filter' => 'lan_dns_filter'] as $k => $f) {
            if (isset($in[$k]) && in_array($in[$k], Filters::LEVELS, true)) {
                $s[$f] = $in[$k];
            }
        }
        if (isset($in['lan_own'])) {
            $s['lan_dns_own'] = in_array($in['lan_own'], [true, 1, '1', 'true'], true);
        }
        // always allow / always block: a list of domains (or text, one per line); stored one per line
        foreach (['allow' => 'dns_allow', 'block' => 'dns_block', 'lan_allow' => 'lan_dns_allow', 'lan_block' => 'lan_dns_block'] as $k => $f) {
            if (isset($in[$k])) {
                $s[$f] = is_array($in[$k]) ? implode("\n", array_map('strval', $in[$k])) : trim((string)$in[$k]);
            }
        }
        return $s;
    }

    /** pre-flight of the page: upstream + the LAN's filter */
    private static function problem(array $s, array $facts): ?string
    {
        if (($p = Dns::check($s)) !== null) {
            return $p;
        }
        $ram = (int)($facts['ram_mb'] ?? 0);
        if (($p = Filters::ramProblem($s['dns_filter'], $ram)) !== null || ($p = Filters::listProblem($s['dns_allow'], $s['dns_block'])) !== null) {
            return $p;
        }
        if ($s['lan_dns_own'] && (($p = Filters::ramProblem($s['lan_dns_filter'], $ram)) !== null
            || ($p = Filters::listProblem($s['lan_dns_allow'], $s['lan_dns_block'])) !== null)) {
            return Text::t('LAN: %s', $p);
        }
        return null;
    }

    public function getAction()
    {
        return ['status' => 'ok', 'dns' => self::view((new CalmWall())->settingsArray(), Facts::collect())];
    }

    public function previewAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $s = $this->candidate();
        $facts = Facts::collect();
        if (($problem = self::problem($s, $facts)) !== null) {
            return ['status' => 'failed', 'message' => $problem];
        }
        $mdl = new CalmWall();
        $plan = Planner::plan($s, $mdl->networksArray(), $facts, $this->request->getClientAddress());
        // every allow/block change as its own plain step
        $saved = $mdl->settingsArray();
        $steps = [];
        if ($s['dns_filter'] !== $saved['dns_filter']) {
            $steps[] = Text::t('Router-wide DNS filter: %s → %s', Filters::levelName($saved['dns_filter']), Filters::levelName($s['dns_filter']));
        }
        $steps = array_merge($steps, Filters::listSteps(Text::t('Router-wide'),
            ['dns_allow' => $saved['dns_allow'], 'dns_block' => $saved['dns_block']],
            ['dns_allow' => $s['dns_allow'], 'dns_block' => $s['dns_block']]));
        if ($s['lan_dns_own'] !== $saved['lan_dns_own']) {
            $steps[] = $s['lan_dns_own']
                ? Text::t('LAN: own DNS filter settings (%s)', Filters::levelName($s['lan_dns_filter']))
                : Text::t('LAN: use the router-wide DNS filter settings');
        } elseif ($s['lan_dns_own'] && $s['lan_dns_filter'] !== $saved['lan_dns_filter']) {
            $steps[] = Text::t('LAN DNS filter: %s → %s', Filters::levelName($saved['lan_dns_filter']), Filters::levelName($s['lan_dns_filter']));
        }
        if ($s['lan_dns_own']) {
            $steps = array_merge($steps, Filters::listSteps('LAN',
                ['dns_allow' => $saved['lan_dns_own'] ? $saved['lan_dns_allow'] : $saved['dns_allow'],
                    'dns_block' => $saved['lan_dns_own'] ? $saved['lan_dns_block'] : $saved['dns_block']],
                ['dns_allow' => $s['lan_dns_allow'], 'dns_block' => $s['lan_dns_block']]));
        }
        foreach ($plan['actions'] as $a) {
            if (in_array($a['op'], ['fw.dot_add', 'fw.dot_set', 'fw.dot_del', 'dns.setting'], true) && empty($a['quiet'])) {
                $steps[] = $a['op'] === 'fw.dot_del'
                    ? Text::t('DNS: stop sending DNS questions to "%s"', trim(str_replace('[CalmWall]', '', (string)($a['what'] ?? ''))))
                    : Text::t('DNS: %s', $a['step']);
            } elseif (in_array($a['op'], ['fw.dnsbl_add', 'fw.dnsbl_set'], true)) {
                $steps[] = Text::t('DNS: %s', $a['step']);
            } elseif ($a['op'] === 'fw.dnsbl_del') {
                $steps[] = Text::t('DNS: remove the old filter "%s"', trim(str_replace('[CalmWall]', '', (string)($a['what'] ?? ''))));
            }
        }
        if ($s['doh_strict'] !== $saved['doh_strict']) {
            $steps[] = $s['doh_strict']
                ? Text::t('Force router DNS: also block encrypted DNS servers on shared CDN addresses (Apple stays open)')
                : Text::t('Force router DNS: leave shared CDN addresses open again (normal websites use them)');
        }
        $steps = array_values(array_unique($steps));
        $ops = array_column($plan['actions'], 'op');
        if (array_intersect(['dns.apply'], $ops)) {
            $steps[] = Text::t('Restart Unbound DNS (a few seconds without DNS answers)');
        }
        if (in_array('dns.dnsbl_apply', $ops, true)) {
            $steps[] = Text::t('Download the blocklists and turn the filter on (up to a minute; DNS pauses for a few seconds)');
        }
        return ['status' => 'ok', 'steps' => $steps, 'upstream_text' => Dns::upstreamText($s),
            'notes' => [Text::t('You can undo this change on the Backups page.')]];
    }

    public function setAction()
    {
        return $this->saveAndApply(fn() => $this->store(), fn($a) => ($a['status'] ?? '') === 'ok');
    }

    private function store(): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $s = $this->candidate();
        if (($problem = self::problem($s, Facts::collect())) !== null) {
            return ['status' => 'failed', 'message' => $problem];
        }
        // a new way out is tested before it is saved: nothing changes when it does not work
        $saved = (new CalmWall())->settingsArray();
        $upstream = ['dns_upstream', 'dot_cloudflare', 'dot_quad9', 'dnssec'];
        if (array_intersect_key($s, array_flip($upstream)) != array_intersect_key($saved, array_flip($upstream))
            && !DnsTest::works($s['dns_upstream'], $s)) {
            return ['status' => 'failed', 'message' => Dns::refusedLine($s['dns_upstream'], $s)];
        }
        if (!Backups::beforeChange()) {
            return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        Config::getInstance()->lock();
        $mdl = new CalmWall();
        if ($s['dns_upstream'] !== $saved['dns_upstream']) {
            $mdl->settings->dns_choice = 'person';
        }
        $mdl->settings->dns_upstream = $s['dns_upstream'];
        $mdl->settings->dot_cloudflare = $s['dot_cloudflare'] ? '1' : '0';
        $mdl->settings->dot_quad9 = $s['dot_quad9'] ? '1' : '0';
        $mdl->settings->dnssec = $s['dnssec'] ? '1' : '0';
        $mdl->settings->doh_strict = $s['doh_strict'] ? '1' : '0';
        $mdl->settings->dns_filter = $s['dns_filter'];
        $mdl->settings->dns_allow = Filters::store(Filters::domains($s['dns_allow']));
        $mdl->settings->dns_block = Filters::store(Filters::domains($s['dns_block']));
        $mdl->settings->lan_dns_own = $s['lan_dns_own'] ? '1' : '0';
        $mdl->settings->lan_dns_filter = $s['lan_dns_filter'];
        $mdl->settings->lan_dns_allow = Filters::store(Filters::domains($s['lan_dns_allow']));
        $mdl->settings->lan_dns_block = Filters::store(Filters::domains($s['lan_dns_block']));
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        return ['status' => 'ok'];
    }

    /** the DNS in use looks up names from the internet now (the same lookup as Health) */
    public function statusAction()
    {
        $s = (new CalmWall())->settingsArray();
        $ok = DnsTest::works('current', $s);
        return ['status' => 'ok', 'works' => $ok, 'mode' => Dns::mode($s), 'title' => Dns::modeTitle($s, false),
            'line' => $ok ? Text::t('Website names work.') : Text::t('Website names do not work right now.')];
    }

    /**
     * "Find a DNS that works" (dot -> plain -> recursive) and "Try encrypted again" (only dot): the
     * first that works is saved (a backup first); nothing changes when none works
     */
    public function findAction()
    {
        return $this->saveAndApply(fn() => $this->findSave(), fn($a) => ($a['status'] ?? '') === 'ok' && !empty($a['changed']));
    }

    private function findSave(): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $s = (new CalmWall())->settingsArray();
        if (!$s['dot_cloudflare'] && !$s['dot_quad9']) {
            [$s['dot_cloudflare'], $s['dot_quad9']] = [true, true];
        }
        if ((string)$this->request->getPost('only') === 'dot') {
            $d = Dns::findDecision($s, true, null, DnsTest::works('dot', $s) ? 'dot' : null);
        } else {
            // the DNS in use first: a line that works is never changed by the button
            $current = DnsTest::works('current', $s);
            $d = Dns::findDecision($s, false, $current, $current ? null : DnsTest::find($s)['chosen']);
        }
        if (!$d['ok']) {
            return ['status' => 'failed', 'message' => $d['line']];
        }
        if ($d['save'] === null) {
            return ['status' => 'ok', 'changed' => false, 'mode' => Dns::mode($s), 'line' => $d['line']];
        }
        $chosen = $d['save'];
        $line = $d['line'];
        if (!Backups::beforeChange()) {
            return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        Config::getInstance()->lock();
        $mdl = new CalmWall();
        $mdl->settings->dns_upstream = $chosen;
        $mdl->settings->dns_choice = $d['choice'];
        $mdl->settings->dot_cloudflare = $s['dot_cloudflare'] ? '1' : '0';
        $mdl->settings->dot_quad9 = $s['dot_quad9'] ? '1' : '0';
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        return ['status' => 'ok', 'changed' => true, 'mode' => $chosen, 'line' => $line];
    }

    /**
     * the network "Check a domain" asks about: what it uses (own or router-wide), a client address
     * in it for OPNsense's test, and where Always allow goes ('router', 'lan' or the network uuid)
     */
    private static function target(string $id, array $s, array $facts): ?array
    {
        if ($id === 'lan') {
            $lan = $facts['interfaces'][$s['trunk_interface']]['ipv4'][0][0] ?? '';
            return ['net' => ['name' => 'LAN'] + Filters::lan($s), 'src' => (string)$lan,
                'list' => $s['lan_dns_own'] ? 'lan' : 'router'];
        }
        $n = (new CalmWall())->networksArray()[$id] ?? null;
        if ($n === null || $n['state'] === 'deleting') {
            return null;
        }
        return ['net' => Filters::effective($n, $s), 'src' => (string)$n['gateway'], 'list' => !empty($n['dns_own']) ? $id : 'router'];
    }

    /** "Check a domain": read-only, OPNsense's own blocklist test; no query is sent anywhere */
    public function checkAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $domain = Filters::domainFrom((string)$this->request->getPost('domain'));
        if ($domain === null) {
            return ['status' => 'failed', 'message' => Text::t('Enter a name like ads.example.com.')];
        }
        $s = (new CalmWall())->settingsArray();
        $t = self::target((string)$this->request->getPost('network'), $s, Facts::collect());
        if ($t === null) {
            return ['status' => 'failed', 'message' => Text::t('Network not found.')];
        }
        $match = null;
        if ($t['net']['dns_filter'] !== 'off' && filter_var($t['src'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $raw = json_decode(trim((string)(new Backend())->configdpRun('unbound domain test', [$domain, $t['src']])), true);
            $match = Filters::matchFor($domain, $raw);
        }
        $answer = Filters::checkAnswer($domain, $t['net'], $match);
        if ($answer === null) {
            return ['status' => 'failed'];
        }
        $answer['allow_where'] = $t['list'] === 'router'
            ? Text::t('Always allow %s in the router-wide settings (every network that uses them)', $domain)
            : Text::t('Always allow %s in %s', $domain, $t['net']['name']);
        return ['status' => 'ok', 'domain' => $domain] + $answer;
    }

    /**
     * one entry of an Always allow / Always block list: saved and applied without a confirm window
     * (a list change cannot cut access, Planner::instant); DNS caches keep old answers a few minutes
     */
    public function listAction()
    {
        return $this->saveAndApply(fn() => $this->listSave(), fn($a) => ($a['status'] ?? '') === 'ok');
    }

    private function listSave(): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $list = (string)$this->request->getPost('list');
        $which = (string)$this->request->getPost('which') === 'block' ? 'block' : 'allow';
        $add = (string)$this->request->getPost('op') !== 'remove';
        $domain = strtolower(trim((string)$this->request->getPost('domain')));
        if (!Filters::isDomain($domain)) {
            return ['status' => 'failed', 'message' => Text::t('Enter a name like ads.example.com.')];
        }
        $s = (new CalmWall())->settingsArray();
        $nets = (new CalmWall())->networksArray();
        if ($list === 'router') {
            [$allowNow, $blockNow, $where] = [$s['dns_allow'], $s['dns_block'], Text::t('all router-wide networks')];
        } elseif ($list === 'lan') {
            [$allowNow, $blockNow, $where] = [$s['lan_dns_allow'], $s['lan_dns_block'], Text::t('the LAN')];
        } elseif (isset($nets[$list]) && $nets[$list]['state'] !== 'deleting') {
            [$allowNow, $blockNow, $where] = [$nets[$list]['dns_allow'], $nets[$list]['dns_block'], $nets[$list]['name']];
        } else {
            return ['status' => 'failed', 'message' => Text::t('Network not found.')];
        }
        $lists = ['allow' => Filters::domains($allowNow), 'block' => Filters::domains($blockNow)];
        $lists[$which] = $add ? array_values(array_unique(array_merge($lists[$which], [$domain])))
            : array_values(array_filter($lists[$which], fn($d) => $d !== $domain));
        [$allow, $block] = [Filters::store($lists['allow']), Filters::store($lists['block'])];
        if (($p = Filters::listProblem($allow, $block)) !== null) {
            return ['status' => 'failed', 'message' => $p];
        }
        if (!Backups::beforeChange()) {
            return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        Config::getInstance()->lock();
        $mdl = new CalmWall();
        if ($list === 'router') {
            $mdl->settings->dns_allow = $allow;
            $mdl->settings->dns_block = $block;
        } elseif ($list === 'lan') {
            $mdl->settings->lan_dns_allow = $allow;
            $mdl->settings->lan_dns_block = $block;
        } else {
            $node = $mdl->getNodeByReference('networks.network.' . $list);
            $node->dns_allow = $allow;
            $node->dns_block = $block;
            $node->state = 'pending';
        }
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        $line = $which === 'block'
            ? ($add ? Text::t('%s will be blocked in %s within 1–5 minutes.', $domain, $where) : Text::t('%s is no longer always blocked in %s', $domain, $where))
            : ($add ? Text::t('%s will be allowed in %s within 1–5 minutes.', $domain, $where) : Text::t('%s is no longer always allowed in %s', $domain, $where));
        return ['status' => 'ok', 'line' => $line, 'allow' => $lists['allow'], 'block' => $lists['block'],
            'undo' => ['list' => $list, 'which' => $which, 'op' => $add ? 'remove' : 'add', 'domain' => $domain]];
    }

    /** "Always allow" from "Check a domain": the list the network uses; the page then applies */
    public function allowAction()
    {
        return $this->saveAndApply(fn() => $this->allowSave(), fn($a) => ($a['status'] ?? '') === 'ok');
    }

    private function allowSave(): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $domain = Filters::domainFrom((string)$this->request->getPost('domain'));
        $s = (new CalmWall())->settingsArray();
        $t = $domain === null ? null : self::target((string)$this->request->getPost('network'), $s, Facts::collect());
        if ($t === null) {
            return ['status' => 'failed', 'message' => Text::t('Enter a name like ads.example.com.')];
        }
        $allow = Filters::store(Filters::domains($t['net']['dns_allow'] . "\n" . $domain));
        if (($p = Filters::listProblem($allow, $t['net']['dns_block'])) !== null) {
            return ['status' => 'failed', 'message' => $p];
        }
        if (!Backups::beforeChange()) {
            return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        Config::getInstance()->lock();
        $mdl = new CalmWall();
        if ($t['list'] === 'router') {
            $mdl->settings->dns_allow = $allow;
        } elseif ($t['list'] === 'lan') {
            $mdl->settings->lan_dns_allow = $allow;
        } else {
            $node = $mdl->getNodeByReference('networks.network.' . $t['list']);
            $node->dns_allow = $allow;
            $node->state = 'pending';
        }
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        $where = $t['list'] === 'router' ? Text::t('all router-wide networks') : ($t['list'] === 'lan' ? Text::t('the LAN') : $t['net']['name']);
        return ['status' => 'ok', 'line' => Text::t('%s will be allowed in %s within 1–5 minutes.', $domain, $where),
            'undo' => ['list' => $t['list'], 'which' => 'allow', 'op' => 'remove', 'domain' => $domain]];
    }
}
