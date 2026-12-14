<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;

/** GET /api/calmwall/status */
class StatusController extends ApiControllerBase
{
    use ReadOnlyGuard;

    /* written by the package build, see tools/plugin-deploy.sh */
    private const VERSION_FILE = '/usr/local/opnsense/version/calmwall';

    public function indexAction()
    {
        $info = [];
        if (is_readable(self::VERSION_FILE)) {
            $info = json_decode(file_get_contents(self::VERSION_FILE), true) ?? [];
        }
        $s = (new \OPNsense\CalmWall\CalmWall())->settingsArray();
        return [
            'name' => $info['product_id'] ?? 'os-calmwall',
            'version' => $info['product_version'] ?? 'unknown',
            'hash' => $info['product_hash'] ?? '',
            // the app's start: the setup wizard, Simple or Advanced, the one-time offer, read-only
            'setup_state' => $s['setup_state'],
            'ui_mode' => $s['ui_mode'],
            'simple_offer' => $s['simple_offer'],
            'mode' => $s['mode'],
            'read_only' => \OPNsense\CalmWall\CalmWall::newerSettings() !== null,
            // root by default; a test notices at once if OPNsense changes that
            'api_user' => \OPNsense\CalmWall\Adapter\ApiUser::name(),
            // a restart from the menu is proven by a newer boot time
            'booted' => \OPNsense\CalmWall\Adapter\Power::booted(),
            // restart and Shut down are shown only to a caller the router would let do them
            'power' => \OPNsense\CalmWall\Adapter\Power::allowed((string)$this->getUserName()),
        ];
    }
}
