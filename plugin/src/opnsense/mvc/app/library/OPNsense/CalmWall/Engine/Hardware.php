<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Hardware recommendation for threat protection (used on the Protection page and by
 * the setup wizard). Approximate: VM measurements only until real hardware is measured.
 */
final class Hardware
{
    /** @return array ['level', 'mode', 'line'] */
    public static function recommend(string $cpu, int $cores, int $ramMb): array
    {
        if ($cores <= 2 || $ramMb < 3500) {
            [$level, $mode] = [1, 'alert'];
        } elseif ($cores >= 6 && $ramMb >= 7500) {
            [$level, $mode] = [4, 'block'];
        } else {
            [$level, $mode] = [3, 'block'];
        }
        // "Intel(R) Core(TM) i5-8500T CPU @ 2.10GHz" -> "Intel Core i5-8500T"
        $cpu = trim(preg_replace(['/\((R|TM)\)/i', '/\s+CPU\b.*$/', '/\s+@.*$/', '/\s+/'], ['', '', '', ' '], $cpu));
        $device = trim(sprintf('%s, %s, %s', $cpu !== '' ? $cpu : Text::t('this router'),
            Text::n('%d core', '%d cores', $cores), Filters::size($ramMb)), ', ');
        $line = $mode === 'block'
            ? Text::t('We recommend Level %d (%s), Block threats, for your router (%s).', $level, Ids::levelName($level), $device)
            : Text::t('We recommend Level %d (%s), Only warn me, for your router (%s): blocking checks every packet and needs a stronger CPU.',
                $level, Ids::levelName($level), $device);
        return ['level' => $level, 'mode' => $mode, 'line' => $line . ' ' . Text::t('You can choose another one. If the internet gets slow or something stops working, choose a lower level. (Approximate: measured in a virtual machine.)')];
    }
}
