<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\Repository;

/** What the router has of the signed CalmWall repository (Engine\Repository decides) */
final class RepositoryFacts
{
    private const PKG = '/usr/local/sbin/pkg';
    private const PKG_CW = '/usr/bin/timeout -f 120 ' . self::PKG . ' -R ' . Repository::REPOS;

    /** @param string $verify the last catalogue check (Repository::verifyResult) */
    public static function facts(string $verify): array
    {
        exec(self::PKG . " query '%Fp' os-calmwall 2>/dev/null", $files, $rc);
        if ($rc !== 0 || !in_array(Repository::CONF, $files, true)) {
            return ['shipped' => false, 'changed' => [], 'extra' => [], 'verify' => $verify];
        }
        // pkg -R reads every file in repos/ and every key in fingerprints/, so all of it counts
        $owned = array_values(array_filter($files, fn($f) => str_starts_with($f, Repository::DIR . '/')));
        // lines like "missing file /x" or "checksum mismatch for /x"
        exec(self::PKG . ' check -s -q os-calmwall 2>&1', $report);
        $changed = [];
        foreach ($owned as $path) {
            foreach ($report as $line) {
                if (str_ends_with(rtrim($line), ' ' . $path)) {
                    $changed[] = $path;
                }
            }
        }
        $extra = [];
        // a removed directory shows as missing files above
        $found = is_dir(Repository::DIR)
            ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(Repository::DIR, \FilesystemIterator::SKIP_DOTS)) : [];
        foreach ($found as $file) {
            if (!in_array($file->getPathname(), $owned, true)) {
                $extra[] = $file->getPathname();
            }
        }
        return ['shipped' => true, 'changed' => $changed, 'extra' => $extra, 'verify' => $verify];
    }

    /** for the Updates page: state, url and the fingerprint to read out */
    public static function summary(string $verify, int $okAt = 0): array
    {
        $f = self::facts($verify);
        $state = Repository::state($f);
        if ($state === 'none') {
            return ['state' => 'none'];
        }
        // the CalmWall row says "up to date" only after a verified catalogue ($okAt)
        $fp = Repository::fingerprint((string)@file_get_contents(Repository::TRUSTED));
        $spare = Repository::fingerprint((string)@file_get_contents(Repository::SPARE));
        return ['state' => $state, 'url' => Repository::url((string)@file_get_contents(Repository::CONF)),
            'fingerprint' => $fp === '' ? [] : Repository::readable($fp),
            'spare' => $spare === '' ? [] : Repository::readable($spare),
            'verify' => $verify, 'ok_at' => $okAt];
    }

    /**
     * Fetch and verify our catalogue. The package is annotated as ours: pkg offers updates only from
     * the repository a package came from, and an image or `pkg add` marks it otherwise.
     * @return array ['verify' => Repository::verifyResult or '', 'version' => offered version or '']
     */
    public static function refresh(): array
    {
        if (!self::facts('')['shipped']) {
            return ['verify' => '', 'version' => ''];
        }
        exec(self::PKG . ' query %R os-calmwall 2>/dev/null', $from);
        if (trim($from[0] ?? '') !== Repository::NAME) {
            exec(self::PKG . ' annotate -y -q -M os-calmwall repository ' . Repository::NAME . ' 2>/dev/null', $o, $rc);
            if ($rc !== 0) {
                exec(self::PKG . ' annotate -y -q -A os-calmwall repository ' . Repository::NAME . ' 2>/dev/null');
            }
        }
        exec(self::PKG_CW . ' update -f -r ' . Repository::NAME . ' 2>&1', $out, $rc);
        $verify = Repository::verifyResult($rc, implode("\n", $out));
        $version = '';
        if ($verify === 'ok') {
            exec(self::PKG_CW . ' rquery -U -r ' . Repository::NAME . " '%v' os-calmwall 2>/dev/null", $v);
            $version = preg_match('/^\d+\.\d+(\.\d+)?(_\d+)?$/', trim($v[0] ?? '')) ? trim($v[0]) : '';
        }
        return ['verify' => $verify, 'version' => $version];
    }

    /** a field of os-calmwall in our catalogue as fetched by the last check (pkg-query format) */
    public static function query(string $format): string
    {
        return (string)shell_exec(self::PKG_CW . ' rquery -U -r ' . Repository::NAME . ' ' . escapeshellarg($format) . ' os-calmwall 2>/dev/null');
    }
}
