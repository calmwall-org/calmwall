<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\CalmWall\Adapter\Backups;
use OPNsense\CalmWall\Adapter\SaveRuns;
use OPNsense\CalmWall\Engine\SavedFields;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;
use OPNsense\CalmWall\Engine\Secrets;

/**
 * save and apply in one request; when the apply did not run, this save's own fields are put back,
 * so nothing stays saved but not active
 */
trait ApplyAfterSave
{
    /** with "apply": true (or $always) and $saved($answer) true, the apply runs too; its result is "apply" */
    private function saveAndApply(callable $save, callable $saved, bool $always = false): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed', 'result' => 'failed'];
        }
        if (!$always && !$this->applyAsked()) {
            return $save();
        }
        $since = time(); // the backup this save opens is not older
        $before = SaveRuns::flat();
        $answer = $save();
        if (!$saved($answer)) {
            return $answer;
        }
        $diff = SavedFields::diff($before, SaveRuns::flat());
        $run = $diff['saved'] === [] && $diff['before'] === [] ? '-' : SaveRuns::record($diff, $since);
        $caller = $this->request->getClientAddress() ?: '-';
        $source = Backups::source($this->getUserName(), (string)$this->request->getHeader('X-CalmWall-Tab')) ?: '-';
        $out = (new Backend())->configdpRun('calmwall apply', [$caller, Backups::callerTag(), Backups::userTag() ?: '-', $source, $run], false, 600);
        $result = json_decode(trim((string)$out), true);
        if (!is_array($result)) {
            $result = ['status' => 'error', 'message' => Text::t('The CalmWall engine did not answer: %s', Secrets::said((string)$out))];
        }
        $notRun = SavedFields::notRun($result);
        if ($run !== '-' && ($notRun || $result['status'] === 'error') && SaveRuns::back($run, $notRun)) {
            $result['put_back'] = true;
        }
        if (($result['status'] ?? '') !== 'ok') {
            $result['status_msg'] = (string)($result['message'] ?? '') ?: implode("\n", array_values($result['errors'] ?? []));
        }
        return $answer + ['apply' => $result];
    }

    /** the page's bar sends "apply": true */
    private function applyAsked(): bool
    {
        return in_array($this->request->getPost('apply'), [true, 1, '1', 'true'], true);
    }
}
