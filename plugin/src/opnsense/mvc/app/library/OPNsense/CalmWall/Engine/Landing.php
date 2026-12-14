<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/** root's first page after login on a router installed from the CalmWall image; pure */
final class Landing
{
    public const PAGE = '/ui/calmwall';

    /**
     * 'set', 'clear' or 'none'. $f: image, live, landing_set, setup_state, mode, page (root's
     * landing page), found (what CalmWall did not make)
     */
    public static function decide(array $f): string
    {
        if (!empty($f['landing_set'])) {
            // set once only: a page the user chose or emptied stays theirs
            return ($f['mode'] ?? '') === 'view' && self::ours($f) ? 'clear' : 'none';
        }
        $ours = !empty($f['image']) && empty($f['live']) && ($f['setup_state'] ?? '') === 'new'
            && ($f['mode'] ?? '') === 'managed' && trim((string)($f['page'] ?? '')) === '' && empty($f['found']);
        return $ours ? 'set' : 'none';
    }

    /** what View only and the removal clear: only the page CalmWall set */
    public static function ours(array $f): bool
    {
        return !empty($f['landing_set']) && trim((string)($f['page'] ?? '')) === self::PAGE;
    }
}
