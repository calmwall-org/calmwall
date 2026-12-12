<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Backups;
use OPNsense\CalmWall\Adapter\Login;
use OPNsense\CalmWall\Engine\ConfigdArgs;
use OPNsense\CalmWall\Engine\Retention;
use OPNsense\CalmWall\Engine\Text;

/** Backups: the copies stay root only, the API sees only their metadata. */
class SnapshotsController extends ApiControllerBase
{
    use ReadOnlyGuard;

    public function listAction()
    {
        $r = Backups::call('snapshots');
        if (($r['status'] ?? '') !== 'ok') {
            return $r;
        }
        $rows = array_map([Backups::class, 'row'], $r['snapshots']);
        return ['status' => 'ok', 'snapshots' => $rows, 'last' => $r['last'] !== null ? Backups::row($r['last']) : null,
            'free' => $r['free'], 'manual_left' => Retention::MAX_MANUAL - count(array_filter($rows, fn($x) => $x['kind'] === 'manual'))];
    }

    public function createAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $note = mb_substr(trim((string)$this->request->getPost('note')), 0, 200);
        $r = Backups::call('snapshot_create', [$note === '' ? '-' : rtrim(strtr(base64_encode($note), '+/', '-_'), '=')]);
        if (($r['message'] ?? '') === 'limit') {
            $r['message'] = Text::t('You have %d manual backups. Delete one first.', Retention::MAX_MANUAL);
        }
        return $r;
    }

    public function previewAction($id = null)
    {
        if (($bad = self::badId($id)) !== null) {
            return $bad;
        }
        return Backups::call('restore_preview', [(string)$id]);
    }

    /** checked here as well as in the root script: configd's quoting is not the only guard */
    private static function badId($id): ?array
    {
        return ConfigdArgs::value('backup', (string)$id) ? null : ['status' => 'failed', 'message' => Text::t('There is no such backup.')];
    }

    public function restoreAction($id = null)
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        if (($no = Login::refuseNonAdmin((string)$this->getUserName())) !== null) {
            return $no;
        }
        if (($bad = self::badId($id)) !== null) {
            return $bad;
        }
        return Backups::call('restore', [(string)$id, $this->request->getClientAddress() ?: '-', Backups::callerTag()], 900);
    }

    public function deleteAction($id = null)
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        if (($no = Login::refuseNonAdmin((string)$this->getUserName())) !== null) {
            return $no;
        }
        if (($bad = self::badId($id)) !== null) {
            return $bad;
        }
        return Backups::call('snapshot_delete', [(string)$id]);
    }
}
