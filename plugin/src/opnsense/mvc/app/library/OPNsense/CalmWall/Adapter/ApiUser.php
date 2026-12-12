<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\Core\Config;

/**
 * The API runs as root, or as wwwonly under "Strict security". CalmWall's files are root-only, so
 * under wwwonly it refuses every change rather than fail half-way; Health says why.
 */
final class ApiUser
{
    public static function root(): bool
    {
        // no posix extension: only root may write /var/run. Strict security not yet in force counts
        // too, so the answer does not change at the restart
        return is_writable('/var/run') && empty((string)(Config::getInstance()->object()->system->webgui->noroot ?? ''));
    }

    public static function name(): string
    {
        return self::root() ? 'root' : 'wwwonly';
    }
}
