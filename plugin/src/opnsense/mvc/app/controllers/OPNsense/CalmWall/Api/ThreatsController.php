<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Backups;
use OPNsense\CalmWall\Adapter\Facts;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Planner;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\CalmWall\Engine\Threats;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;

/** Protection & DNS page: threat lists. */
class ThreatsController extends ApiControllerBase
{
    use ApplyAfterSave;

    use ReadOnlyGuard;

    public function getAction()
    {
        $mdl = new CalmWall();
        $s = $mdl->settingsArray();
        $tables = json_decode(trim((string)(new Backend())->configdRun('calmwall threat_tables', false, 30)), true);
        $forceDns = !empty(array_filter($mdl->networksArray(), [Threats::class, 'usesDoh']));
        return ['status' => 'ok', 'threats' => [
            'lists' => Threats::status($s, is_array($tables['tables'] ?? null) ? $tables['tables'] : [], time(), $forceDns),
            'off' => array_values(array_diff(array_keys(Threats::LISTS), Threats::enabled($s))),
            'credit' => Threats::CREDIT,
        ]];
    }

    public function previewAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $s = $this->candidate();
        $mdl = new CalmWall();
        $plan = Planner::plan($s, $mdl->networksArray(), Facts::collect(), $this->request->getClientAddress());
        return ['status' => 'ok', 'steps' => self::steps($plan['actions'], $mdl->settingsArray(), $s),
            'notes' => [Text::t('You can undo this change on the Backups page.')]];
    }

    public function setAction()
    {
        return $this->saveAndApply(fn() => $this->store(), fn($a) => ($a['status'] ?? '') === 'ok');
    }

    private function store(): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $s = $this->candidate();
        if (!Backups::beforeChange()) {
            return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        Config::getInstance()->lock();
        $mdl = new CalmWall();
        $mdl->settings->threat_lists_off = $s['threat_lists_off'];
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        return ['status' => 'ok'];
    }

    /** settings with the lists from the request */
    private function candidate(): array
    {
        $s = (new CalmWall())->settingsArray();
        $in = (array)$this->request->getPost('threats');
        if (array_key_exists('off', $in)) {
            $off = is_array($in['off']) ? $in['off'] : explode(',', (string)$in['off']);
            $s['threat_lists_off'] = implode(',', array_values(array_intersect(array_keys(Threats::LISTS), array_map('strval', $off))));
        }
        return $s;
    }

    /** plain steps: one line per list turned on or off, then the firewall work */
    private static function steps(array $actions, array $before, array $after): array
    {
        $steps = [];
        $was = Threats::enabled($before);
        $now = Threats::enabled($after);
        foreach (array_diff($now, $was) as $id) {
            $steps[] = Text::t('Threat list "%s": download it and keep it up to date', Threats::name($id));
        }
        foreach (array_diff($was, $now) as $id) {
            $steps[] = Text::t('Threat list "%s": stop using it', Threats::name($id));
        }
        $rules = 0;
        foreach ($actions as $a) {
            if (str_starts_with($a['op'], 'fw.rule') && preg_match('/:(threats|doh(_own_\d+|_apple)?)$/', (string)($a['key'] ?? ''))) {
                $rules++;
            }
        }
        if ($rules > 0) {
            $steps[] = Text::n('Firewall: update %d rule that blocks threat addresses', 'Firewall: update %d rules that block threat addresses', $rules);
        }
        return $steps;
    }
}
