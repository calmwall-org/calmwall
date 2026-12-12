<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * What a configd answer means. OPNsense's Backend returns '' on a timeout, a lost connection and
 * "Execute error"; a script action answers "OK" or "Error (N)", a template reload "OK" or "ERR".
 */
final class Configd
{
    /** null when the action answered OK, otherwise the problem in plain words */
    public static function problem(string $action, string $answer): ?string
    {
        $answer = trim($answer);
        if ($answer === 'OK') {
            return null;
        }
        return $answer === '' ? Text::t('OPNsense did not answer "%s"', $action)
            : Text::t('OPNsense reported an error for "%s": %s', $action, mb_substr($answer, 0, 200));
    }

    /** an action whose answer is its output (script_output), not "OK": only no answer is a problem */
    public static function outputProblem(string $action, string $answer): ?string
    {
        return trim($answer) === '' ? self::problem($action, '') : null;
    }

    /** "auth sync user" prints {"status":"updated"} once the system account (console, SSH) is written */
    public static function syncProblem(string $answer): ?string
    {
        $r = json_decode(trim($answer), true);
        if (is_array($r) && ($r['status'] ?? '') === 'updated') {
            return null;
        }
        return self::problem('auth sync user', trim($answer) === '' ? '' : $answer);
    }

    public static function syncWarning(string $problem): string
    {
        return Text::t('The console and SSH password was not changed: %s. Save the password again.', $problem);
    }
}
