<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\Configd;
use OPNsense\CalmWall\Engine\Login as Rules;
use OPNsense\CalmWall\Engine\Secrets;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;

/**
 * Router login, written as OPNsense's own pages would. Secrets never reach a log, event, configd
 * argument or trace: the request comes through a 0600 file deleted when it is read.
 */
class Login
{
    public const REQUEST_DIR = '/conf/calmwall';
    private const REQUEST_TTL = 120;
    public const SESSIONS = '/var/lib/php/sessions';

    /** facts for Engine\Login::state() */
    public static function facts(): array
    {
        $sys = Config::getInstance()->object()->system;
        $servers = [];
        foreach ($sys->authserver ?? [] as $s) {
            if ((string)$s->name !== '') {
                $servers[(string)$s->name] = (string)$s->type;
            }
        }
        $users = [];
        $rootHash = '';
        foreach ($sys->user ?? [] as $u) {
            $users[] = ['name' => (string)$u->name, 'uid' => (int)(string)$u->uid,
                'disabled' => !empty((string)$u->disabled), 'seed' => trim((string)$u->otp_seed) !== '',
                'api' => trim((string)$u->apikeys) !== '']; // only whether, never the key
            if ((string)$u->uid === '0') {
                $rootHash = (string)$u->password;
            }
        }
        $admins = [];
        foreach ($sys->group ?? [] as $g) {
            if ((string)$g->name === 'admins') {
                foreach ($g->member ?? [] as $m) {
                    // one <member> with "0,2000" (26.x) or one per uid (older configs)
                    $admins = array_merge($admins, array_map('intval', array_filter(explode(',', (string)$m), 'is_numeric')));
                }
            }
        }
        $mode = (string)($sys->webgui->authmode ?? '');
        return [
            'admins' => array_values(array_unique($admins)),
            'authmode' => $mode === '' ? [] : explode(',', $mode),
            'servers' => $servers,
            'users' => $users,
            'session_timeout' => (int)(string)($sys->webgui->session_timeout ?? 0) ?: null,
            // null: the hash could not be read, so whether it was changed is not known
            'password_default' => $rootHash === '' ? null : password_verify('opnsense', $rootHash),
            'host' => (string)$sys->hostname . ((string)$sys->domain !== '' ? '.' . (string)$sys->domain : ''),
        ];
    }

    /** login changes and restores need OPNsense's admins group, not only the CalmWall privilege */
    public static function adminsOnly(string $user): ?string
    {
        try {
            $ok = Rules::isAdmin($user, self::facts());
        } catch (\Throwable $e) {
            $ok = false;
        }
        return $ok ? null : Text::t(
            'Only a member of the admins group can do this: change the router login, restore or delete a backup, undo a change or an update, install an OPNsense update or remove CalmWall.');
    }

    /** the refusal an API action returns to a caller outside the admins group, or null */
    public static function refuseNonAdmin(string $user): ?array
    {
        $no = self::adminsOnly($user);
        return $no === null ? null : ['status' => 'failed', 'admins_only' => true, 'message' => $no];
    }

    /** the password hash of a user ('' when there is no such user) */
    public static function passwordHash(string $user): string
    {
        foreach (Config::getInstance()->object()->system->user ?? [] as $u) {
            if ($user !== '' && (string)$u->name === $user) {
                return (string)$u->password;
            }
        }
        return '';
    }

    /** the OPNsense user of this GUI session ('' for an API key) */
    public static function sessionUser(): string
    {
        return (string)($_SERVER['PHP_AUTH_USER'] ?? '') !== '' ? '' : (string)($_SESSION['Username'] ?? '');
    }

    /** a new random seed (20 bytes, as OPNsense's own "new OTP seed") */
    public static function newSeed(): string
    {
        return Rules::base32Encode(random_bytes(20));
    }

    /** secrets go to root through this file, never a configd argument; one per session, never swapped */
    public static function requestFile(string $tag): string
    {
        return self::REQUEST_DIR . '/login-request-' . preg_replace('/[^0-9a-f]/', '', $tag) . '.json';
    }

    public static function writeRequest(array $req, string $tag): void
    {
        foreach (glob(self::REQUEST_DIR . '/login-request-*.json') ?: [] as $old) {
            if (time() - (int)@filemtime($old) > self::REQUEST_TTL) {
                @unlink($old); // left behind by a session whose call never reached the engine
            }
        }
        RootFile::writePrivate(self::requestFile($tag), (string)json_encode($req));
    }

    /** read and delete the request at once; null when there is none or it is older than 2 minutes */
    public static function takeRequest(string $tag): ?array
    {
        $file = self::requestFile($tag);
        if (!is_file($file)) {
            return null;
        }
        $req = json_decode((string)file_get_contents($file), true);
        $age = time() - (int)@filemtime($file);
        @unlink($file);
        return is_array($req) && $age <= self::REQUEST_TTL ? $req : null;
    }

    /**
     * @param array $req user, password (string|null), seed (string|null), two_step (on|off|null), session (int|null)
     * @return string|null a problem in plain words
     */
    public static function apply(array $req): ?string
    {
        $name = (string)($req['user'] ?? '');
        try {
            Config::getInstance()->lock();
            $mdl = new \OPNsense\Auth\User();
            $node = $name !== '' ? $mdl->getUserByName($name) : null;
            if (($req['password'] ?? null) !== null || ($req['seed'] ?? null) !== null) {
                if ($node === null) {
                    Config::getInstance()->unlock();
                    return 'user not found';
                }
                if (($req['password'] ?? null) !== null) {
                    $hash = $mdl->generatePasswordHash((string)$req['password']);
                    if ($hash === false || !str_starts_with((string)$hash, '$')) {
                        Config::getInstance()->unlock();
                        return 'the password could not be stored';
                    }
                    $node->password = $hash;
                    $node->pwd_changed_at = microtime(true);
                }
                if (($req['seed'] ?? null) !== null) {
                    $node->otp_seed = (string)$req['seed'];
                }
                $mdl->serializeToConfig(false, true);
            }
            $sys = Config::getInstance()->object()->system;
            if (($req['two_step'] ?? null) === 'on') {
                $found = false;
                foreach ($sys->authserver ?? [] as $s) {
                    $found = $found || (string)$s->name === Rules::SERVER;
                }
                if (!$found) {
                    $s = $sys->addChild('authserver');
                    $s->addChild('refid', uniqid());
                    $s->addChild('type', 'totp');
                    $s->addChild('name', Rules::SERVER);
                    $s->addChild('otpLength', (string)Rules::DIGITS);
                    $s->addChild('timeWindow', '');
                    $s->addChild('graceperiod', '');
                    $s->addChild('passwordFirst', '');
                }
                $sys->webgui->authmode = Rules::authmodeOn();
            } elseif (($req['two_step'] ?? null) === 'off') {
                $sys->webgui->authmode = Rules::LOCAL;
            }
            if (($req['session'] ?? null) !== null) {
                $sys->webgui->session_timeout = (string)(int)$req['session'];
            }
            Config::getInstance()->save();
            Config::getInstance()->unlock();
        } catch (\Throwable $e) {
            Config::getInstance()->unlock();
            return Secrets::mask($e->getMessage());
        }
        return null;
    }

    /** a new password also goes to the system account (console, SSH); null when that worked */
    private static function syncSystemUser(array $req): ?string
    {
        $name = (string)($req['user'] ?? '');
        if ($name === '' || ($req['password'] ?? null) === null) {
            return null;
        }
        return Configd::syncProblem((string)(new Backend())->configdpRun('auth sync user', [$name]));
    }

    /** the change in plain words (the backup summary and the event) */
    public static function summary(array $req): string
    {
        $parts = [];
        if (($req['password'] ?? null) !== null) {
            $parts[] = Text::t('New password for %s', (string)$req['user']);
        }
        if (($req['two_step'] ?? null) === 'on') {
            $parts[] = Text::t('Two-step login on for %s', (string)$req['user']);
        } elseif (($req['two_step'] ?? null) === 'off') {
            $parts[] = Text::t('Two-step login off');
        }
        if (($req['session'] ?? null) !== null) {
            $parts[] = Text::t('Log out after %s minutes without activity', (int)$req['session']);
        }
        return implode(', ', $parts);
    }

    /**
     * @return array status ok|failed, backup, summary, message
     */
    public static function change(array $req, ?string $caller): array
    {
        $snaps = new Snapshots();
        try {
            $backup = $snaps->current() ?? $snaps->create('auto', 'before a change', 'open');
        } catch (\Throwable $e) {
            return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was changed: %s', $e->getMessage())];
        }
        $summary = self::summary($req);
        $problem = self::apply($req);
        // the web GUI login did change: the confirm window still opens, the person saves again later
        $sync = $problem === null ? self::syncSystemUser($req) : null;
        if ($sync !== null) {
            (new Events())->add('config.apply_failed', 'error', 'CalmWall', Configd::syncWarning($sync));
        }
        $snaps->update($backup['id'], ['status' => $problem === null ? 'done' : 'failed', 'summary' => $summary, 'caller' => $caller]);
        $snaps->prune();
        (new Events())->add('login.changed', $problem === null ? 'info' : 'error', 'CalmWall', $problem === null
            ? Text::t('Router login changed: %s.', $summary)
            : Text::t('The router login could not be changed (%s): %s', $summary, $problem));
        return $problem === null
            ? ['status' => 'ok', 'backup' => $backup['id'], 'summary' => $summary] + ($sync !== null ? ['warning' => Configd::syncWarning($sync)] : [])
            : ['status' => 'failed', 'backup' => $backup['id'], 'summary' => $summary,
                'message' => Text::t('The router login could not be changed: %s', $problem)];
    }

    /**
     * So a confirm can only come from the new login; API keys have no such session.
     * @return int sessions ended
     */
    public static function endSessions(): int
    {
        $n = 0;
        foreach (glob(self::SESSIONS . '/sess_*') ?: [] as $f) {
            if (@filesize($f) > 0 && str_contains((string)@file_get_contents($f), 'Username|')) {
                $n += @unlink($f) ? 1 : 0;
            }
        }
        return $n;
    }
}
