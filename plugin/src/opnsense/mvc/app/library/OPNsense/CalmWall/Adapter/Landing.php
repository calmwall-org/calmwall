<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Landing as Rules;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Config;

/** root's landing page in OPNsense (Engine\Landing decides); only root's, never another user's */
final class Landing
{
    /** tools/image-make.sh marks os-calmwall in the image's package database */
    private const MARK = "/usr/local/sbin/pkg annotate -S -q os-calmwall calmwall_origin 2>/dev/null";

    /** at every start: 'set', 'clear' or 'none' */
    public static function boot(): string
    {
        $mdl = new CalmWall();
        $f = self::facts($mdl);
        if (!empty($f['landing_set']) || (string)$mdl->settings->setup_state !== 'new') {
            $what = Rules::decide($f);
        } else {
            exec(self::MARK, $mark);
            $f['image'] = trim($mark[0] ?? '') === 'image';
            $f['live'] = Media::live();
            $f['found'] = $f['image'] && Facts::existing($mdl, Facts::collect())['found'] !== [];
            $what = Rules::decide($f);
        }
        return $what === 'none' || self::write($what === 'set') ? $what : 'failed';
    }

    /** View only and the removal: the page CalmWall set goes, a page the user chose stays */
    public static function clear(): bool
    {
        return !Rules::ours(self::facts(new CalmWall())) || self::write(false);
    }

    private static function facts(CalmWall $mdl): array
    {
        $root = (new \OPNsense\Auth\User())->getUserByName('root');
        return ['landing_set' => (string)$mdl->settings->landing_set === '1', 'setup_state' => (string)$mdl->settings->setup_state,
            'mode' => (string)$mdl->settings->mode, 'page' => $root !== null ? (string)$root->landing_page : ''];
    }

    private static function write(bool $set): bool
    {
        $config = Config::getInstance();
        $config->lock();
        try {
            $users = new \OPNsense\Auth\User();
            $root = $users->getUserByName('root');
            if ($root === null) {
                return false;
            }
            $root->landing_page = $set ? Rules::PAGE : '';
            $users->serializeToConfig(false, true);
            if ($set) {
                $mdl = new CalmWall();
                $mdl->settings->landing_set = '1';
                $mdl->serializeToConfig();
            }
            $config->save(['description' => $set ? Text::t('CalmWall: open CalmWall after login')
                : Text::t('CalmWall: open the OPNsense dashboard after login')]);
            return true;
        } catch (\Throwable $e) {
            (new Events())->add('setup.landing', 'error', 'CalmWall', Text::t('The first page after login could not be changed: %s', $e->getMessage()));
            return false;
        } finally {
            $config->unlock();
        }
    }
}
