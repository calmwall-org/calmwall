<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Which backups to keep. Pure. Never pruned: an open backup (saved, not applied yet)
 * and the newest finished automatic one, which is "Undo last change".
 */
final class Retention
{
    public const KEEP_AUTO = 30;
    public const KEEP_UPDATE = 5;
    public const MAX_MANUAL = 20;
    public const SIZE_CAP = 100 * 1024 * 1024;

    /** @return string[] ids to delete */
    public static function prune(array $metas, int $keepAuto = self::KEEP_AUTO, int $keepUpdate = self::KEEP_UPDATE,
        int $sizeCap = self::SIZE_CAP): array
    {
        usort($metas, fn($a, $b) => [$b['time'], $b['id']] <=> [$a['time'], $a['id']]); // newest first
        $protected = [];
        foreach ($metas as $m) {
            if (($m['status'] ?? '') === 'open') {
                $protected[$m['id']] = true;
            }
        }
        $last = self::lastChange($metas);
        if ($last !== null) {
            $protected[$last['id']] = true;
        }
        $delete = [];
        $seen = ['auto' => 0, 'update' => 0];
        foreach ($metas as $m) {
            $kind = $m['kind'] ?? 'auto';
            if ($kind === 'manual') {
                continue;
            }
            $kind = $kind === 'update' ? 'update' : 'auto';
            $seen[$kind]++;
            $limit = $kind === 'update' ? $keepUpdate : $keepAuto;
            if ($seen[$kind] > $limit && !isset($protected[$m['id']])) {
                $delete[$m['id']] = true;
            }
        }
        $total = 0;
        foreach ($metas as $m) {
            if (!isset($delete[$m['id']])) {
                $total += (int)($m['size'] ?? 0);
            }
        }
        foreach (['auto', 'update'] as $kind) {
            foreach (array_reverse($metas) as $m) { // oldest first
                if ($total <= $sizeCap) {
                    break 2;
                }
                $mk = ($m['kind'] ?? 'auto') === 'update' ? 'update' : (($m['kind'] ?? 'auto') === 'manual' ? 'manual' : 'auto');
                if ($mk !== $kind || isset($delete[$m['id']]) || isset($protected[$m['id']])) {
                    continue;
                }
                $delete[$m['id']] = true;
                $total -= (int)($m['size'] ?? 0);
            }
        }
        return array_keys($delete);
    }

    public static function canCreateManual(array $metas): bool
    {
        return count(array_filter($metas, fn($m) => ($m['kind'] ?? '') === 'manual')) < self::MAX_MANUAL;
    }

    /** a partly failed apply counts: undoing it is exactly what helps then */
    public static function lastChange(array $metas): ?array
    {
        usort($metas, fn($a, $b) => [$b['time'], $b['id']] <=> [$a['time'], $a['id']]);
        foreach ($metas as $m) {
            if (($m['kind'] ?? 'auto') === 'auto' && in_array($m['status'] ?? '', ['done', 'failed'], true)) {
                return $m;
            }
        }
        return null;
    }
}
