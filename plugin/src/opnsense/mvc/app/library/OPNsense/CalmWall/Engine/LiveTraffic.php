<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/** The live traffic graph: the router's byte counters per interface device (nothing stored). */
final class LiveTraffic
{
    /**
     * [device => [bytes in, bytes out]] passed by pf, from `pfctl -vvsI`. Not the driver's counters
     * (`netstat -ibn`): those stop on an interface in netmap mode, which inline Active Protection uses.
     */
    public static function counters(string $pfOut): array
    {
        return array_map(fn($c) => [$c['in'], $c['out']], Stats::parsePfInterfaces($pfOut));
    }
}
