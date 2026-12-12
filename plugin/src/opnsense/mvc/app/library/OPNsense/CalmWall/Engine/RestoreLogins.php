<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Undo and restore never bring back login data: an old password hash or two-step secret could let
 * a former attacker back in. The unconfirmed-change rollback does not use this: it undoes a login change.
 */
final class RestoreLogins
{
    /** children of <system> taken from the current config */
    public const SYSTEM = ['user', 'group', 'authserver'];
    /** children of <system><webgui> taken from the current config */
    public const WEBGUI = ['authmode', 'session_timeout'];

    public static function merge(string $backupXml, string $currentXml): ?string
    {
        $backup = new \DOMDocument();
        $current = new \DOMDocument();
        if ($backupXml === '' || $currentXml === '' || !@$backup->loadXML($backupXml) || !@$current->loadXML($currentXml)) {
            return null;
        }
        $bSys = self::child($backup->documentElement, 'system', true);
        $cSys = self::child($current->documentElement, 'system', false);
        if ($bSys === null) {
            return null;
        }
        self::replace($backup, $bSys, $cSys, self::SYSTEM);
        $bWeb = self::child($bSys, 'webgui', true);
        $cWeb = $cSys !== null ? self::child($cSys, 'webgui', false) : null;
        self::replace($backup, $bWeb, $cWeb, self::WEBGUI);
        return $backup->saveXML();
    }

    private static function replace(\DOMDocument $doc, \DOMElement $into, ?\DOMElement $from, array $names): void
    {
        foreach (iterator_to_array($into->childNodes) as $n) {
            if ($n instanceof \DOMElement && in_array($n->nodeName, $names, true)) {
                $into->removeChild($n);
            }
        }
        if ($from === null) {
            return;
        }
        foreach ($from->childNodes as $n) {
            if ($n instanceof \DOMElement && in_array($n->nodeName, $names, true)) {
                $into->appendChild($doc->importNode($n, true));
            }
        }
    }

    private static function child(\DOMElement $parent, string $name, bool $create): ?\DOMElement
    {
        foreach ($parent->childNodes as $n) {
            if ($n instanceof \DOMElement && $n->nodeName === $name) {
                return $n;
            }
        }
        return $create ? $parent->appendChild($parent->ownerDocument->createElement($name)) : null;
    }
}
