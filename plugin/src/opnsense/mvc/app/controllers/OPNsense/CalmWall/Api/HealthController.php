<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\HealthFacts;
use OPNsense\CalmWall\Engine\Health;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;

/**
 * Health screen ("Check everything"): GET health/checks, POST health/unblock.
 */
class HealthController extends ApiControllerBase
{
    use ReadOnlyGuard;

    public function checksAction()
    {
        $checks = HealthFacts::checks();
        return ['summary' => Health::summary($checks), 'checks' => $checks];
    }

    /** POST health/unblock {"ip": "..."}: end a scan-protection block now */
    public function unblockAction()
    {
        if (!$this->request->isPost() || filter_var($ip = (string)$this->request->getPost('ip'), FILTER_VALIDATE_IP) === false) {
            return ['result' => 'failed', 'message' => Text::t('Not a valid address.')];
        }
        $out = json_decode(trim((string)(new Backend())->configdpRun('calmwall scanners', ['unblock', $ip])), true);
        return ($out['status'] ?? '') === 'ok'
            ? ['result' => 'ok']
            : ['result' => 'failed', 'message' => Text::t('The device could not be unblocked.')];
    }
}
