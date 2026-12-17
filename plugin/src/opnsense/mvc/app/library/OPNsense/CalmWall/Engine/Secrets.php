<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */
namespace OPNsense\CalmWall\Engine;

/**
 * nothing secret in logs or traces: no API keys, secrets, passwords or tokens in syslog,
 * the event log or a stack trace; every text CalmWall logs goes through mask()
 */
final class Secrets
{
    public const MASK = '***';

    /** names whose value is secret: password=…, "api_secret": "…", Token: …, psk … */
    private const NAMES = 'pass(?:word|wd|phrase|wordenc)?|bindpw|community|secret|api_?secret|api_?key|apikey|key_?secret|token|access_?token|refresh_?token|'
        . 'auth(?:orization)?|bearer|cookie|session(?:_?id)?|psk|pre_?shared_?key|private_?key|privkey|otp|t?otp_?seed|seed|otp_?uri|repeat|credentials?';

    /** by default PHP writes the start of every string argument into traces, API key and secret included */
    public static function quietTraces(): void
    {
        @ini_set('zend.exception_ignore_args', '1');
    }

    public static function mask(string $text): string
    {
        if ($text === '') {
            return $text;
        }
        $m = self::MASK;
        // authorization: Basic …/Bearer … (HTTP headers, curl -H)
        $text = preg_replace('/\b(authorization\s*[:=]\s*)(basic|bearer|digest)\s+[^\s"\',;]+/i', '$1$2 ' . $m, $text);
        // URLs with a user and a password: https://user:pass@host -> https://***@host
        $text = preg_replace('#\b([a-z][a-z0-9+.-]*://)[^/\s:@]+:[^/\s@]+@#i', '$1' . $m . '@', $text);
        // curl -u key:secret / --user key:secret
        $text = preg_replace('/(\s(?:-u|--user)\s+)[^\s]+/', '$1' . $m, $text);
        // name = value, name: value, "name": "value", name=value (query strings, JSON, ini, logs)
        $n = self::NAMES;
        $text = preg_replace('/(["\']?\b[\w.-]*(?:' . $n . ')\b["\']?\s*[:=]\s*)("[^"]*"|\'[^\']*\'|[^\s,;&}\]]+)/i',
            '$1' . $m, $text);
        // <password>…</password> in config XML: a short or dotted hash has no shape to find it by
        $text = preg_replace('#(<([\w.-]*(?:' . $n . '|key))\b[^<>]*>)[^<]*(</\2\s*>)#i', '$1' . $m . '$3', $text);
        // arguments in PHP stack frames: #11 /path(289): Class->fn('abc...', 'def...') -> fn(***)
        $text = preg_replace_callback('/^(#\d+ [^\n]*?\(\d+\): [^\n(]*\()(.*)(\))$/m',
            fn($x) => $x[1] . ($x[2] === '' ? '' : $m) . $x[3], $text);
        // TOTP secrets (base32, 16+ characters) and otpauth:// links that carry them
        $text = preg_replace('#otpauth://[^\s"\']+#i', 'otpauth://' . $m, $text);
        $text = preg_replace('/(?<![A-Za-z0-9])[A-Z2-7]{16,}={0,6}(?![A-Za-z0-9])/', $m, $text);
        // long random tokens (API keys and secrets are 80 characters): upper case, lower case and digits
        $text = preg_replace_callback('#(?<![\w+/=-])[A-Za-z0-9+/_-]{32,}={0,2}(?![\w+/=-])#',
            fn($x) => self::looksRandom($x[0]) ? $m : $x[0], $text);
        return $text;
    }

    /** a token with upper, lower and digits that is not a path (paths are split by "/") */
    private static function looksRandom(string $s): bool
    {
        if (!preg_match('/[A-Z]/', $s) || !preg_match('/[a-z]/', $s) || !preg_match('/\d/', $s)) {
            return false;
        }
        // base64 with "/" inside: a path has words between the slashes, a token has random parts
        $parts = array_filter(explode('/', $s), fn($p) => $p !== '');
        return count($parts) > 0 && max(array_map('strlen', $parts)) >= 16 && !preg_match('#^[a-z0-9._-]+(/[a-z0-9._-]+)+$#', $s);
    }

    /** what another process said, masked and valid UTF-8 so it never breaks a JSON answer */
    public static function clean(string $out): string
    {
        return self::mask(trim(mb_scrub($out, 'UTF-8')));
    }

    /** what another process said, for an answer: masked and at most 300 characters; all of it, masked, to syslog */
    public static function said(string $out): string
    {
        $text = self::clean($out);
        if ($text !== '') {
            syslog(LOG_ERR, 'calmwall: ' . $text);
        }
        return mb_strlen($text) > 300 ? mb_substr($text, 0, 300) . '…' : $text;
    }

    /** an exception for a log line: its class and masked message, never its trace arguments */
    public static function exception(\Throwable $e): string
    {
        return self::mask(get_class($e) . ': ' . $e->getMessage());
    }
}
