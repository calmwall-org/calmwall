<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\IdsWatchRules;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Config;

/**
 * Suricata watchdog. A killed Suricata is harmless (netmap released, traffic flows), a hung one
 * stops the home port: so kill -9 and restart, and on repeats in Block mode fall back to Alert only.
 */
class IdsWatch
{
    public const STATE = '/var/db/calmwall/idswatch.json';
    public const SOCKET = '/var/run/suricata-command.socket';
    /** big rule sets take ~3 min to load: "Starting…" until the engine started, at most this long */
    public const START_GRACE = 600;
    public const MAX_RESTARTS = IdsWatchRules::MAX_RESTARTS;

    /** @param ?callable $lock takes the engine lock for the fallback apply; never waits */
    public static function check(bool $boot = false, ?callable $lock = null, bool $applying = false): array
    {
        $s = (new CalmWall())->settingsArray();
        $state = self::state();
        $state['checked'] = time();
        if (empty($s['ids_enabled'])) {
            self::save(['failures' => [], 'result' => 'off', 'missing' => 0] + $state);
            return ['status' => 'ok', 'action' => 'off'];
        }
        if ($s['setup_state'] !== 'done') {
            // the first setup starts Active Protection only after its confirm
            self::save(['missing' => 0] + $state);
            return ['status' => 'ok', 'action' => 'setup'];
        }
        // an apply or OPNsense's rc script is restarting Suricata right now: not a failure
        if ($applying || self::rcRunning()) {
            self::save(['missing' => 0] + $state);
            return ['status' => 'ok', 'action' => 'busy'];
        }
        // Suricata does not start while its config names a missing file
        $restored = SuricataInclude::restore();
        if ($restored === 'failed') {
            // reported once; the disk may stay full for hours
            if (empty($state['include_failed'])) {
                (new Events())->add('protection.ids_include', 'error', 'CalmWall',
                    Text::t('The Active Protection watchdog file %s is missing and could not be written again.', SuricataInclude::FILE));
            }
            $state['include_failed'] = true;
        } else {
            $state['include_failed'] = false;
        }
        if ($restored === 'written') {
            (new Events())->add('protection.ids_include', 'warning', 'CalmWall', Text::t('The Active Protection watchdog file was missing; CalmWall wrote it again.'));
        } elseif ($restored === 'reloaded') {
            // the running Suricata has no command socket until it restarts
            exec('/usr/bin/timeout -f 120 /usr/local/sbin/configctl ids restart 2>&1');
            (new Events())->add('protection.ids_include', 'warning', 'CalmWall',
                Text::t('Active Protection\'s settings no longer named the watchdog file; CalmWall wrote them again and restarted it.'));
            self::save(['result' => 'starting', 'missing' => 0] + $state);
            return ['status' => 'ok', 'action' => 'include'];
        }
        $pid = self::pid();
        // no process: traffic flows, so there is time to be sure; only the second check in a row counts
        if ($pid === null && (int)($state['missing'] ?? 0) === 0) {
            $state['missing'] = time();
            self::save($state);
            return ['status' => 'ok', 'action' => 'watch'];
        }
        $state['missing'] = 0;
        $answers = $pid !== null && self::answers();
        // the socket may answer before the rules are loaded: "Starting…" until "Engine started"
        $starting = $pid !== null && (self::age($pid) ?? 0) < self::START_GRACE && !self::engineStarted($pid);
        $decision = IdsWatchRules::decide($answers || $starting, $state['failures'] ?? [], time(),
            \OPNsense\CalmWall\Engine\Ids::effectiveMode($s) === 'block', $state['restarts'] ?? []);
        $state['restarts'] = $decision['restarts'];
        $events = new Events();
        if ($decision['action'] === 'none') {
            $state['failures'] = $decision['failures'];
            $state['result'] = $starting ? 'starting' : (!empty($s['ids_fallback']) ? 'fallback' : 'working');
            self::save($state);
            return ['status' => 'ok', 'action' => 'none', 'result' => $state['result']];
        }
        // a hung Suricata holds the home port: whatever comes next, it never stays alive
        if ($pid !== null) {
            exec('/bin/kill -9 ' . (int)$pid . ' 2>/dev/null');
            sleep(1);
        }
        if ($decision['action'] === 'fallback' && $lock !== null && !$lock()) {
            // another apply runs: the port is free now, switch to Alert only next minute
            $state['failures'] = array_merge(array_values(array_filter($state['failures'] ?? [],
                fn($t) => time() - (int)$t < IdsWatchRules::WINDOW)), [time()]);
            $state['result'] = 'restarted';
            self::save($state);
            return ['status' => 'ok', 'action' => 'kill'];
        }
        $state['failures'] = $decision['failures'];
        if ($decision['action'] === 'given_up') {
            if (($state['result'] ?? '') !== 'given_up') {
                $events->add('protection.ids_given_up', 'error', 'CalmWall',
                    Text::t('Active Protection keeps stopping. CalmWall stopped restarting it; open the Protection page.'));
            }
            $state['result'] = 'given_up';
        } elseif ($decision['action'] === 'fallback') {
            self::setFallback(true);
            $r = (new Engine())->applyIds();
            $state['fallback_at'] = time();
            $state['result'] = 'fallback';
            $events->add('protection.ids_fallback', 'error', 'CalmWall',
                Text::t('Active Protection kept stopping, so it was switched to warnings only to keep your internet working.'),
                $r['status'] === 'ok' ? '' : Text::t('Switching failed: %s', json_encode($r['errors'])));
        } else {
            exec('/usr/bin/timeout -f 120 /usr/local/sbin/configctl ids start 2>&1');
            $state['result'] = 'restarted';
            $events->add('protection.ids_restarted', 'warning', 'CalmWall', $boot
                ? Text::t('Active Protection was not running after the router restarted; CalmWall started it.')
                : Text::t('Active Protection stopped; CalmWall restarted it.'));
        }
        self::save($state);
        return ['status' => 'ok', 'action' => $decision['action']];
    }

    /** an apply just restarted Suricata: "Starting…" at once, for the apply's progress window */
    public static function markStarting(): void
    {
        self::save(['result' => 'starting', 'checked' => time(), 'missing' => 0] + self::state());
    }

    /** OPNsense's rc script for Suricata (start / stop / restart) is running */
    private static function rcRunning(): bool
    {
        // root's rc script only: any user could start a process with "rc.d/suricata" in its arguments
        exec("/bin/pgrep -U 0 -f '^/bin/sh /usr/local/etc/rc.d/suricata' 2>/dev/null", $out, $rc);
        return $rc === 0;
    }

    /** "Engine started." in Suricata's log from this process */
    private static function engineStarted(int $pid): bool
    {
        // a start just before midnight is in yesterday's file
        $files = Logs::recent('suricata', 2);
        if ($files === []) {
            return false;
        }
        $out = (string)shell_exec('/usr/bin/timeout -f 5 /usr/bin/grep -hc ' . escapeshellarg("suricata $pid - .*Engine started")
            . ' ' . implode(' ', array_map('escapeshellarg', $files)) . ' 2>/dev/null');
        return array_sum(array_map('intval', preg_split('/\s+/', trim($out), -1, PREG_SPLIT_NO_EMPTY))) > 0;
    }

    /** "Try Block again" (Protection page): clear the fallback; the page then applies */
    public static function setFallback(bool $on): void
    {
        Window::mark(['ids_fallback' => $on ? '1' : '0']); // before the write, so a rollback keeps it
        $config = Config::getInstance();
        $config->lock();
        try {
            $mdl = new CalmWall();
            $mdl->settings->ids_fallback = $on ? '1' : '0';
            $mdl->serializeToConfig(false, true);
            $config->save();
        } finally {
            $config->unlock();
        }
        if (!$on) {
            self::startOver();
        }
    }

    /** a person's change (Try blocking again, a Protection job): failures and the restart budget start over */
    public static function startOver(): void
    {
        self::save(['failures' => [], 'restarts' => []] + self::state());
    }

    public static function facts(): array
    {
        $state = self::state();
        return ['running' => self::pid() !== null, 'checked' => (int)($state['checked'] ?? 0),
            'result' => (string)($state['result'] ?? ''), 'failures' => count($state['failures'] ?? []),
            'fallback_at' => (int)($state['fallback_at'] ?? 0)];
    }

    /** a Suricata process runs (also one CalmWall does not manage) */
    public static function running(): bool
    {
        return self::pid() !== null;
    }

    private static function pid(): ?int
    {
        $pid = (int)trim((string)@file_get_contents('/var/run/suricata.pid'));
        if ($pid <= 0) {
            return null;
        }
        // a stale pid file's number may be reused, and this pid may get kill -9
        exec('/bin/ps -o comm= -p ' . (int)$pid . ' 2>/dev/null', $out, $rc);
        return $rc === 0 && trim(implode('', $out)) === 'suricata' ? $pid : null;
    }

    /** seconds since the process started */
    private static function age(int $pid): ?int
    {
        $out = trim((string)shell_exec('/bin/ps -o etimes= -p ' . $pid . ' 2>/dev/null'));
        return ctype_digit($out) ? (int)$out : null;
    }

    private static function answers(): bool
    {
        if (!file_exists(self::SOCKET)) {
            return false;
        }
        exec('/usr/bin/timeout -f 5 /usr/local/bin/suricatasc -c uptime ' . self::SOCKET . ' 2>/dev/null', $out, $rc);
        return $rc === 0 && str_contains(implode('', $out), '"OK"');
    }

    private static function state(): array
    {
        $data = @file_get_contents(self::STATE);
        $state = $data !== false ? json_decode($data, true) : null;
        return is_array($state) ? $state : [];
    }

    private static function save(array $state): void
    {
        RootFile::writePrivate(self::STATE, (string)json_encode($state), LOCK_EX);
    }
}
