<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * which updates are available, as three rows that are never mixed; pure: the adapter passes
 * OPNsense's firmware check (/tmp/pkg_upgrade.json), pkg audit and the compatibility data
 */
final class Updates
{
    public const CALMWALL = 'os-calmwall';
    public const KEYS = ['calmwall', 'minor', 'major'];

    /** pkg version order: 26.7.9_1 < 26.7.10, 0.2.0 < 0.2.1_1 */
    public static function compare(string $a, string $b): int
    {
        [$av, $ar] = array_pad(explode('_', $a, 2), 2, '0');
        [$bv, $br] = array_pad(explode('_', $b, 2), 2, '0');
        return version_compare($av, $bv) ?: ((int)$ar <=> (int)$br);
    }

    /** "26.7" of "26.7.9_1" */
    public static function series(string $v): string
    {
        return implode('.', array_slice(explode('.', explode('_', $v)[0]), 0, 2));
    }

    /** 0.4.0 -> 0.4.1 (a fix) is a patch; 0.4.x -> 0.5.0 is a feature release */
    public static function isPatch(string $from, string $to): bool
    {
        return self::series($from) === self::series($to) && self::compare($from, $to) < 0;
    }

    public static function rows(array $firmware, array $vulnerable, string $product, string $osVersion,
        string $cwVersion, array $compat, bool $bootEnvironments, string $repoState): array
    {
        $rows = array_fill_keys(self::KEYS, null);
        if ($firmware === []) {
            return ['checked' => false, 'problem' => null, 'rows' => $rows];
        }
        $problem = null;
        if (($firmware['connection'] ?? '') !== 'ok') {
            $problem = Text::t('OPNsense could not reach its update servers.');
        } elseif (($firmware['repository'] ?? '') !== 'ok') {
            $problem = Text::t('OPNsense could not verify its update servers.');
        }
        $upgrades = [];
        foreach ((array)($firmware['upgrade_packages'] ?? []) as $p) {
            if (is_array($p) && isset($p['name'], $p['new_version'])) {
                $upgrades[(string)$p['name']] = $p;
            }
        }
        $security = array_values(array_intersect(array_keys($upgrades), $vulnerable)) !== [];
        $reboot = (string)($firmware['upgrade_needs_reboot'] ?? '0') === '1';

        if (isset($upgrades[self::CALMWALL]) && self::compare($cwVersion, (string)$upgrades[self::CALMWALL]['new_version']) < 0) {
            $to = (string)$upgrades[self::CALMWALL]['new_version'];
            $why = Repository::whyNot($repoState, (string)($upgrades[self::CALMWALL]['repository'] ?? ''));
            $rows['calmwall'] = ['key' => 'calmwall', 'current' => $cwVersion, 'version' => $to, 'security' => false,
                'compat' => 'tested', 'issue' => '', 'reboot' => false, 'patch' => self::isPatch($cwVersion, $to),
                'through_calmwall' => $why === '', 'why_not' => $why];
        }
        if (isset($upgrades[$product]) && self::compare($osVersion, (string)$upgrades[$product]['new_version']) < 0) {
            $to = (string)$upgrades[$product]['new_version'];
            $c = Compat::status($compat, $to, false);
            $rows['minor'] = ['key' => 'minor', 'current' => $osVersion, 'version' => $to, 'security' => $security,
                'compat' => $c['status'], 'issue' => $c['issue'], 'reboot' => $reboot, 'patch' => false,
                'through_calmwall' => $bootEnvironments,
                'why_not' => $bootEnvironments ? '' : Text::t('Updating through CalmWall needs ZFS boot environments, which this router does not have.')];
        }
        $major = trim((string)($firmware['upgrade_major_version'] ?? ''));
        if ($major !== '' && self::compare(self::series($osVersion), self::series($major)) < 0) {
            $c = Compat::status($compat, $major, true);
            $why = '';
            if (!$bootEnvironments) {
                $why = Text::t('Updating through CalmWall needs ZFS boot environments, which this router does not have.');
            } elseif ($c['status'] !== 'tested') {
                $why = Text::t('CalmWall has not been tested with OPNsense %s yet.', self::series($major));
            }
            $rows['major'] = ['key' => 'major', 'current' => $osVersion, 'version' => $major, 'security' => false,
                'compat' => $c['status'], 'issue' => $c['issue'], 'reboot' => true, 'patch' => false,
                'through_calmwall' => $why === '', 'why_not' => $why];
        }
        return ['checked' => true, 'problem' => $problem, 'rows' => $rows];
    }

    /**
     * the "what's new" items of one version from a package description:
     * "Plugin Changelog" ... "0.4.1" then "* item" lines (continued lines are indented)
     */
    public static function notes(string $descr, string $version): array
    {
        $plain = explode('_', $version)[0];
        $items = [];
        $in = false;
        foreach (preg_split('/\R/', $descr) as $line) {
            if (preg_match('/^\d+\.\d+(\.\d+)?$/', trim($line))) {
                $in = trim($line) === $plain;
                continue;
            }
            if (!$in) {
                continue;
            }
            if (str_starts_with($line, '* ')) {
                $items[] = trim(substr($line, 2));
            } elseif (trim($line) !== '' && $items !== []) {
                $items[count($items) - 1] .= ' ' . trim($line);
            }
        }
        return array_slice($items, 0, 10);
    }

    /**
     * the security sentence of OPNsense's release notes (downloaded by its update check) for a newer version;
     * a revision of the installed version (26.7.9_1 -> 26.7.9_3) has no notes of its own
     */
    public static function securityNote(string $changelog, string $current, string $new): string
    {
        $plain = fn($v) => explode('_', $v)[0];
        if ($changelog === '' || $plain($current) === $plain($new)) {
            return '';
        }
        $intro = preg_split('/\R\s*\R/', explode('Here are the full patch notes', $changelog)[0]);
        foreach (array_slice($intro, 1) as $para) {
            $text = trim(preg_replace('/\s+/', ' ', $para));
            foreach (preg_split('/(?<=[.!?])\s+/', $text) as $sentence) {
                if (stripos($sentence, 'security') !== false) {
                    return mb_strlen($sentence) > 220 ? mb_substr($sentence, 0, 217) . '…' : $sentence;
                }
            }
        }
        return '';
    }

    /** the CalmWall changes made since an update (Undo of an OPNsense update) */
    public static function changesSince(array $events, int $since): array
    {
        $prefixes = ['network.', 'config.', 'snapshot.', 'rules.', 'firewall.', 'exception.'];
        $out = [];
        foreach ($events as $e) {
            if ((int)($e['time'] ?? 0) <= $since) {
                continue;
            }
            foreach ($prefixes as $p) {
                if (str_starts_with((string)($e['type'] ?? ''), $p)) {
                    $out[] = ['time' => (int)$e['time'], 'message' => (string)($e['message'] ?? '')];
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * one look at Health after an update, compared with the whole Health from before it: two looks
     * in a row decide, one look alone changes no verdict; an hour without a verdict is a problem
     */
    public static function look(array $last, bool $read, array $now, int $time, int $unread, int $hour): array
    {
        $result = (string)($last['result'] ?? 'checking');
        $lines = (array)($last['new_fails'] ?? []);
        $bad = $last['bad'] ?? null;
        $since = 0;
        if (!$read) {
            $since = (int)($last['unread_since'] ?? 0) ?: $time;
            // the lines a problem already names stay; an unread Health does not replace them
            if ($time - $since >= $unread && $result !== 'problem') {
                [$result, $lines] = ['problem', ['health']];
            }
        } else {
            $new = array_values(array_diff($now, (array)($last['health_before'] ?? [])));
            if ($bad === ($new !== [])) {
                $result = $new !== [] ? 'problem' : 'installed';
            }
            $bad = $new !== [];
            if ($bad || $result === 'installed') {
                $lines = $new;
            }
        }
        $hourLeft = $time - (int)($last['time'] ?? $time) < $hour;
        if (!$hourLeft && $result === 'checking') {
            [$result, $lines] = ['problem', $lines ?: ['unsettled']]; // a fail that kept coming back
        }
        // a problem is watched until it ends, however late
        $looking = $hourLeft || $result === 'problem';
        $soon = !$read || ($bad && $result !== 'problem') || (!$bad && $result !== 'installed');
        return ['result' => $result, 'new_fails' => $lines, 'bad' => $bad, 'unread_since' => $since,
            'looking' => $looking, 'soon' => $soon];
    }

    /**
     * an OPNsense update job after its restart: the boot finishes it once services had time to come up;
     * $booted is called only for such a job: status is read on every page
     */
    public static function settling(?array $job, callable $booted, int $now, int $settle): ?array
    {
        if (($job['kind'] ?? '') !== 'opnsense') {
            return null;
        }
        $booted = (int)$booted();
        if ($booted <= (int)($job['started'] ?? 0)) {
            return null;
        }
        return ['since' => $booted, 'until' => $booted + $settle, 'uptime' => max(0, $now - $booted)];
    }

    /** did an OPNsense update reach its target? (a major lands as e.g. 27.1 or 27.1_2) */
    public static function reached(string $installed, string $target, bool $major): bool
    {
        return $major ? self::series($installed) === self::series($target) : self::compare($installed, $target) >= 0;
    }

    /**
     * night install of a CalmWall fix: only with "install automatically", only a
     * patch version, only when nothing is wrong and no change waits for its confirm
     */
    public static function nightInstall(?array $row, string $mode, bool $healthFail, bool $windowOpen): bool
    {
        return $row !== null && $mode === 'auto' && !empty($row['patch']) && !empty($row['through_calmwall']) && !$healthFail && !$windowOpen;
    }
}
