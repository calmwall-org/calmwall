<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Every "%s" configd passes to the root-run CalmWall scripts is checked against its kind first;
 * anything that does not fit becomes the kind's empty value (null for an address).
 */
final class ConfigdArgs
{
    public const BACKUP_ID = '/^\d{8}-\d{6}-[0-9a-f]{4}$/';

    /** action (as in actions_calmwall.conf) => the kind of each "%s", in order */
    public const SPEC = [
        'apply' => ['ip', 'hex', 'hex', 'source', 'hex'],
        'plan' => ['ip'],
        'repair' => ['ip', 'hex', 'source'],
        'protection' => ['ip'],
        'scanners' => ['scanners', 'ip'],
        'snapshot_create' => ['note'],
        'snapshot_delete' => ['backup'],
        'restore_preview' => ['backup'],
        'restore' => ['backup', 'ip', 'hex'],
        'confirm' => ['hex', 'ip', 'hex', 'hex'],
        'pending' => ['ip', 'hex', 'hex'],
        'updates' => ['updates', 'update_key', 'update_how'],
        'login' => ['ip', 'hex', 'hex'],
        'dnstest' => ['dns_mode', 'dns_providers', 'flag'],
        'leave_plan' => ['flag'],
        'ids_job_start' => ['hex', 'ids_op', 'note'],
        'ids_job_seen' => ['hex'],
    ];

    /** kinds that are one of a fixed set of words */
    private const WORDS = [
        'scanners' => ['watch', 'unblock'],
        'updates' => ['status', 'check', 'answer', 'install', 'install_opnsense', 'undo', 'cron', 'finish', 'boot'],
        'update_key' => ['calmwall', 'minor', 'major', 'now', '0', '1'],
        'update_how' => ['later', 'skip'],
        'dns_mode' => ['dot', 'plain', 'recursive', 'current'],
        'dns_providers' => ['both', 'cloudflare', 'quad9'],
        'flag' => ['0', '1'],
        'ids_op' => ['set', 'allow', 'unallow', 'try_block'],
    ];

    /** @return list<string|null> one checked value per "%s" of the action */
    public static function read(string $action, array $args): array
    {
        $out = [];
        foreach (self::SPEC[$action] ?? [] as $i => $kind) {
            $v = $args[$i] ?? '';
            $out[] = self::value($kind, is_string($v) ? $v : '');
        }
        return $out;
    }

    /**
     * Only an address, lower-case hex, a backup id, base64url or a fixed word comes back: safe as a
     * file name part, a URL part, a shell word and HTML text.
     *
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     * @psalm-taint-escape url_component
     * @psalm-taint-escape url_path
     * @psalm-taint-escape shell
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    public static function value(string $kind, string $v): ?string
    {
        return match ($kind) {
            'ip' => filter_var($v, FILTER_VALIDATE_IP) !== false ? $v : null,
            'hex' => preg_match('/^[0-9a-f]{1,64}$/', $v) === 1 ? $v : '',
            // who asked: page|key, the OPNsense user, the browser tab (Changes::by)
            'source' => preg_match('/^(page|key):[A-Za-z0-9._@-]{1,64}(:[0-9a-f]{8})?$/', $v) === 1 ? $v : '',
            'backup' => $v === 'last' || preg_match(self::BACKUP_ID, $v) === 1 ? $v : '',
            // a note as base64url (any text, never a space or quote on the command line); UTF-8 text
            // never starts with "-" or "_" in base64url, so nothing can look like an option
            'note' => preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,1099}$/', $v) === 1 ? $v : '',
            default => in_array($v, self::WORDS[$kind] ?? [], true) ? $v : '',
        };
    }
}
