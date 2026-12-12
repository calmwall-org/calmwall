<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * The router login uses OPNsense's own TOTP server; nothing is switched without a code the person
 * typed and the router checked. Pure.
 */
final class Login
{
    /** OPNsense allows only [a-z0-9_+-. ] in server names */
    public const SERVER = 'CalmWall login with code';
    public const LOCAL = 'Local Database';
    public const DIGITS = 6;
    public const STEP = 30;
    public const GRACE = 10;
    /** recommended session timeout in minutes; OPNsense's default is 240 */
    public const SESSION_MINUTES = 60;
    public const DEFAULT_SESSION = 240;
    public const MIN_PASSWORD = 12;
    /** a verified code is good for this long before the switch (seconds) */
    public const VERIFIED_FOR = 600;

    public static function base32Decode(string $s): string
    {
        $s = strtoupper(preg_replace('/[\s=]/', '', $s));
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($s) as $ch) {
            $v = strpos($alphabet, $ch);
            if ($v === false) {
                return '';
            }
            $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }

    public static function base32Encode(string $raw): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($raw) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    /** RFC 6238 code of a raw secret at a moment (as OPNsense's TOTP::calculateToken) */
    public static function code(string $secret, int $moment, int $digits = self::DIGITS, int $step = self::STEP, string $algo = 'sha1'): string
    {
        $counter = intdiv($moment, $step);
        $binary = pack('N2', ($counter >> 32) & 0xffffffff, $counter & 0xffffffff);
        $hash = hash_hmac($algo, $binary, $secret, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0xf;
        $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
        return str_pad((string)($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /** a code the person typed for a base32 seed, now ± GRACE (OPNsense's window) */
    public static function verify(string $seed, string $typed, int $now): bool
    {
        $typed = preg_replace('/\s+/', '', $typed);
        $secret = self::base32Decode($seed);
        if ($secret === '' || !preg_match('/^\d{' . self::DIGITS . '}$/', $typed)) {
            return false;
        }
        foreach ([-self::GRACE, 0, self::GRACE] as $d) {
            if (hash_equals(self::code($secret, $now + $d), $typed)) {
                return true;
            }
        }
        return false;
    }

    /** the link for authenticator apps (any app, also Yubico Authenticator) */
    public static function otpUri(string $seed, string $user, string $host): string
    {
        $label = rawurlencode('CalmWall ' . $host) . ':' . rawurlencode($user);
        return sprintf('otpauth://totp/%s?secret=%s&issuer=%s&digits=%d&period=%d', $label, $seed,
            rawurlencode('CalmWall ' . $host), self::DIGITS, self::STEP);
    }

    /**
     * @param array $f authmode: list of server names; servers: name => type; users: list of
     *   [name, uid, disabled, seed (bool), api (bool: has an API key)]; session_timeout: minutes or null; password_default: bool, null = not known
     * @return array two_step: on | off | weak (the password alone still works); session: minutes;
     *   others: users who lose the router page; api_users: no code but an API key, so not affected
     */
    public static function state(array $f, string $me = 'root'): array
    {
        $modes = array_values(array_filter($f['authmode'] ?? [], fn($m) => $m !== ''));
        $modes = $modes === [] ? [self::LOCAL] : $modes;
        $totp = array_values(array_filter($modes, fn($m) => in_array($f['servers'][$m] ?? ($m === self::LOCAL ? 'local' : ''), ['totp', 'ldap-totp'], true)));
        $two = $totp === [] ? 'off' : (count($totp) === count($modes) ? 'on' : 'weak');
        $me_ = null;
        foreach ($f['users'] ?? [] as $u) {
            if ((string)$u['name'] === $me) {
                $me_ = $u;
            }
        }
        return [
            'two_step' => $two,
            'mine' => $me_ !== null && !empty($me_['seed']),
            'session' => (int)($f['session_timeout'] ?? 0) > 0 ? (int)$f['session_timeout'] : self::DEFAULT_SESSION,
            'others' => self::othersWithoutCode($f['users'] ?? [], $me),
            'api_users' => self::othersWithoutCode($f['users'] ?? [], $me, true),
            // null: not known (the hash could not be read)
            'password_default' => array_key_exists('password_default', $f) && $f['password_default'] === null ? null : !empty($f['password_default']),
        ];
    }

    /**
     * Active users other than $me who have no code. $api false: those without an API key (they cannot
     * open the router page after the switch); true: those with one (an API key keeps working).
     */
    public static function othersWithoutCode(array $users, string $me, bool $api = false): array
    {
        $out = [];
        foreach ($users as $u) {
            if ((string)$u['name'] !== $me && empty($u['disabled']) && empty($u['seed']) && !empty($u['api']) === $api) {
                $out[] = (string)$u['name'];
            }
        }
        sort($out);
        return $out;
    }

    /** a new password: plain rules (length only) */
    public static function passwordProblem(string $password, string $repeat): ?string
    {
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            return Text::t('Use at least %s characters. A few words you can remember work well.', self::MIN_PASSWORD);
        }
        if ($password !== $repeat) {
            return Text::t('The two passwords are not the same.');
        }
        if (strtolower($password) === 'opnsense') {
            return Text::t('Choose a password other than the installer\'s.');
        }
        return null;
    }

    /**
     * Pre-flight for "protect the login" (new password and/or two-step login).
     * @param array $req two_step (bool), verified (unix time of the checked code, 0 = none),
     *   others_ok (bool, the person ticked "I understand" for the users listed), password (bool)
     * @return array errors (empty = go)
     */
    public static function preflight(array $state, array $req, int $now): array
    {
        $errors = [];
        if (empty($req['two_step']) && empty($req['password'])) {
            $errors[] = Text::t('Nothing to change.');
        }
        if (!empty($req['two_step'])) {
            if ((int)($req['verified'] ?? 0) <= 0 || $now - (int)$req['verified'] > self::VERIFIED_FOR) {
                $errors[] = Text::t('Type a code from your authenticator app first. Nothing is switched before the router has checked one.');
            }
            if ($state['others'] !== [] && empty($req['others_ok'])) {
                $errors[] = Text::t('These users have no code of their own and could no longer open the router page: %s. Tick "I understand" or give them a code first.',
                    implode(', ', $state['others']));
            }
        }
        return $errors;
    }

    /** authmode after the switch: only the code server, never Local Database next to it */
    public static function authmodeOn(): string
    {
        return self::SERVER;
    }

    /**
     * The LAN and Trusted networks, plus any network that does not block the admin page; never the
     * internet, where OPNsense blocks it and CalmWall never opens it.
     * @return array open: names of the networks it opens from; others: uuid => name of non-trusted ones
     */
    public static function adminReach(array $networks): array
    {
        $open = ['LAN'];
        $others = [];
        foreach ($networks as $uuid => $n) {
            if (($n['state'] ?? '') === 'deleting' || !empty($n['block_admin'])) {
                continue;
            }
            $open[] = (string)$n['name'];
            if (($n['access_level'] ?? '') !== 'trusted') {
                $others[$uuid] = (string)$n['name'];
            }
        }
        return ['open' => $open, 'others' => $others];
    }

    /**
     * "Only from trusted networks" is refused while the person is connected through one of the
     * networks it would close: the page would lock them out.
     * @param ?string $callerNet uuid of the network the person is in ('lan', or null when unknown)
     */
    public static function trustedOnlyProblem(array $reach, ?string $callerNet, array $networks): ?string
    {
        if ($reach['others'] === []) {
            return Text::t('The router page already opens only from trusted networks.');
        }
        if ($callerNet !== null && isset($reach['others'][$callerNet])) {
            return Text::t('You are connected through network "%s", which is not a Trusted network. Closing the router page there would lock you out. Connect through the LAN or a Trusted network first.',
                (string)($networks[$callerNet]['name'] ?? ''));
        }
        return null;
    }

    /** the Health lines of the "Router login" block */
    /** $internetOpen: something lets connections in from the internet (Health wan_open), so "never" is not said */
    public static function healthLines(array $state, bool $ack, ?array $reach = null, bool $internetOpen = false): array
    {
        $lines = [];
        if ($reach !== null) {
            $lines[] = $reach['others'] === []
                ? ['login:router_page', 'ok', Text::t('The router page opens only from trusted networks'),
                    $internetOpen ? Text::t('Some rules let connections in from the internet; see that line below.')
                        : Text::t('Never from the internet.'), null]
                : ['login:router_page', 'warn', Text::t('The router page also opens from: %s', implode(', ', $reach['others'])),
                    Text::t('Devices there (guests, smart devices) can try to log in to your router.'),
                    ['kind' => 'link', 'label' => Text::t('Open Router login'), 'url' => '#/security']];
        }
        $lines[] = match (true) {
            $state['two_step'] === 'on' => ['login:two_step', 'ok', Text::t('Two-step login is on'),
                Text::t('The router page asks for a code from your phone and your password.'), null],
            $state['two_step'] === 'weak' => ['login:two_step', 'warn', Text::t('Two-step login can be bypassed'),
                Text::t('The router page also accepts the password alone (another login method is selected next to the code). Turn two-step login on again here to fix it.'),
                ['kind' => 'link', 'label' => Text::t('Open Router login'), 'url' => '#/security']],
            $ack => ['login:two_step', 'info', Text::t('Two-step login: off by your choice'),
                Text::t('Turn it on any time on the Router login page.'), ['kind' => 'link', 'label' => Text::t('Open Router login'), 'url' => '#/security']],
            default => ['login:two_step', 'warn', Text::t('Two-step login is off'),
                Text::t('Anyone who learns your password can change your router. With two-step login, they also need your phone.'),
                ['kind' => 'ids_off', 'label' => Text::t('Turn on'), 'url' => '#/security',
                    'second' => ['kind' => 'post', 'label' => Text::t('I understand, keep it off'), 'path' => 'security/ack_off', 'body' => ['ack' => '1']]]],
        };
        $lines[] = $state['session'] <= self::SESSION_MINUTES
            ? ['login:session', 'ok', Text::t('Logged out after %s minutes without activity', $state['session']), '', null]
            : ['login:session', 'info', Text::t('Logged out only after %s minutes without activity', $state['session']),
                Text::t('We recommend %s minutes, so a forgotten open page does not stay usable.', self::SESSION_MINUTES),
                ['kind' => 'link', 'label' => Text::t('Open Router login'), 'url' => '#/security']];
        return array_map(fn($l) => ['id' => $l[0], 'status' => $l[1], 'title' => $l[2], 'detail' => $l[3], 'action' => $l[4]], $lines);
    }

    /** an enabled user whose uid is in the admins group (facts from Adapter\Login::facts) */
    public static function isAdmin(string $user, array $facts): bool
    {
        foreach ($facts['users'] ?? [] as $u) {
            if ($user !== '' && ($u['name'] ?? null) === $user) {
                return empty($u['disabled']) && in_array((int)$u['uid'], $facts['admins'] ?? [], true);
            }
        }
        return false;
    }

    /**
     * The current password stops an open or taken-over session from setting a new one; not asked
     * for OPNsense's factory default, which everyone knows and the first setup changes.
     * @return string ok|default|wrong
     */
    public static function currentPassword(string $hash, string $given): string
    {
        if ($hash !== '' && password_verify('opnsense', $hash)) {
            return 'default';
        }
        return $hash !== '' && $given !== '' && password_verify($given, $hash) ? 'ok' : 'wrong';
    }
}
