<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\IdsAlertRules;
use OPNsense\CalmWall\Engine\Text;

/** Suricata's alerts from its EVE log, which CalmWall turns on with syslog_eve. Root only */
class IdsAlerts
{
    public const EVE = '/var/log/suricata/eve.json';
    public const STATE = '/var/db/calmwall/idsalerts.json';
    private const TAIL = 4 * 1048576;

    /** the newest alerts, plain, repeats grouped per signature, device and day, newest first */
    public static function recent(int $limit = 20): array
    {
        $size = (int)@filesize(self::EVE);
        $alerts = self::read(max(0, $size - self::TAIL), $size);
        return IdsAlertRules::group(IdsAlertRules::plain($alerts, self::networks(), DeviceNames::byIp()), $limit);
    }

    /** cron (every minute): events for new alerts of severity 1-2, one per device, signature and hour */
    public static function watch(): int
    {
        $state = self::state();
        $size = (int)@filesize(self::EVE);
        $offset = (int)($state['offset'] ?? $size);
        if ($offset > $size) {
            $offset = 0; // rotated
        }
        $alerts = self::read(max($offset, $size - self::TAIL), $size);
        [$events, $seen, $over] = IdsAlertRules::events(IdsAlertRules::plain($alerts, self::networks(),
            $alerts !== [] ? DeviceNames::byIp() : []), $state['seen'] ?? []);
        $log = new Events();
        foreach ($events as $e) {
            $log->add('threat.blocked', $e['severity'], $e['network'], $e['message']);
        }
        if ($over > 0) {
            $log->add('threat.blocked', 'warning', 'CalmWall', Text::n('%d more threat alert was not listed one by one.',
                '%d more threat alerts were not listed one by one.', $over));
        }
        $skipped = Events::skipped($log, $size - $offset - self::TAIL, (int)($state['skipped_hour'] ?? 0), Text::t('IDS'));
        self::save(['offset' => $size, 'seen' => $seen, 'skipped_hour' => $skipped]);
        return count($events);
    }

    private static function read(int $from, int $to): array
    {
        $out = [];
        $fh = @fopen(self::EVE, 'r');
        if ($fh === false || $to <= $from) {
            return $out;
        }
        fseek($fh, $from);
        if ($from > 0) {
            fgets($fh); // a partial line
        }
        while (ftell($fh) < $to && ($line = fgets($fh)) !== false) {
            if (str_contains($line, '"event_type":"alert"')) {
                $row = json_decode($line, true);
                if (is_array($row)) {
                    $out[] = $row;
                }
            }
        }
        fclose($fh);
        return $out;
    }

    private static function networks(): array
    {
        $out = [];
        foreach ((new CalmWall())->networksArray() as $net) {
            if ((string)$net['subnet'] !== '') {
                $out[(string)$net['subnet']] = (string)$net['name'];
            }
        }
        $lan = Facts::lanSubnet();
        if ($lan !== null) {
            $out[$lan] = 'LAN';
        }
        return $out;
    }

    private static function state(): array
    {
        $data = @file_get_contents(self::STATE);
        $state = $data !== false ? json_decode($data, true) : null;
        return is_array($state) ? $state : [];
    }

    private static function save(array $state): void
    {
        RootFile::writePrivate(self::STATE, (string)json_encode($state), LOCK_EX);
    }
}
