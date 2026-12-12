<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Facts;
use OPNsense\CalmWall\Adapter\ViewFacts;

/** View only: the router's networks and firewall rules as OPNsense has them (read-only) */
class ViewController extends ApiControllerBase
{
    use ReadOnlyGuard;

    /** GET view/networks */
    public function networksAction()
    {
        return ['status' => 'ok', 'networks' => ViewFacts::networks(Facts::collect())];
    }

    /** GET view/rules */
    public function rulesAction()
    {
        return ['status' => 'ok'] + ViewFacts::rules(Facts::collect());
    }
}
