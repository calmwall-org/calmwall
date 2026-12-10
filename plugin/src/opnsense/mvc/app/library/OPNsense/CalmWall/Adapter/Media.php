<?php

/*
 * Copyright (C) 2026 calmwall-org. All rights reserved.
 */

namespace OPNsense\CalmWall\Adapter;

/** OPNsense running from the install stick (live mode): nothing set up there survives a restart */
final class Media
{
    public static function live(): bool
    {
        require_once('util.inc');
        return is_install_media();
    }
}
