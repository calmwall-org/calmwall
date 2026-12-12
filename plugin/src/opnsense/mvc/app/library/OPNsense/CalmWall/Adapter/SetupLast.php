<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\Core\Config;

/**
 * The wizard's answers outside config.xml, so after a rollback of the first setup the person tries
 * again with the same answers and address plan.
 */
final class SetupLast
{
    public const FILE = '/conf/calmwall/setup-last.json';

    /** the first setup is applied now: keep its answers */
    public static function keep(): void
    {
        $mdl = new CalmWall();
        $answers = json_decode((string)$mdl->settings->setup_answers, true);
        if ((string)$mdl->settings->setup_state !== 'done' && is_array($answers)) {
            RootFile::writePrivate(self::FILE, (string)json_encode(['answers' => $answers, 'time' => time()]), LOCK_EX);
        }
    }

    /** after the rollback of the first setup; answers saved since then are never overwritten */
    public static function putBack(): void
    {
        $last = json_decode((string)@file_get_contents(self::FILE), true);
        if (!is_array($last['answers'] ?? null)) {
            return;
        }
        self::change(function (CalmWall $mdl) use ($last) {
            if ((string)$mdl->settings->setup_state === 'done' || (string)$mdl->settings->setup_answers !== '') {
                return false;
            }
            $mdl->settings->setup_answers = json_encode($last['answers'] + ['put_back' => true]);
            if ((string)$mdl->settings->address_base === '') {
                $mdl->settings->address_base = (string)($last['answers']['address_base'] ?? '');
            }
            return true;
        });
    }

    /** the first setup is confirmed: CalmWall counts as set up from now on */
    public static function done(): void
    {
        self::change(function (CalmWall $mdl) {
            $mdl->settings->setup_state = 'done';
            $mdl->settings->setup_answers = '';
            return true;
        });
        @unlink(self::FILE);
    }

    private static function change(callable $fn): void
    {
        $config = Config::getInstance();
        $config->forceReload();
        $config->lock();
        try {
            $mdl = new CalmWall();
            if ($fn($mdl) && $mdl->performValidation()->count() === 0) {
                $mdl->serializeToConfig();
                $config->save();
            }
        } finally {
            $config->unlock();
        }
    }
}
