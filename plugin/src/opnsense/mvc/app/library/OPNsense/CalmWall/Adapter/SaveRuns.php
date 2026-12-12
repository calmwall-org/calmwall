<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\SavedFields;
use OPNsense\Core\Config;

/**
 * What a save applied in the same request changed, so it can be put back when its apply did not
 * run. apply.php marks a run "started" under the engine lock and refuses one that was put back.
 */
class SaveRuns
{
    public const FILE = '/conf/calmwall/apply-runs.json';
    /** a run still "saved" after this long never reached the engine (configd's limit is 600 s) */
    public const STALE = 900;
    private const KEEP = 20;

    /** the CalmWall model's leaves: reference => value */
    public static function flat(): array
    {
        Executor::resetFieldCaches();
        $out = [];
        foreach ((new CalmWall())->getFlatNodes() as $node) {
            $out[(string)$node->__reference] = (string)$node;
        }
        return $out;
    }

    /** $since: the time before the save (its backup is not older) */
    public static function record(array $diff, int $since): string
    {
        $id = bin2hex(random_bytes(8));
        self::change(function (array $runs) use ($id, $diff, $since) {
            $runs[$id] = ['state' => 'saved', 'time' => time(), 'since' => $since, 'diff' => $diff];
            // a run not started yet is never dropped: the sweep still needs it
            $old = array_keys(array_filter($runs, fn($r) => $r['state'] !== 'saved'));
            return array_diff_key($runs, array_flip(array_slice($old, 0, max(0, count($old) - self::KEEP))));
        });
        return $id;
    }

    /** apply.php, holding the engine lock: false when the run was put back already */
    public static function start(string $id): bool
    {
        $ok = true;
        self::change(function (array $runs) use ($id, &$ok) {
            if (!isset($runs[$id])) {
                return $runs;
            }
            $ok = $runs[$id]['state'] !== 'reverted';
            if ($ok) {
                $runs[$id]['state'] = 'started';
            }
            return $runs;
        });
        return $ok;
    }

    /** $sure: the apply said it did not run; without it a started run stays (its result stands) */
    public static function back(string $id, bool $sure = false): bool
    {
        $diff = null;
        $since = 0;
        self::change(function (array $runs) use ($id, $sure, &$diff, &$since) {
            if (in_array($runs[$id]['state'] ?? '', $sure ? ['saved', 'started'] : ['saved'], true)) {
                $diff = $runs[$id]['diff'];
                $since = (int)($runs[$id]['since'] ?? $runs[$id]['time']);
                $runs[$id]['state'] = 'reverted';
            }
            return $runs;
        });
        if ($diff === null) {
            return false;
        }
        $config = Config::getInstance();
        $config->lock();
        try {
            $plan = SavedFields::back($diff, self::flat(), $sure);
            $mdl = new CalmWall();
            foreach ($plan['del'] as $item) {
                $parent = $mdl->getNodeByReference(substr($item, 0, (int)strrpos($item, '.')));
                $parent?->del(substr($item, (int)strrpos($item, '.') + 1));
            }
            foreach ($plan['add'] as $item => $fields) {
                $parent = $mdl->getNodeByReference(substr($item, 0, (int)strrpos($item, '.')));
                $parent?->add(substr($item, (int)strrpos($item, '.') + 1))->setNodes($fields);
            }
            foreach ($plan['set'] as $ref => $value) {
                $mdl->getNodeByReference($ref)?->setValue($value);
            }
            $mdl->serializeToConfig(false, true);
            $config->save();
        } finally {
            $config->unlock();
        }
        // the backup opened for this save is not the backup of any change
        $snaps = new Snapshots();
        if (($open = $snaps->current()) !== null && (int)$open['time'] >= $since) {
            $snaps->update($open['id'], ['status' => 'discarded']);
        }
        return true;
    }

    /** the minute cron: a save whose request died before its apply started goes back */
    public static function sweep(): int
    {
        $stale = [];
        self::change(function (array $runs) use (&$stale) {
            foreach ($runs as $id => $r) {
                if ($r['state'] === 'saved' && time() - (int)$r['time'] > self::STALE) {
                    $stale[] = (string)$id;
                }
            }
            return $runs;
        });
        return count(array_filter($stale, [self::class, 'back']));
    }

    private static function change(callable $fn): void
    {
        RootFile::privateDir(dirname(self::FILE));
        $h = fopen(self::FILE, 'ce+');
        flock($h, LOCK_EX);
        try {
            $runs = json_decode((string)stream_get_contents($h), true);
            $runs = $fn(is_array($runs) ? $runs : []);
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, (string)json_encode($runs));
            fflush($h);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        @chmod(self::FILE, 0600);
    }
}
