<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Stats;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Online;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Config;

/** "Who is online", read-only: the same list as the Devices counts on the Overview (Engine\Online). */
class DevicesController extends ApiControllerBase
{
    use ReadOnlyGuard;

    public function onlineAction()
    {
        $now = time();
        $networks = (new CalmWall())->networksArray();
        $descr = [];
        foreach (Config::getInstance()->object()->interfaces->children() as $key => $node) {
            $descr[$key] = (string)($node->descr ?? '') !== '' ? (string)$node->descr : strtoupper((string)$key);
        }
        $rows = [];
        foreach (Stats::online() as $r) {
            $r['network_name'] = $r['network'] === 'lan' ? Text::t('LAN')
                : ($networks[$r['network']]['name'] ?? ($descr[$r['interface']] ?? $r['interface']));
            $r['seen_text'] = Online::seenText($r, $now);
            unset($r['interface']);
            $rows[] = $r;
        }
        $want = (string)$this->request->get('network');
        $name = null;
        if ($want !== '') {
            if ($want !== 'lan' && !isset($networks[$want])) {
                return ['status' => 'failed', 'message' => Text::t('This network does not exist.')];
            }
            $rows = array_values(array_filter($rows, fn($r) => $r['network'] === $want));
            $name = $want === 'lan' ? Text::t('LAN') : $networks[$want]['name'];
        }
        return ['status' => 'ok', 'now' => $now, 'network' => $want !== '' ? ['id' => $want, 'name' => $name] : null,
            'devices' => $rows];
    }
}
