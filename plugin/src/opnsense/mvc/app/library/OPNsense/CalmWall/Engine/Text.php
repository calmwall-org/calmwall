<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * gettext wrapper, so the engine also runs where the gettext extension is missing (unit tests).
 */
final class Text
{
    /** time marks are framed by private-use characters: no name, note or host name holds them */
    public const MARK_OPEN = "\u{E000}";
    public const MARK_CLOSE = "\u{E001}";

    /** a time inside a text: the page writes it out in the browser's time zone (cw/when.js) */
    public static function time(int $seconds): string
    {
        return self::MARK_OPEN . 'time:' . $seconds . self::MARK_CLOSE;
    }

    /** a day inside a text, as time() */
    public static function date(int $seconds): string
    {
        return self::MARK_OPEN . 'date:' . $seconds . self::MARK_CLOSE;
    }

    public static function t(string $msg, ...$args): string
    {
        $translated = function_exists('gettext') ? gettext($msg) : $msg;
        return empty($args) ? $translated : vsprintf($translated, $args);
    }

    /** plural form via ngettext ("1 network" / "4 networks"); $n is also the first %d */
    public static function n(string $singular, string $plural, int $n, ...$args): string
    {
        $translated = function_exists('ngettext') ? ngettext($singular, $plural, $n) : ($n === 1 ? $singular : $plural);
        return vsprintf($translated, array_merge([$n], $args));
    }
}
