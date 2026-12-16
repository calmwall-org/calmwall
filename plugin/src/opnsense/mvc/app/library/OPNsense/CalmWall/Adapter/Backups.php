<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;
use OPNsense\CalmWall\Engine\Secrets;

/** Backups from the web GUI: everything goes through configd as root; only metadata comes back */
class Backups
{
    public static function call(string $action, array $args = [], int $timeout = 60): array
    {
        $out = (new Backend())->configdpRun("calmwall $action", $args, false, $timeout);
        $result = json_decode(trim((string)$out), true);
        return is_array($result) ? $result
            : ['status' => 'error', 'message' => Text::t('The CalmWall engine did not answer: %s', Secrets::said((string)$out))];
    }

    /** before every save of the CalmWall model (later it would hold the change); config not locked */
    public static function beforeChange(): bool
    {
        return (self::call('snapshot_open')['status'] ?? '') === 'ok';
    }

    /** hashed GUI user: after the LAN moves, the same person confirms from a new address and login */
    public static function userTag(): string
    {
        $user = (string)($_SERVER['PHP_AUTH_USER'] ?? '') !== '' ? '' : (string)($_SESSION['Username'] ?? '');
        return $user === '' ? '' : substr(hash('sha256', 'user:' . $user), 0, 32);
    }

    /** who asks, for the events: "page:<user>:<tab>" or "key:<user>"; '' when the user name does not fit */
    public static function source(string $user, string $tab): string
    {
        if (preg_match('/^[A-Za-z0-9._@-]{1,64}$/', $user) !== 1) {
            return '';
        }
        if ((string)($_SERVER['PHP_AUTH_USER'] ?? '') !== '') {
            return "key:$user";
        }
        return "page:$user" . (preg_match('/^[0-9a-f]{8}$/', $tab) === 1 ? ":$tab" : '');
    }

    public static function callerTag(): string
    {
        // an API key request gets a fresh session each time: bind it to the key
        $key = (string)($_SERVER['PHP_AUTH_USER'] ?? '');
        $who = $key !== '' ? 'key:' . $key : 'session:' . session_id();
        return substr(hash('sha256', $who), 0, 32);
    }

    /** a backup row for the API: no secrets, plain words */
    public static function row(array $m): array
    {
        $summary = (string)($m['summary'] ?? '');
        $title = match (true) {
            $m['kind'] === 'manual' => $m['note'] !== '' ? Text::t('Manual backup: %s', $m['note']) : Text::t('Manual backup'),
            $m['kind'] === 'update' => Text::t('Before the update to %s', (string)($m['reason'] ?? '')),
            $m['status'] === 'open' => Text::t('Before the change that is being made now'),
            $m['status'] === 'discarded' => Text::t('Before a change that was not applied'),
            $summary !== '' => Text::t('Before: %s', $summary),
            default => Text::t('Automatic backup'),
        };
        return ['id' => $m['id'], 'time' => (int)$m['time'], 'kind' => $m['kind'], 'status' => $m['status'],
            'title' => $title, 'summary' => $summary, 'note' => (string)($m['note'] ?? ''), 'size' => (int)$m['size'],
            'calmwall_version' => (string)($m['calmwall_version'] ?? ''), 'failed' => $m['status'] === 'failed'];
    }
}
