<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/** written by tools/filter_sizes.py: unique names per level, as the website's weekly count found them */
final class FilterSizes
{
    /** the day of the count, epoch seconds (UTC midnight) */
    public const MEASURED_AT = 1796601600;

    public const LEVELS = [
        'malware' => 126456,
        'light' => 185318,
        'balanced' => 425738,
        'strict' => 1010128,
    ];
}
