<?php

/*
 * Copyright (C) 2026 calmwall-org. All rights reserved.
 */


namespace OPNsense\CalmWall\Api;

use OPNsense\CalmWall\Adapter\Backups;
use OPNsense\Base\ApiMutableModelControllerBase;
use OPNsense\CalmWall\Adapter\Facts;
use OPNsense\CalmWall\Engine\Ip4;
use OPNsense\CalmWall\Engine\Preflight;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Config;

/**
 * /api/calmwall/settings/{get,set}
 */
class SettingsController extends ApiMutableModelControllerBase
{
    use ReadOnlyGuard;
    use ApplyAfterSave;

    protected static $internalModelName = 'calmwall';
    protected static $internalModelClass = 'OPNsense\CalmWall\CalmWall';

    public function getAction()
    {
        return ['settings' => $this->getModel()->settings->getNodes()];
    }

    /**
     * The only fields set here. Everything else (state, protection, login, IDS, DNS) belongs to its
     * own action, which checks it.
     */
    public const SETTABLE = ['address_base', 'trunk_interface', 'month_start_day', 'gateway_monitor_ip'];

    public function setAction()
    {
        return $this->saveAndApply(fn() => $this->store(), fn($a) => ($a['result'] ?? '') === 'saved');
    }

    private function store(): array
    {
        if (!$this->request->isPost() || !$this->request->hasPost('settings')) {
            return ['result' => 'failed'];
        }
        $posted = $this->request->getPost('settings');
        $other = is_array($posted) ? array_diff(array_keys($posted), self::SETTABLE) : ['settings'];
        if ($other !== []) {
            return ['result' => 'failed', 'message' => Text::t('These settings cannot be changed here: %s', implode(', ', $other))];
        }
        $mdl = $this->getModel();
        $trunk = (string)($posted['trunk_interface'] ?? $mdl->settings->trunk_interface);
        if ($trunk !== (string)$mdl->settings->trunk_interface
            && (($p = Preflight::trunkProblem($trunk, Facts::collect(), $mdl->networksArray())) !== null
            || ($p = Preflight::trunkChange((string)$mdl->settings->trunk_interface, $trunk, $mdl->networksArray(),
                $this->request->getClientAddress() ?: null)) !== null)) {
            return ['result' => 'failed', 'validations' => ['settings.trunk_interface' => $p]];
        }
        if (!Backups::beforeChange()) {
            return ['result' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        Config::getInstance()->lock();
        $mdl->settings->setNodes($posted);
        $result = $this->validate();
        $base = (string)$mdl->settings->address_base;
        if (empty($result['validations']) && $base !== '') {
            // the whole /16 of the base must not overlap WAN, LAN or other interfaces
            foreach (Facts::collect()['interfaces'] as $key => $if) {
                if (in_array($key, $this->managedInterfaces($mdl), true)) {
                    continue;
                }
                foreach ($if['ipv4'] as [$addr, $bits]) {
                    if (Ip4::overlaps($base . '.0.0', 16, $addr, (int)$bits)) {
                        $result['result'] = 'failed';
                        $result['validations']['settings.address_base'] = Text::t(
                            'The address plan %s.x.x overlaps with interface %s (%s/%d).',
                            $base,
                            $if['descr'] ?: strtoupper($key),
                            Ip4::network($addr, (int)$bits),
                            $bits
                        );
                        break 2;
                    }
                }
            }
        }
        if (empty($result['validations'])) {
            $this->save();
            $result = ['result' => 'saved'];
        } else {
            $result['result'] = 'failed';
        }
        return $result;
    }

    private function managedInterfaces($mdl): array
    {
        return array_filter(array_column($mdl->networksArray(), 'interface'));
    }
}
