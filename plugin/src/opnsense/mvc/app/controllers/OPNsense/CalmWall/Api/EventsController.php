<?php

/*
 * Copyright (C) 2026 calmwall-org. All rights reserved.
 */


namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Events;

/**
 * GET /api/calmwall/events/search?limit=50
 */
class EventsController extends ApiControllerBase
{
    use ReadOnlyGuard;

    public function searchAction()
    {
        $limit = max(1, min(500, (int)($this->request->get('limit') ?: 50)));
        return ['events' => (new Events())->latest($limit)];
    }
}
