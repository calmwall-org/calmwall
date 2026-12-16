<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Events;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;
use OPNsense\CalmWall\Engine\Secrets;

/**
 * Emergency stop and pause: only the stop/pause rules are applied, never other pending changes;
 * never refused: while the engine is busy the router queues it
 */
class ProtectionController extends ApiControllerBase
{
    use ReadOnlyGuard;

    public function statusAction()
    {
        $mdl = new CalmWall();
        $settings = $mdl->settingsArray();
        $paused = [];
        foreach ($mdl->networksArray() as $uuid => $net) {
            if ($net['paused']) {
                $paused[] = ['uuid' => $uuid, 'name' => $net['name'], 'since' => $net['paused_since'] ?: null];
            }
        }
        return [
            // queued: saved, it runs as soon as the engine is free (shown on every page)
            'stop' => ['active' => $settings['emergency_stop'], 'since' => $settings['emergency_since'] ?: null,
                'queued' => \OPNsense\CalmWall\Adapter\IdsJobs::wanted()['protection']],
            'paused' => $paused,
        ];
    }

    /**
     * GET protection/get: emergency stop, paused networks and the "verified working" status of Active
     * Protection (the Simple mode reuses it)
     */
    public function getAction()
    {
        $watch = json_decode(trim((string)(new \OPNsense\Core\Backend())->configdRun('calmwall ids_status', false, 20)), true);
        return $this->statusAction() + ['ids_status' => \OPNsense\CalmWall\Engine\IdsStatus::view(
            (new CalmWall())->settingsArray(), $watch['watch'] ?? [], time())];
    }

    public function stopAction()
    {
        return $this->switchStop(true);
    }

    public function restoreAction()
    {
        return $this->switchStop(false);
    }

    public function pauseAction($uuid = null)
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $paused = (string)$this->request->getPost('paused') === '1';
        $name = null;
        $this->change(function (CalmWall $mdl) use ($uuid, $paused, &$name) {
            $node = $uuid !== null ? $mdl->getNodeByReference('networks.network.' . $uuid) : null;
            if ($node !== null) {
                $name = (string)$node->name;
                $node->paused = $paused ? '1' : '0';
                $node->paused_since = $paused ? (string)time() : '';
            }
        });
        if ($name === null) {
            return ['status' => 'failed', 'message' => Text::t('Network not found.')];
        }
        $result = $this->engine($paused
            ? fn($names) => Text::t('The internet could not be paused for: %s. Look at Health.', $names)
            : fn($names) => Text::t('The internet could not be given back to: %s. Look at Health.', $names));
        if (in_array($result['status'] ?? '', ['ok', 'partial', 'queued'], true)) {
            (new Events())->add($paused ? 'network.paused' : 'network.resumed', 'info', $name, $paused
                ? Text::t('Internet paused for network "%s".', $name)
                : Text::t('Internet is back for network "%s".', $name));
        }
        return $result;
    }

    private function switchStop(bool $on): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        $since = 0;
        $this->change(function (CalmWall $mdl) use ($on, &$since) {
            $since = (int)(string)$mdl->settings->emergency_since;
            $mdl->settings->emergency_stop = $on ? '1' : '0';
            $mdl->settings->emergency_since = $on ? (string)time() : '';
        });
        $result = $this->engine($on
            ? fn($names) => Text::t('Emergency stop is on, but the internet could not be blocked for: %s. Look at Health.', $names)
            : fn($names) => Text::t('The internet could not be given back to: %s. Look at Health.', $names));
        if (in_array($result['status'] ?? '', ['ok', 'partial', 'queued'], true)) {
            $events = new Events();
            if ($on) {
                $events->add('protection.emergency_stop', 'warning', 'CalmWall',
                    Text::t('Emergency stop: the internet is blocked for all networks.'));
            } else {
                $minutes = $since > 0 ? max(1, (int)round((time() - $since) / 60)) : 0;
                $events->add('protection.emergency_restore', 'info', 'CalmWall', $minutes > 0
                    ? Text::n('The internet is back for all networks; it was blocked for %d minute.',
                        'The internet is back for all networks; it was blocked for %d minutes.', $minutes)
                    : Text::t('The internet is back for all networks.'));
            }
        }
        return $result;
    }

    private function change(callable $fn): void
    {
        $config = Config::getInstance();
        $config->lock();
        try {
            $mdl = new CalmWall();
            $fn($mdl);
            $mdl->serializeToConfig(false, true);
            $config->save();
        } finally {
            $config->unlock();
        }
    }

    /** $notCovered: the message when some networks did not follow, given their names */
    private function engine(callable $notCovered): array
    {
        $caller = $this->request->getClientAddress() ?: '-';
        $out = (new Backend())->configdpRun('calmwall protection', [$caller], false, 300);
        $result = json_decode(trim((string)$out), true);
        if (!is_array($result)) {
            return ['status' => 'error', 'message' => Text::t('The CalmWall engine did not answer: %s', Secrets::said((string)$out))];
        }
        if (($result['status'] ?? '') === 'queued') {
            // the engine is busy: the runner on the router does it as soon as it is free
            $result['message'] = Text::t('This is done when the change being applied now has finished. That can take up to 10 minutes.');
        } elseif (!empty($result['not_covered'])) {
            $result['message'] = $notCovered(implode(', ', $result['not_covered']));
            (new Events())->add('protection.not_covered', 'error', 'CalmWall', $result['message']);
        } elseif (!in_array($result['status'] ?? '', ['ok', 'partial', 'queued'], true)) {
            $result['message'] = Text::t('The firewall rules could not be changed. Details are in the event log.');
        }
        return $result;
    }
}
