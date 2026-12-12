<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * The one line a configd script prints for the API. The API reads it with json_decode; it is never
 * HTML. "<", ">", "&" and both quotes are written as \u escapes, so even shown raw it cannot be markup.
 */
final class Json
{
    /**
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    public static function line(array $data): string
    {
        return json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . "\n";
    }
}
