<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * A save whose apply did not run is put back: only the fields it wrote that still hold its values,
 * since others may have written meanwhile. Pure; fields are model refs ("networks.network.<uuid>.name").
 */
final class SavedFields
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
    /**
     * Written only by Off, Stop, Pause, the Protection job and the watchdog, never by a page's
     * save: a change of them between the snapshot and the save is theirs and never put back.
     */
    private const NOT_SAVES = '/^settings\.(ids_\w+|emergency_\w+)$|\.paused(_since)?$/';

    /** @return array{before: array, saved: array} the fields the save changed, before and after */
    public static function diff(array $before, array $after): array
    {
        $out = ['before' => [], 'saved' => []];
        foreach ($before + $after as $ref => $_) {
            $b = $before[$ref] ?? null;
            $a = $after[$ref] ?? null;
            if ($b !== $a && !($b !== null && $a !== null && preg_match(self::NOT_SAVES, (string)$ref) === 1)) {
                if ($b !== null) {
                    $out['before'][$ref] = $b;
                }
                if ($a !== null) {
                    $out['saved'][$ref] = $a;
                }
            }
        }
        return $out;
    }

    /**
     * $refused: the engine marked the networks as failed before running; that mark goes back too.
     * @return array{set: array, del: string[], add: array} set ref => value; del: item refs the save
     *   added; add: item ref => [field => value] of items the save removed
     */
    public static function back(array $diff, array $now, bool $refused = false): array
    {
        $out = ['set' => [], 'del' => [], 'add' => []];
        $item = function (string $ref): ?string {
            $parts = explode('.', $ref);
            foreach ($parts as $i => $p) {
                if (preg_match(self::UUID, $p) === 1) {
                    return implode('.', array_slice($parts, 0, $i + 1));
                }
            }
            return null;
        };
        $existed = fn(string $itemRef, array $fields) => array_filter(array_keys($fields), fn($r) => str_starts_with($r, $itemRef . '.')) !== [];
        foreach ($diff['saved'] as $ref => $value) {
            $marked = $refused && str_ends_with($ref, '.state') && array_key_exists($ref, $diff['before']) && ($now[$ref] ?? null) === 'error';
            if ($marked) {
                $out['set'][$ref] = $diff['before'][$ref];
                $out['set'][substr($ref, 0, -5) . 'state_message'] = (string)($diff['before'][substr($ref, 0, -5) . 'state_message'] ?? '');
                continue;
            }
            if (($now[$ref] ?? null) !== $value) {
                continue; // written by someone else since: theirs
            }
            $it = $item($ref);
            if ($it !== null && !$existed($it, $diff['before']) && !self::anyBefore($it, $diff, $now)) {
                $out['del'][$it] = true; // an item this save added
            } elseif (array_key_exists($ref, $diff['before'])) {
                $out['set'][$ref] = $diff['before'][$ref];
            }
        }
        foreach ($diff['before'] as $ref => $value) {
            if (!array_key_exists($ref, $diff['saved']) && !array_key_exists($ref, $now)) {
                $it = $item($ref);
                if ($it !== null) {
                    $out['add'][$it][substr($ref, strlen($it) + 1)] = $value; // an item this save removed
                }
            }
        }
        $out['del'] = array_keys($out['del']);
        return $out;
    }

    /** the item had fields the save did not touch: it existed before */
    private static function anyBefore(string $itemRef, array $diff, array $now): bool
    {
        foreach (array_keys($now) as $ref) {
            if (str_starts_with($ref, $itemRef . '.') && !array_key_exists($ref, $diff['saved'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * An apply that did not run: busy, a waiting confirm, a refusal before any action (no backup;
     * also the pre-flight refusing every change), or no answer at all (then the run record decides).
     */
    public static function notRun(array $result): bool
    {
        $status = (string)($result['status'] ?? '');
        return in_array($status, ['busy', 'pending'], true)
            || ($status === 'failed' && (int)($result['actions'] ?? 0) === 0 && empty($result['backup']));
    }
}
