<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * The lines on the router's console at every start: where to open CalmWall. The address is read at
 * boot (it changes when the setup moves the LAN), never fixed in the installer image.
 */
final class Console
{
    /** @return string[] */
    public static function lines(string $lanAddress, bool $live): array
    {
        $where = Ip4::isAddress($lanAddress) ? "https://$lanAddress/ui/calmwall" : Text::t("the router's address with /ui/calmwall");
        $out = [Text::t('CalmWall: open %s from a computer on the LAN port.', $where),
            Text::t('The browser warns about the certificate once. That is expected.')];
        if ($live) {
            $out[] = Text::t("Running from the install stick: install first (log in as 'installer').");
        }
        return $out;
    }

    /**
     * Printed under getty's login prompt: whole lines (the console does not add the carriage return),
     * then the prompt again, so the screen does not look stuck.
     * @param string[] $lines
     */
    public static function screen(array $lines): string
    {
        return "\r\n\r\n" . implode("\r\n", $lines) . "\r\n\r\nlogin: ";
    }
}
