<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * "Verified working" status of Active Protection: from the watchdog's last
 * check, shown on the Protection page, the Overview card and the Simple mode. Pure.
 */
final class IdsStatus
{
    /** a check older than this means the watchdog itself is not running */
    public const STALE = 180;

    /**
     * @param array $watch IdsWatch::facts(): result, checked
     * @return array ['state', 'tone' (green|blue|amber|red|grey), 'line', 'detail' (= line, kept for API clients), 'checked_at']
     */
    public static function view(array $s, array $watch, int $now): array
    {
        $checked = (int)($watch['checked'] ?? 0);
        $out = fn($state, $tone, $line) => ['state' => $state, 'tone' => $tone, 'line' => $line, 'detail' => $line, 'checked_at' => $checked ?: null];
        if (empty($s['ids_enabled'])) {
            return !empty($s['ids_off_ack'])
                ? $out('off', 'grey', Text::t('Off by your choice'))
                : $out('off', 'amber', Text::t('Active Protection is off'));
        }
        if (!empty($s['ids_fallback'])) {
            return $out('fallback', 'amber', Text::t('Switched to warnings only to keep your internet working'));
        }
        if ($checked === 0 || $now - $checked > self::STALE) {
            return $out('unknown', 'amber', Text::t("Can't check Active Protection right now"));
        }
        return match ((string)($watch['result'] ?? '')) {
            'starting' => $out('starting', 'blue', Text::t('Starting… usually up to 3 minutes')),
            'restarted' => $out('restarting', 'red', Text::t('Not working — CalmWall is restarting it')),
            'given_up' => $out('given_up', 'red', Text::t('Not working — it keeps stopping, and CalmWall stopped restarting it. Turn it off and on again to start it once more; if it stops again, choose a lower level.')),
            'working' => $out('working', 'green', Text::t('Active Protection is working · checked %s ago', Threats::ago($now - $checked))),
            default => $out('unknown', 'amber', Text::t("Can't check Active Protection right now")),
        };
    }
}
