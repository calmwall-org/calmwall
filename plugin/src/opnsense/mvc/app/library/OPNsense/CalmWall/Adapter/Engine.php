<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\ApplyEvents;
use OPNsense\CalmWall\Engine\Changes;
use OPNsense\CalmWall\Engine\Leave;
use OPNsense\CalmWall\Engine\Planner;
use OPNsense\CalmWall\Engine\Preflight;
use OPNsense\CalmWall\Engine\Rules;
use OPNsense\CalmWall\Engine\States;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Config;
use OPNsense\CalmWall\Engine\Secrets;

/** entry point of scripts/calmwall/apply.php, root via configd */
class Engine
{
    /** confirm-window tests need a real lockout, which pre-flight refuses; root-only, test builds only */
    public const TEST_ALLOW_LOCKOUT = '/conf/calmwall/test-allow-lockout';
    /** what an apply or stop could not end, for "End open connections again" */
    public const NOT_ENDED = '/var/db/calmwall/not_ended.json';

    public function plan(?string $callerIp = null, bool $repair = false): array
    {
        return ['status' => 'ok', 'plan' => $this->planned($callerIp, $repair)[0]];
    }

    /** the plan and the facts it was made from */
    private function planned(?string $callerIp, bool $repair = false): array
    {
        if (is_file(self::TEST_ALLOW_LOCKOUT) && Build::test()) {
            syslog(LOG_WARNING, 'calmwall: lockout pre-flight skipped (test file ' . self::TEST_ALLOW_LOCKOUT . ')');
            $callerIp = null;
        }
        Config::getInstance()->forceReload();
        Executor::resetFieldCaches();
        $mdl = new CalmWall();
        $facts = Facts::collect();
        return [Planner::plan($mdl->settingsArray(), $mdl->networksArray(), $facts, $callerIp, $repair), $facts];
    }

    /** "Remove everything CalmWall made": nothing saved, so the preview and the removal plan alike */
    public function planLeave(bool $lift): array
    {
        Config::getInstance()->forceReload();
        Executor::resetFieldCaches();
        $mdl = new CalmWall();
        [$settings, $networks] = Leave::nothing($mdl->settingsArray(), $mdl->networksArray(), $lift);
        $plan = Planner::plan($settings, $networks, Facts::collect());
        return ['status' => 'ok', 'digest' => Leave::digest($plan), 'actions' => count($plan['actions'])] + Leave::preview($plan, $networks);
    }

    /** View only or settings newer than this code: the API refuses first, this also guards the scripts */
    public static function refusal(): ?array
    {
        if (CalmWall::viewOnly()) {
            return ['status' => 'failed', 'view_only' => true, 'actions' => 0, 'errors' => [],
                'message' => Text::t('View only: CalmWall only shows what this router has. It changes nothing.')];
        }
        if (($v = CalmWall::newerSettings()) !== null) {
            return ['status' => 'failed', 'read_only' => true, 'actions' => 0, 'errors' => [], 'message' => CalmWall::newerSettingsText($v)];
        }
        return null;
    }

    public function apply(?string $callerIp = null, bool $repair = false, string $source = ''): array
    {
        if (($no = self::refusal()) !== null) {
            return $no;
        }
        [$first, $facts] = $this->planned($callerIp, $repair);
        $ifOps = array_filter(array_merge($first['actions'], $first['deferred'] ?? []), fn($a) => in_array($a['op'], ['if.add', 'if.set'], true));
        if ($ifOps !== [] && !Executor::interfaceApi()) {
            return ['status' => 'failed', 'actions' => 0, 'errors' => [], 'message' => Text::t('This OPNsense is too old for CalmWall: it cannot set the address of a network yet. Update OPNsense first (System › Firmware › Updates, or option 12 on the console). Nothing was changed.')];
        }
        // the LAN move has no confirm window: refused before anything changes when the page would not open there
        $key = (string)((new CalmWall())->settings->trunk_interface ?: 'lan');
        if (!empty($first['deferred']) && ($p = Preflight::moveGui($key, $facts['webgui'] ?? [])) !== null) {
            return ['status' => 'failed', 'actions' => 0, 'errors' => [], 'message' => $p];
        }
        // Active Protection's repair runs after the confirm and reports itself
        $plain = $repair ? $this->plan($callerIp, false)['plan'] : ['rule_drift' => [], 'drift' => []];
        $drift = $plain['rule_drift'];
        $rulesDrifted = count(array_filter($drift, fn($d) => ($d['kind'] ?? '') !== 'ids'));
        $idsDrifted = count($drift) - $rulesDrifted;
        $drifted = $rulesDrifted + count($plain['drift']);
        $before = (new CalmWall())->networksArray();
        $executor = new Executor();

        // no backup, no change
        $snaps = new Snapshots();
        $backup = null;
        if (!empty($first['actions']) || !empty($first['deferred'])) {
            try {
                $backup = $snaps->current() ?? $snaps->create('auto', 'before a change', 'open');
            } catch (\Throwable $e) {
                return ['status' => 'failed', 'actions' => 0, 'errors' => [],
                    'message' => Text::t('No backup could be made, so nothing was changed: %s', Secrets::said($e->getMessage()))];
            }
        }

        // networks blocked by pre-flight: record the reason, change nothing for them
        $failed = [];
        if (!empty($first['errors'])) {
            $failed = $this->markErrors($first['errors']);
        }
        // Suricata's part runs after the confirm, so a restart neither fails this apply nor uses up
        // the window; unless Suricata listens on an interface this apply deletes
        $isIds = fn($a) => str_starts_with($a['op'], 'ids.');
        $setup = (string)(new CalmWall())->settings->setup_state !== 'done';
        $inspected = array_filter(array_map('trim', explode(',', (string)($facts['ids']['general']['interfaces'] ?? ''))));
        $gone = array_column(array_filter($first['actions'], fn($a) => $a['op'] === 'if.del'), 'key');
        $idsNow = !empty($facts['ids']['general']['enabled']) && array_intersect($gone, $inspected) !== [];
        // the rule update job alone restarts nothing: it never needs a job of its own
        $idsOps = array_filter($first['actions'], $isIds);
        $idsNow = $idsNow || ($idsOps !== [] && array_filter($idsOps, fn($a) => ($a['key'] ?? '') !== 'ids:cron') === []);
        $ids = $idsNow ? [] : array_values(array_filter($first['actions'], $isIds));
        if (!$idsNow) {
            $first['actions'] = array_values(array_filter($first['actions'], fn($a) => !$isIds($a)));
        }
        $failed += $executor->run($first['actions']);
        $idsAfter = $ids !== [];
        $global = ApplyEvents::write(new Events(), $before, $first['actions'], $failed, $executor->details, $executor->log,
            Changes::by($source, $callerIp));
        if ($global !== null) {
            $failed['__global'] = $global;
        }
        $cut = $this->endConnections(array_filter($first['actions'], fn($a) => !isset($failed[$a['network'] ?? ''])), $facts);
        if ($repair && ($drifted > 0 || $idsDrifted === 0)) {
            (new Events())->add('rules.repaired', 'info', 'CalmWall', $drifted === 0
                ? Text::t('Repair checked the CalmWall rules and settings: nothing needed fixing.')
                : Text::n('Repair put back %d CalmWall rule or setting that was changed outside CalmWall.',
                    'Repair put back %d CalmWall rules or settings that were changed outside CalmWall.', $drifted));
        }

        if ($backup !== null) {
            $summary = Changes::text(Changes::summary($before, $first['actions'], $repair));
            if (!empty($first['lan_move'])) {
                $summary = trim($summary . ($summary !== '' ? ', ' : '') . Text::t('Home moves to %s', $first['lan_move']['to']));
            }
            $snaps->update($backup['id'], ['status' => empty($failed) ? 'done' : 'failed', 'summary' => $summary,
                'caller' => $callerIp]);
            $snaps->prune();
        }

        $held = array_values(array_unique(array_filter(array_map(fn($d) => !empty($d['held']) ? (string)$d['step'] : '',
            $first['rule_drift']))));
        $result = [
            'status' => empty($failed) ? 'ok' : 'failed',
            // never a plain "applied" when a rule changed in OPNsense was held
            'held_text' => $held === [] ? '' : Text::t('Applied, except: %s. That rule was changed in OPNsense, so CalmWall did not overwrite it. Repair on the Health page puts CalmWall\'s version back.',
                implode('; ', $held)),
            'backup' => $backup['id'] ?? null,
            'actions' => count($first['actions']),
            'errors' => $failed,
            'failed_step' => ApplyEvents::failedStep($first['actions'], $executor->log, $before),
            'drift' => array_map(fn($a) => array_column($a, 'op'), $first['drift']),
            'rule_drift' => $first['rule_drift'],
            'log' => $executor->log,
            'cut' => $cut['ended'],
            // no confirm window for a change that cannot cut access, nor for Suricata's part alone
            'instant' => empty($first['deferred']) && ((!$repair && Planner::instant($first['actions']))
                || ($first['actions'] === [] && $idsAfter && empty($failed))),
            // the LAN moves after this answer, in a detached run: no confirm window, no rollback
            'lan_move' => empty($failed) ? ($first['lan_move'] ?? null) : null,
            'deferred' => empty($failed) ? ($first['deferred'] ?? []) : [],
            'ids_after' => $idsAfter,
            'ids_repair' => $repair && $idsAfter,
            'setup' => $setup,
        ];
        return $cut['failed'] ? States::notEnded($result) : $result;
    }

    /**
     * Emergency stop / pause: only their rules, never other unapplied changes; never "ok" while a
     * network is not covered
     */
    public function applyProtection(?string $callerIp = null): array
    {
        if (($no = self::refusal()) !== null) {
            return $no;
        }
        [$plan, $facts] = $this->planned($callerIp);
        $actions = Planner::protectionOnly($plan['actions']);
        $executor = new Executor();
        $failed = $executor->run($actions);
        $errors = array_filter($executor->log, fn($l) => $l['result'] === 'failed');
        self::failedEvent($actions, $executor->log);

        $networks = (new CalmWall())->networksArray();
        $after = $this->plan($callerIp)['plan'];
        $left = Planner::protectionGaps($after, $networks);
        // a stop rule that is still to be deleted after Restore: that network stays blocked
        foreach (array_filter($after['actions'], fn($a) => $a['op'] === 'fw.rule_del' && Planner::isProtectionKey((string)($a['key'] ?? ''))) as $a) {
            $uuid = strstr((string)$a['key'], ':', true);
            $left[] = $uuid === 'lan' ? Text::t('LAN') : (string)($networks[$uuid]['name'] ?? $a['what'] ?? $uuid);
        }
        $cut = $this->endConnections($actions, $facts);
        $result = [
            'status' => empty($failed) && empty($errors) && empty($left) ? 'ok' : 'failed',
            'actions' => count($actions),
            'not_covered' => array_values(array_unique($left)),
            'cut' => $cut['ended'],
            'errors' => $failed,
            'log' => $executor->log,
        ];
        return $cut['failed'] ? States::notEnded($result) : $result;
    }

    /** ends the connections the applied changes close, never one to the router */
    private function endConnections(array $actions, array $facts): array
    {
        return $this->endClosed(States::closed($actions, $facts['fw_rules'] ?? [], $facts['managed'] ?? [], $facts['fw_aliases'] ?? []), $facts);
    }

    /** "End open connections again", with the router as it is now */
    public function endAgain(): array
    {
        $data = @file_get_contents(self::NOT_ENDED);
        $closed = $data !== false ? json_decode($data, true) : null;
        if (!is_array($closed)) {
            return ['status' => 'ok', 'cut' => 0, 'message' => Text::t('No open connections are left to end.')];
        }
        @unlink(self::NOT_ENDED);
        $cut = $this->endClosed(['labels' => array_values(array_filter((array)($closed['labels'] ?? []), 'is_string')),
            'lan' => array_values(array_filter((array)($closed['lan'] ?? []), 'is_string')),
            'pairs' => array_values(array_filter((array)($closed['pairs'] ?? []), fn($p) => is_array($p) && count($p) === 2))], Facts::collect());
        return $cut['failed']
            ? ['status' => 'partial', 'cut' => $cut['ended'], 'not_ended' => true, 'message' => States::notEndedLine()]
            : ['status' => 'ok', 'cut' => $cut['ended'], 'message' => Text::t('The open connections were ended.')];
    }

    /** ends the connections of $closed (States::closed); what could not be ended is kept for endAgain() */
    private function endClosed(array $closed, array $facts): array
    {
        $ended = 0;
        $failed = false;
        $kill = function (string $kind, string $value) use (&$ended, &$failed): void {
            $out = [];
            exec('/sbin/pfctl -k ' . escapeshellarg($kind) . ' -k ' . escapeshellarg($value) . ' 2>&1', $out, $rc);
            $n = States::killed($rc, $out);
            if ($n === null) {
                $failed = true;
                syslog(LOG_WARNING, "calmwall: pfctl could not end the connections by $kind $value: " . implode(' ', $out));
            }
            $ended += (int)$n;
        };
        foreach ($closed['labels'] as $uuid) {
            $kill('label', $uuid);
        }
        $pairs = array_merge(array_map(fn($to) => [Rules::LAN_GROUP, $to], $closed['lan']), $closed['pairs'] ?? []);
        if ($pairs !== []) {
            $trunk = (string)((new CalmWall())->settingsArray()['trunk_interface'] ?? '');
            $ranges = function (string $iface) use ($facts, $trunk): array {
                $if = $facts['interfaces'][$iface === Rules::LAN_GROUP ? $trunk : $iface] ?? [];
                $out = array_map(fn($a) => "$a[0]/$a[1]", $if['ipv4'] ?? []);
                foreach ($if['addr6'] ?? [] as [$addr, $bits]) {
                    if (!str_starts_with(strtolower($addr), 'fe80:')) {
                        $out[] = "$addr/$bits";
                    }
                }
                return $out;
            };
            $router = [];
            foreach ($facts['interfaces'] as $if) {
                $router = array_merge($router, array_column($if['ipv4'] ?? [], 0), array_column($if['addr6'] ?? [], 0));
            }
            $destinations = fn(string $to) => match (true) {
                $to === 'internet' => States::internet(),
                $to === 'private' => Rules::PRIVATE_NETS,
                isset($facts['interfaces'][$to]) || $to === Rules::LAN_GROUP => $ranges($to),
                default => [$to],
            };
            exec('/sbin/pfctl -ss 2>/dev/null', $lines, $rc);
            if ($rc !== 0) {
                $failed = true;
                syslog(LOG_WARNING, 'calmwall: pfctl could not list the open connections');
            }
            $keys = [];
            foreach ($pairs as [$from, $to]) {
                $keys = array_merge($keys, States::keys($lines, $ranges((string)$from), $destinations((string)$to), $router));
            }
            foreach (array_unique($keys) as $key) {
                $kill('key', $key);
            }
        }
        if ($failed) {
            (new Events())->add('connections.not_ended', 'warning', 'CalmWall', States::notEndedLine());
            $data = @file_get_contents(self::NOT_ENDED);
            $kept = $data !== false ? (json_decode($data, true) ?: []) : [];
            RootFile::writePrivate(self::NOT_ENDED, (string)json_encode([
                'labels' => array_values(array_unique(array_merge((array)($kept['labels'] ?? []), $closed['labels']))),
                'lan' => array_values(array_unique(array_merge((array)($kept['lan'] ?? []), $closed['lan']))),
                'pairs' => array_values(array_unique(array_merge((array)($kept['pairs'] ?? []), $closed['pairs'] ?? []), SORT_REGULAR)),
            ]), LOCK_EX);
        }
        return ['ended' => $ended, 'failed' => $failed];
    }

    /**
     * threat protection only, no confirm window. $force restarts Suricata with nothing to change (a
     * restored backup); $repair also replaces IDS objects changed outside CalmWall
     */
    public function applyIds(bool $force = false, bool $repair = false): array
    {
        if (($no = self::refusal()) !== null) {
            return $no;
        }
        $plan = $this->plan(null, $repair)['plan'];
        $actions = array_values(array_filter($plan['actions'], fn($a) => str_starts_with($a['op'], 'ids.')));
        if ($force && !in_array('ids.apply', array_column($actions, 'op'), true)) {
            $actions[] = ['op' => 'ids.apply', 'network' => null, 'enabled' => !empty((new CalmWall())->settingsArray()['ids_enabled'])];
        }
        // the rule update job only after Suricata took its settings: a refused turn-on leaves it off
        $isCron = fn($a) => ($a['key'] ?? '') === 'ids:cron';
        $cron = array_values(array_filter($actions, $isCron));
        $actions = array_values(array_filter($actions, fn($a) => !$isCron($a)));
        $executor = new Executor();
        $failed = $executor->run($actions);
        $errors = array_filter($executor->log, fn($l) => $l['result'] === 'failed');
        if ($failed === [] && $errors === [] && $cron !== []) {
            $failed = $executor->run($cron);
            $errors = array_filter($executor->log, fn($l) => $l['result'] === 'failed');
        }
        $actions = array_merge($actions, $cron);
        self::failedEvent($actions, $executor->log);
        return ['status' => empty($failed) && empty($errors) ? 'ok' : 'failed', 'actions' => count($actions),
            'errors' => $failed, 'log' => $executor->log,
            'restarts' => array_filter($actions, fn($a) => $a['op'] === 'ids.apply' && !empty($a['enabled'])) !== [],
            'untouched' => $errors !== [] && array_filter($errors, fn($l) => empty($l['untouched'])) === [],
            'reason' => ApplyEvents::globalFailure($actions, $executor->log) ?? ''];
    }

    /** only the nightly rule update job (its one-time take-over at the package update) */
    public function applyRuleJob(): array
    {
        if (($no = self::refusal()) !== null) {
            return $no;
        }
        $actions = array_values(array_filter($this->plan(null)['plan']['actions'], fn($a) => ($a['key'] ?? '') === 'ids:cron'));
        $failed = (new Executor())->run($actions);
        return ['status' => $failed === [] ? 'ok' : 'failed', 'actions' => count($actions)];
    }

    /** a failed router-wide step of an apply without a confirm window: an event, not only the answer */
    private static function failedEvent(array $actions, array $log): void
    {
        $global = ApplyEvents::globalFailure($actions, $log);
        if ($global !== null) {
            (new Events())->add('config.apply_failed', 'error', 'CalmWall', $global);
        }
    }

    private function markErrors(array $errors): array
    {
        $out = [];
        $config = Config::getInstance();
        $config->lock();
        try {
            Executor::resetFieldCaches();
            $mdl = new CalmWall();
            foreach ($errors as $uuid => $fields) {
                $node = $mdl->getNodeByReference('networks.network.' . $uuid);
                if ($node === null) {
                    continue;
                }
                $message = implode(' ', array_values($fields));
                $out[$uuid] = $message;
                if ((string)$node->state !== 'deleting') {
                    $node->state = 'error';
                }
                $node->state_message = mb_substr($message, 0, 1000);
            }
            $mdl->serializeToConfig(false, true);
            $config->save();
        } finally {
            $config->unlock();
        }
        return $out;
    }
}
