<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * The signed CalmWall package repository on the router. Pure: the adapter passes what it found.
 * Updates come only from there, while its files are the shipped ones and the last catalogue matched the key.
 */
final class Repository
{
    public const NAME = 'CalmWall';
    // a directory of its own, read only through pkg -R: OPNsense's update check never sees it, so
    // a CalmWall repository that is down or wrongly signed cannot hide OPNsense's own updates
    public const DIR = '/usr/local/etc/calmwall/pkg';
    public const REPOS = self::DIR . '/repos';
    public const CONF = self::REPOS . '/CalmWall.conf';
    public const FINGERPRINTS = self::DIR . '/fingerprints/CalmWall';
    // the release key, and the spare one that signs only when the release key is lost or stolen
    public const TRUSTED = self::FINGERPRINTS . '/trusted/calmwall';
    public const SPARE = self::FINGERPRINTS . '/trusted/calmwall-spare';

    /** none: this package has no repository; ok; changed: settings not the shipped ones; unverified: the key did not match */
    public const STATES = ['none', 'ok', 'changed', 'unverified'];

    /**
     * @param array $f ['shipped' => bool (the package owns the settings), 'changed' => string[] (its
     *   files there missing or different), 'extra' => string[] (files there the package does not
     *   own), 'verify' => ok|failed|unreachable|'' (the last catalogue check)]
     */
    public static function state(array $f): string
    {
        if (empty($f['shipped'])) {
            return 'none';
        }
        if (!empty($f['changed']) || !empty($f['extra'])) {
            return 'changed';
        }
        // an unreachable server is no trust problem: the update check says so on its own
        return ($f['verify'] ?? '') === 'failed' ? 'unverified' : 'ok';
    }

    /**
     * ok, failed (signature or key) or unreachable. A catalogue of another key exits 0
     * ("No trusted public keys found"), so the words decide, not the exit code.
     */
    public static function verifyResult(int $rc, string $output): string
    {
        if (preg_match('/signature|fingerprint|verif|trusted|revoked/i', $output)) {
            return 'failed';
        }
        return $rc === 0 ? 'ok' : 'unreachable';
    }

    /** the fingerprint from the shipped file, '' if it has none */
    public static function fingerprint(string $file): string
    {
        return preg_match('/^\s*fingerprint\s*:\s*"?([0-9a-f]{64})"?\s*$/m', $file, $m) ? $m[1] : '';
    }

    /** the url from the shipped settings, with ${ABI} as it stands */
    public static function url(string $conf): string
    {
        return preg_match('/^\s*url\s*:\s*"([^"]+)"/m', $conf, $m) ? $m[1] : '';
    }

    /** for reading out: groups of four, two lines */
    public static function readable(string $fingerprint): array
    {
        $groups = str_split($fingerprint, 4);
        return [implode(' ', array_slice($groups, 0, 8)), implode(' ', array_slice($groups, 8))];
    }

    /** the CalmWall row may be installed only from our repository while it is trusted */
    public static function whyNot(string $state, string $offeredBy): string
    {
        if ($state === 'changed' || $state === 'unverified') {
            return Text::t('CalmWall updates cannot be verified, so none is installed. See Health.');
        }
        if ($state !== 'ok' || $offeredBy !== self::NAME) {
            return Text::t('CalmWall installs its updates only from the signed CalmWall repository.');
        }
        return '';
    }

    /** days without a verified CalmWall catalogue before Health says so */
    public const UNREACHED_DAYS = 7;

    /**
     * A blocked or down server would look like "no update" otherwise. A router that never reached it
     * counts from its first check, so a new router is not amber at once.
     */
    public static function unreached(int $okAt, int $firstAt, int $lastCheck, string $verify, int $now): ?array
    {
        $since = $okAt > 0 ? $okAt : $firstAt;
        if ($lastCheck === 0 || $since === 0 || $verify === 'ok' || $now - $since < self::UNREACHED_DAYS * 86400) {
            return null;
        }
        return [Text::t('CalmWall\'s update server could not be reached'),
            ($okAt > 0 ? Text::t('Since %s, no list of CalmWall updates could be fetched, so CalmWall does not know whether one is waiting.', Text::date($okAt))
                : Text::t('No list of CalmWall updates could be fetched yet, so CalmWall does not know whether one is waiting.'))
            . ' ' . Text::t('Check that the router\'s internet connection and website names work, then press Check now on the Updates page.')];
    }

    /** the Health line, null while all is well */
    public static function health(string $state): ?array
    {
        return match ($state) {
            'changed' => [Text::t('CalmWall updates cannot be verified'),
                Text::t('The settings of the CalmWall update repository on this router were changed. CalmWall installs no update until the package is installed again.')
                . ' ' . Text::t('Compare the fingerprint on the Updates page with the one on calmwall.org.')],
            'unverified' => [Text::t('CalmWall updates cannot be verified'),
                Text::t('The last list of CalmWall updates was not signed with the CalmWall key. CalmWall installs no update.')
                . ' ' . Text::t('Compare the fingerprint on the Updates page with the one on calmwall.org.')],
            default => null,
        };
    }
}
