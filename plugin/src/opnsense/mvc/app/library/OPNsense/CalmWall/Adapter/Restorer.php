<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Changes;
use OPNsense\CalmWall\Engine\RestoreLogins;
use OPNsense\CalmWall\Engine\RestorePlan;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Config;
use OPNsense\CalmWall\Engine\Secrets;

/**
 * restore a backup: load the copy and re-apply, under the engine lock; the emergency stop, paused
 * networks and, except in a rollback, the router logins keep their current state
 */
class Restorer
{
    private const REAPPLY = '/usr/local/opnsense/scripts/calmwall/reapply.php';
    private const VLANS_REMOVED = '/tmp/.vlans.removed';
    private const RELOAD_ALL = '/usr/local/etc/rc.reload_all';

    private Snapshots $snaps;
    public array $log = [];

    public function __construct(?Snapshots $snaps = null)
    {
        $this->snaps = $snaps ?? new Snapshots();
    }

    public function preview(string $id): array
    {
        $meta = $this->snaps->get($id);
        $problem = $this->snaps->verify($id, $this->modelVersion());
        if ($meta === null || $problem !== null) {
            return ['status' => 'failed', 'message' => self::problemText($problem ?? 'not found')];
        }
        $cur = ConfigReader::file(Snapshots::CONFIG);
        $old = ConfigReader::file($this->snaps->path($id));
        return ['status' => 'ok', 'backup' => $meta, 'steps' => array_merge(RestorePlan::describe($cur, $old), [self::loginsStay()])];
    }

    public static function loginsStay(): string
    {
        return Text::t('The router logins stay as they are now: users, passwords, two-step login and its settings.');
    }

    public function restore(string $id, ?string $caller, string $why = 'restore', string $rolledBack = ''): array
    {
        if (CalmWall::viewOnly()) {
            return Engine::refusal();
        }
        $meta = $this->snaps->get($id);
        $problem = $this->snaps->verify($id, $this->modelVersion());
        if ($meta === null || $problem !== null) {
            return ['status' => 'failed', 'message' => self::problemText($problem ?? 'not found')];
        }
        $copy = $this->snaps->path($id);
        $cur = ConfigReader::file(Snapshots::CONFIG);
        $old = ConfigReader::file($copy);
        $plan = RestorePlan::interfaces($cur, $old);
        $steps = RestorePlan::describe($cur, $old);
        $when = Text::time((int)$meta['time']);
        $summary = match ($why) {
            'undo' => self::undoText((string)$meta['summary']),
            'rollback' => Text::t('Automatic rollback: %s', $rolledBack !== '' ? $rolledBack : Changes::text([])),
            default => Text::t('Restore the backup of %s', $when),
        };

        // saved but not applied changes are thrown away with the restore
        if (($open = $this->snaps->current()) !== null) {
            $this->snaps->update($open['id'], ['status' => 'discarded']);
        }
        $before = $this->snaps->create('auto', 'before ' . $why, 'open',
            ['caller' => $caller]);

        $keptIds = [];
        $keepSettings = array_intersect_key($cur['calmwall']['settings'] ?? [], array_flip(RestorePlan::KEEP_SETTINGS));
        $keepNets = [];
        foreach ($cur['calmwall']['networks'] ?? [] as $uuid => $net) {
            $keepNets[$uuid] = array_intersect_key($net, array_flip(RestorePlan::KEEP_NETWORK));
        }

        $loaded = $copy;
        if ($why !== 'rollback') {
            $merged = RestoreLogins::merge((string)@file_get_contents($copy), (string)@file_get_contents(Snapshots::CONFIG));
            if ($merged === null) {
                return ['status' => 'failed', 'message' => self::problemText('damaged')];
            }
            $loaded = dirname($copy) . '/.restore-' . bin2hex(random_bytes(8)) . '.xml';
            RootFile::writePrivate($loaded, $merged);
            $steps[] = self::loginsStay();
        }

        $planFile = tempnam('/tmp', 'cw-restore-');
        file_put_contents($planFile, json_encode($plan));
        $inPlace = false;
        $listed = [];
        try {
            $this->run('pre', $planFile);
            if (!empty($plan['vlans_removed'])) {
                RootFile::append(self::VLANS_REMOVED, implode("\n", $plan['vlans_removed']) . "\n");
                $listed = $plan['vlans_removed'];
            }
            $config = Config::getInstance();
            if (!$config->restoreBackup($loaded)) {
                throw new \RuntimeException('the backup could not be loaded');
            }
            $inPlace = true;
            $this->log[] = ['step' => 'load', 'result' => 'ok'];
            // read after the load: Off and the switch mark before they write, so none is lost
            $keptIds = $why === 'rollback' ? RestorePlan::marksSince(Window::marks(), (int)$meta['time']) : [];
            $this->keepProtection($keepSettings + $keptIds, $keepNets);
            @unlink(Facts::TODO_FILE); // pending interface edits belonged to the state being left
            $this->postOrReloadAll($planFile);
            Config::getInstance()->forceReload();
            Executor::resetFieldCaches();
            $protection = (new Engine())->applyProtection($caller);
            $this->log[] = ['step' => 'protection', 'result' => $protection['status']];
        } catch (\Throwable $e) {
            $message = Text::t('The backup of %s could not be restored: %s', $when, $e->getMessage());
            if (!$inPlace) {
                $message = $this->configureAgain($plan, $planFile, $listed)
                    ? Text::t('The backup of %s could not be restored: %s. The networks were set up again with the current settings.', $when, rtrim($e->getMessage(), '.'))
                    : Text::t('The backup of %s could not be restored: %s. The networks could not be set up again: restart the router.', $when, rtrim($e->getMessage(), '.'));
            }
            $this->snaps->update($before['id'], ['status' => 'failed', 'summary' => $summary]);
            (new Events())->add('config.restore_failed', 'error', 'CalmWall', $message, json_encode($this->log));
            return ['status' => 'failed', 'message' => Secrets::said($e->getMessage()), 'log' => $this->log];
        } finally {
            @unlink($planFile);
            if ($loaded !== $copy) {
                @unlink($loaded);
            }
        }
        $this->snaps->update($before['id'], ['status' => 'done', 'summary' => $summary]);
        $this->snaps->prune();
        if ($why === 'rollback') {
            // the IDS section came back from the backup: Suricata follows the kept Off or switch
            return ['status' => 'ok', 'steps' => $steps, 'summary' => $summary, 'backup' => $before['id'], 'log' => $this->log,
                'ids_after' => $keptIds !== []];
        }
        // Suricata runs what the restored settings say once the restore is confirmed (IdsJobs, follow)
        $idsChanged = RestorePlan::idsChanged($cur['calmwall']['settings'] ?? [], $old['calmwall']['settings'] ?? []);
        (new Events())->add($why === 'undo' ? 'config.undone' : 'snapshot.restored', 'info', 'CalmWall',
            $why === 'undo'
                ? Text::t('Last change undone: %s.', rtrim(self::undoText((string)$meta['summary']), '.'))
                : Text::t('The backup of %s was restored.', $when),
            implode("\n", $steps));
        return ['status' => 'ok', 'steps' => $steps, 'summary' => $summary, 'backup' => $before['id'], 'log' => $this->log,
            'ids_after' => $idsChanged, 'ids_force' => $idsChanged];
    }

    /** "Undo: X"; undoing an undo is "Redo: X" (not "Undo: Undo: X") */
    public static function undoText(string $summary): string
    {
        $undo = Text::t('Undo: %s', '');
        $redo = Text::t('Redo: %s', '');
        if ($summary !== '' && str_starts_with($summary, $undo)) {
            return $redo . substr($summary, strlen($undo));
        }
        if ($summary !== '' && str_starts_with($summary, $redo)) {
            return $undo . substr($summary, strlen($redo));
        }
        return Text::t('Undo: %s', $summary !== '' ? $summary : Changes::text([]));
    }

    /** the emergency stop and pause are not part of history */
    private function keepProtection(array $settings, array $nets): void
    {
        $config = Config::getInstance();
        $config->lock();
        try {
            Executor::resetFieldCaches();
            $mdl = new CalmWall();
            foreach ($settings as $k => $v) {
                $mdl->settings->$k = $v;
            }
            foreach ($nets as $uuid => $fields) {
                $node = $mdl->getNodeByReference('networks.network.' . $uuid);
                if ($node !== null) {
                    $node->setNodes($fields);
                }
            }
            $mdl->serializeToConfig(false, true);
            $config->save();
        } finally {
            $config->unlock();
        }
    }

    /** interfaces reset for a copy that never loaded: set up again from the current config, without a GUI restart */
    private function configureAgain(array $plan, string $planFile, array $listed): bool
    {
        if ($listed !== [] && ($list = RootFile::read(self::VLANS_REMOVED)) !== null) {
            // the copy's VLANs are still in use; lines OPNsense listed itself stay
            RootFile::writePrivate(self::VLANS_REMOVED, RestorePlan::withoutLines($list, $listed));
        }
        file_put_contents($planFile, json_encode(['configure' => $plan['reset'] ?? []]));
        return $this->postOrReloadAll($planFile);
    }

    private function postOrReloadAll(string $planFile): bool
    {
        try {
            $this->run('post', $planFile);
            return true;
        } catch (\Throwable $e) {
            $this->log[] = ['step' => 'post', 'result' => 'failed', 'message' => Secrets::clean($e->getMessage())];
            exec(self::RELOAD_ALL . ' 2>&1', $out, $rc);
            $this->log[] = ['step' => 'reload_all', 'result' => $rc === 0 ? 'ok' : 'failed'];
            return $rc === 0;
        }
    }

    private function run(string $phase, string $planFile): void
    {
        exec('/usr/local/bin/php ' . escapeshellarg(self::REAPPLY) . ' ' . $phase . ' ' . escapeshellarg($planFile) . ' 2>&1', $out, $rc);
        $result = json_decode((string)end($out), true);
        $this->log[] = ['step' => $phase, 'result' => $rc === 0 && ($result['status'] ?? '') === 'ok' ? 'ok' : 'failed',
            'done' => $result['done'] ?? [], 'output' => Secrets::clean((string)($result['output'] ?? implode("\n", array_slice($out, -5))))];
        if ($rc !== 0 || ($result['status'] ?? '') !== 'ok') {
            throw new \RuntimeException("re-apply ($phase) failed");
        }
    }

    private function modelVersion(): string
    {
        return (string)(new CalmWall())->getVersion();
    }

    public static function problemText(string $problem): string
    {
        return match ($problem) {
            'newer' => Text::t('This backup was made by a newer CalmWall. Undo the update first.'),
            'damaged' => Text::t('This backup is damaged and cannot be restored.'),
            default => Text::t('This backup does not exist (any more).'),
        };
    }
}
