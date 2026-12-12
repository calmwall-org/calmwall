<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/** The watchdog's decision: pure, unit-tested. */
final class IdsWatchRules
{
    /** two failures within this window -> Alert only */
    public const WINDOW = 600;
    /** never restart in a loop: at most 3 restarts an hour */
    public const MAX_RESTARTS = 3;
    public const HOUR = 3600;

    /**
     * A hung Suricata holds the home port, so the adapter kills it on every failure; repeats in
     * Block mode fall back to Alert only, as pcap cannot hold the port.
     * @param int[] $failures times of earlier failures
     * @param int[] $restarts times of the watchdog's earlier restarts
     * @return array ['action' => none|restart|fallback|given_up, 'failures' => int[], 'restarts' => int[]]
     */
    public static function decide(bool $alive, array $failures, int $now, bool $blocking, array $restarts = []): array
    {
        $failures = array_values(array_filter($failures, fn($t) => $now - (int)$t < self::WINDOW));
        $restarts = array_values(array_filter($restarts, fn($t) => $now - (int)$t < self::HOUR));
        if ($alive) {
            return ['action' => 'none', 'failures' => $failures, 'restarts' => $restarts];
        }
        $failures[] = $now;
        if ($blocking && (count($failures) >= 2 || count($restarts) + 1 >= self::MAX_RESTARTS)) {
            $action = 'fallback';
        } elseif (count($restarts) >= self::MAX_RESTARTS) {
            $action = 'given_up';
        } else {
            $action = 'restart';
            $restarts[] = $now;
        }
        return ['action' => $action, 'failures' => $action === 'fallback' ? [] : $failures, 'restarts' => $restarts];
    }
}
