<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\CalmWall\Adapter\Login;
use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Backups;

/** "Undo last change" and the confirm window. */
class ChangesController extends ApiControllerBase
{
    use ReadOnlyGuard;

    public function lastAction()
    {
        $r = Backups::call('snapshots');
        return ['status' => $r['status'] ?? 'error', 'last' => !empty($r['last']) ? Backups::row($r['last']) : null];
    }

    public function undoPreviewAction()
    {
        return Backups::call('restore_preview', ['last']);
    }

    public function undoAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        if (($no = Login::refuseNonAdmin((string)$this->getUserName())) !== null) {
            return $no;
        }
        return Backups::call('restore', ['last', $this->request->getClientAddress() ?: '-', Backups::callerTag()], 900);
    }

    /** the caller that made the change still reaches the router over a new connection; only that caller, once */
    public function confirmAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $id = preg_replace('/[^0-9a-f]/', '', (string)$this->request->getPost('id'));
        return Backups::call('confirm', [$id === '' ? '-' : $id, $this->request->getClientAddress() ?: '-', Backups::callerTag(), Backups::userTag() ?: '-']);
    }

    /** GET changes/pending: the change waiting for its confirm (the id only for its own caller) */
    public function pendingAction()
    {
        return Backups::call('pending', [$this->request->getClientAddress() ?: '-', Backups::callerTag(), Backups::userTag() ?: '-']);
    }
}
