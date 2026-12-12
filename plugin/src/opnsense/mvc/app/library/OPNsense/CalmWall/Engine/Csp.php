<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Scripts only from the router plus app.volt's two inline scripts by hash: injected markup can
 * never run code, and no other site can frame the page.
 */
final class Csp
{
    /** the inline script in app.volt that sets the theme before the first paint (exact text) */
    public const THEME_JS = "try{var t=localStorage.getItem('calmwall.theme');if(t==='light'||t==='dark'){document.documentElement.dataset.theme=t;}}catch(e){}";

    public static function header(string $importmapJson): string
    {
        $hash = fn(string $s) => "'sha256-" . base64_encode(hash('sha256', $s, true)) . "'";
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' " . $hash(self::THEME_JS) . ' ' . $hash($importmapJson),
            "style-src 'self'",
            "img-src 'self' data:",
            "connect-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);
    }
}
