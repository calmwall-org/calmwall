<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Which OPNsense versions CalmWall was tested with. Pure.
 * compat = ['tested' => ['26.7', '27.1'], 'issues' => ['26.7.12' => 'text', '27.1' => 'text']]
 */
final class Compat
{
    /** a usable compat document, or null */
    public static function parse($data): ?array
    {
        if (is_string($data)) {
            $data = json_decode($data, true);
        }
        if (!is_array($data) || !is_array($data['tested'] ?? null)) {
            return null;
        }
        $tested = array_values(array_filter(array_map('strval', $data['tested']), fn($v) => preg_match('/^\d+\.\d+$/', $v)));
        $issues = [];
        foreach ((array)($data['issues'] ?? []) as $v => $text) {
            if (preg_match('/^\d+\.\d+(\.\d+)?(_\d+)?$/', (string)$v) && is_string($text) && $text !== '') {
                $issues[(string)$v] = mb_substr($text, 0, 300);
            }
        }
        return ['tested' => $tested, 'issues' => $issues];
    }

    /** the repository data wins when it is valid: it is newer than the installed package */
    public static function pick($repo, $shipped): array
    {
        return self::parse($repo) ?? self::parse($shipped) ?? ['tested' => [], 'issues' => []];
    }

    /**
     * @return array ['status' => tested|not_tested|issue, 'issue' => text]
     * Minors are tested after their release, so only a known issue marks one; a major series must be listed.
     */
    public static function status(array $compat, string $version, bool $major): array
    {
        $plain = explode('_', $version)[0];
        foreach ([$version, $plain, Updates::series($version)] as $key) {
            if (isset($compat['issues'][$key])) {
                return ['status' => 'issue', 'issue' => $compat['issues'][$key]];
            }
        }
        if ($major) {
            return ['status' => in_array(Updates::series($version), $compat['tested'] ?? [], true) ? 'tested' : 'not_tested', 'issue' => ''];
        }
        return ['status' => 'tested', 'issue' => ''];
    }
}
