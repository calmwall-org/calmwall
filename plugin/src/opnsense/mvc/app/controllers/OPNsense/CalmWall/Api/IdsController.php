<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Facts;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Filters;
use OPNsense\CalmWall\Engine\Hardware;
use OPNsense\CalmWall\Engine\Ids;
use OPNsense\CalmWall\Engine\Planner;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;

/** Protection & DNS page: threat protection with Suricata; changes run as jobs, without a confirm window */
class IdsController extends ApiControllerBase
{
    use ReadOnlyGuard;

    public function getAction()
    {
        $mdl = new CalmWall();
        $s = $mdl->settingsArray();
        $facts = Facts::collect();
        $ram = (int)($facts['ram_mb'] ?? 0);
        $dns = self::dnsMb($s, $mdl->networksArray(), $facts);
        $levels = [];
        foreach (Ids::LEVELS as $l) {
            $levels[] = ['level' => $l, 'name' => Ids::levelName($l), 'line' => Ids::levelLine($l),
                'memory' => Filters::size(Ids::memoryMb($l)), 'problem' => Ids::ramProblem($l, $dns, $ram)];
        }
        $recent = json_decode(trim((string)(new Backend())->configdRun('calmwall ids_recent', false, 30)), true);
        $cpu = trim((string)@shell_exec('/sbin/sysctl -n hw.model 2>/dev/null'));
        $cores = (int)trim((string)@shell_exec('/sbin/sysctl -n hw.ncpu 2>/dev/null'));
        return ['status' => 'ok', 'ids' => [
            'enabled' => $s['ids_enabled'], 'level' => $s['ids_level'], 'mode' => $s['ids_mode'], 'where' => $s['ids_where'],
            'off_ack' => $s['ids_off_ack'], 'fallback' => $s['ids_fallback'], 'summary' => Ids::summary($s),
            // "verified working": the watchdog's last result
            'status' => $status = \OPNsense\CalmWall\Engine\IdsStatus::view($s, $recent['watch'] ?? [], time()),
            // "Checked networks": configuration + liveness per network
            'coverage' => Ids::coverage($s, $mdl->networksArray(), $facts, $status['state']),
            'running' => (bool)($recent['watch']['running'] ?? false),
            'levels' => $levels, 'recommend' => Hardware::recommend($cpu, $cores, $ram), 'ram' => Filters::size($ram),
            'recent' => $recent['alerts'] ?? [],
            // "no threats seen" only when the alerts were read
            'recent_read' => is_array($recent) && is_array($recent['alerts'] ?? null),
            'allowed' => array_map(fn($sid, $a) => ['sid' => $sid] + $a, array_keys(Ids::allowed($s)), Ids::allowed($s)),
            'safety' => Ids::safetyLines(), 'off_line' => Ids::offLine(),
        ]];
    }

    public function previewAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $mdl = new CalmWall();
        $before = $mdl->settingsArray();
        $s = $this->candidate($before);
        $facts = Facts::collect();
        if (!empty($s['ids_enabled']) && ($p = Ids::ramProblem($s['ids_level'], self::dnsMb($s, $mdl->networksArray(), $facts), (int)$facts['ram_mb'])) !== null) {
            return ['status' => 'failed', 'message' => $p];
        }
        $plan = Planner::plan($s, $mdl->networksArray(), $facts, $this->request->getClientAddress());
        $ids = array_values(array_filter($plan['actions'], fn($a) => str_starts_with($a['op'], 'ids.') && empty($a['quiet'])));
        $turningOn = !empty($s['ids_enabled']) && empty($before['ids_enabled']);
        $turningOff = empty($s['ids_enabled']) && !empty($before['ids_enabled']);
        $monit = \OPNsense\CalmWall\Adapter\Facts::monitSuricata();
        $notes = [Text::t('You can undo this change on the Backups page.')];
        if ($monit !== []) {
            $notes[] = Text::t('Your own Monit check "%s" restarts Suricata when it stops. Turn it off in OPNsense (Services: Monit), or it will undo "off".', implode('", "', $monit));
        }
        return ['status' => 'ok', 'steps' => self::steps($ids, $s),
            // "How CalmWall keeps your network working": only when turning it on
            'safety' => !empty($s['ids_enabled']) ? Ids::safetyLines() : [],
            'off_line' => $turningOff ? Ids::offLine() : '',
            'turning_on' => $turningOn, 'turning_off' => $turningOff, 'notes' => $notes];
    }

    /** apply on the Protection page: the job on the router; the page follows ids/job */
    public function applyAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $mdl = new CalmWall();
        $s = $this->candidate($mdl->settingsArray());
        $facts = Facts::collect();
        if (!empty($s['ids_enabled']) && ($p = Ids::ramProblem($s['ids_level'], self::dnsMb($s, $mdl->networksArray(), $facts), (int)$facts['ram_mb'])) !== null) {
            return ['status' => 'failed', 'message' => $p];
        }
        return self::job('set', ['enabled' => $s['ids_enabled'] ? '1' : '0', 'level' => (string)$s['ids_level'],
            'mode' => $s['ids_mode'], 'where' => $s['ids_where']], (string)$this->request->getPost('nonce'));
    }

    /** GET ids/job: the running or last Protection job, and Off / Stop / Pause still waiting */
    public function jobAction()
    {
        $r = json_decode(trim((string)(new Backend())->configdRun('calmwall ids_job_view', false, 20)), true);
        return is_array($r) ? $r : ['status' => 'error', 'job' => null, 'queued' => ['protection' => false, 'off' => false]];
    }

    /** POST ids/job_seen {id}: the result was read; the window does not come back */
    public function jobSeenAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $id = strtolower((string)$this->request->getPost('id'));
        return json_decode(trim((string)(new Backend())->configdpRun('calmwall ids_job_seen', [$id], false, 20)), true)
            ?: ['status' => 'failed'];
    }

    /** off: one click, never refused; a running job stops, and Off waits for the engine at most */
    public function offAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $r = json_decode(trim((string)(new Backend())->configdRun('calmwall ids_off', false, 600)), true);
        return match ($r['status'] ?? '') {
            'ok' => ['status' => 'ok', 'message' => Text::t('Active Protection is off. Your networks keep working.')],
            'queued' => ['status' => 'queued', 'message' => Text::t('This is done when the change being applied now has finished. That can take up to 10 minutes.')],
            default => ['status' => 'failed', 'message' => (string)($r['message'] ?? '') ?: Text::t('The change could not be applied: %s', json_encode($r['errors'] ?? ''))],
        };
    }

    public function ackOffAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        Config::getInstance()->lock();
        $mdl = new CalmWall();
        $mdl->settings->ids_off_ack = $this->request->getPost('ack') === '1' ? '1' : '0';
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        return ['status' => 'ok'];
    }

    /** after the watchdog switched to warnings only: Block again, as a job */
    public function tryBlockAction()
    {
        return $this->request->isPost() ? self::job('try_block', [], (string)$this->request->getPost('nonce')) : ['status' => 'failed'];
    }

    /** {"sid", "device", "name"} "This blocked something I need": only warn for that signature, as a job */
    public function allowAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $sid = (string)$this->request->getPost('sid');
        if (!ctype_digit($sid)) {
            return ['status' => 'failed', 'message' => Text::t('Unknown signature.')];
        }
        return self::job('allow', ['sid' => $sid, 'device' => (string)$this->request->getPost('device'),
            'name' => mb_substr(trim((string)$this->request->getPost('name')), 0, 160)], (string)$this->request->getPost('nonce'));
    }

    /** {"sid"} Undo of an exception, as a job */
    public function unallowAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        return self::job('unallow', ['sid' => (string)(int)$this->request->getPost('sid')], (string)$this->request->getPost('nonce'));
    }

    private function candidate(array $s): array
    {
        $in = (array)$this->request->getPost('ids');
        if (isset($in['enabled'])) {
            $s['ids_enabled'] = in_array($in['enabled'], [true, 1, '1', 'true'], true);
        }
        if (isset($in['level']) && in_array((int)$in['level'], Ids::LEVELS, true)) {
            $s['ids_level'] = (int)$in['level'];
        }
        if (isset($in['mode']) && in_array($in['mode'], ['block', 'alert'], true)) {
            $s['ids_mode'] = $in['mode'];
        }
        if (isset($in['where']) && in_array($in['where'], Ids::WHERE, true)) {
            $s['ids_where'] = $in['where'];
        }
        return $s;
    }

    /** start a Protection job; one nonce per click, so a repeated request finds the same job */
    private static function job(string $op, array $data, string $nonce): array
    {
        $nonce = preg_match('/^[0-9a-f]{8,64}$/', $nonce) === 1 ? $nonce : bin2hex(random_bytes(8));
        $b64 = rtrim(strtr(base64_encode((string)json_encode($data)), '+/', '-_'), '=');
        $r = json_decode(trim((string)(new Backend())->configdpRun('calmwall ids_job_start', [$nonce, $op, $b64], false, 60)), true);
        if (!is_array($r)) {
            return ['status' => 'error', 'message' => Text::t('The CalmWall engine did not answer.')];
        }
        if (($r['status'] ?? '') === 'started') {
            $r['status'] = 'ok';
        } elseif (($r['status'] ?? '') === 'running') {
            // another job runs: this change was not started, the page keeps it
            return ['status' => 'busy', 'message' => Text::t('Active Protection is restarting, try again in a minute.')];
        }
        return $r;
    }

    /** memory of the DNS filters in use (shared guard) */
    private static function dnsMb(array $s, array $networks, array $facts): int
    {
        $mb = 0;
        $seen = [];
        foreach (Planner::filterSources($s, $networks, $facts) as $src) {
            $level = (string)($src['net']['dns_filter'] ?? 'off');
            if ($level !== 'off' && !isset($seen[$level])) {
                $seen[$level] = true;
                $mb += Filters::MEASURED[$level][1] ?? 0;
            }
        }
        return $mb;
    }

    /** the plan's IDS objects as a few plain lines (the rule sets as one line) */
    private static function steps(array $actions, array $s): array
    {
        $steps = [];
        $files = 0;
        $filesOff = 0;
        foreach ($actions as $a) {
            if ($a['op'] === 'ids.set' && ($a['kind'] ?? '') === 'file') {
                $files++;
            } elseif ($a['op'] === 'ids.del' && str_starts_with((string)$a['key'], 'ids:file:')) {
                $filesOff++;
            } elseif ($a['op'] !== 'ids.apply' && ($a['step'] ?? '') !== '') {
                $steps[] = $a['step'];
            }
        }
        if ($files > 0) {
            array_splice($steps, min(1, count($steps)), 0, [Text::n('Download and use %d rule set (ET Open, abuse.ch; OPNsense downloads them)',
                'Download and use %d rule sets (ET Open, abuse.ch; OPNsense downloads them)', $files)]);
        }
        if ($filesOff > 0) {
            $steps[] = Text::n('Stop using %d rule set', 'Stop using %d rule sets', $filesOff);
        }
        if (array_filter($actions, fn($a) => $a['op'] === 'ids.apply' && !empty($a['enabled']))) {
            $steps[] = Text::t('Check the new settings with Suricata before using them, then restart Active Protection (usually up to 3 minutes)');
        }
        return array_values(array_unique($steps));
    }
}
