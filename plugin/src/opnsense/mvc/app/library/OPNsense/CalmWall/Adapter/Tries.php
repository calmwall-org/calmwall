<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

/**
 * Wrong guesses of one session (the current password before a login change). A try is taken
 * under an exclusive lock before the check, so parallel requests get no more than the limit.
 */
final class Tries
{
    private string $file;
    private int $window;

    public function __construct(string $file, int $window)
    {
        $this->file = $file;
        $this->window = $window;
    }

    /** false when the limit is reached within the window */
    public function take(int $max): bool
    {
        if (!RootFile::privateDir(dirname($this->file))) {
            return false;
        }
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return false;
        }
        try {
            $t = json_decode((string)@file_get_contents($this->file), true);
            $n = is_array($t) && time() - (int)($t['since'] ?? 0) <= $this->window ? (int)$t['n'] : 0;
            if ($n >= $max) {
                return false;
            }
            $since = $n === 0 ? time() : (int)$t['since'];
            RootFile::writePrivate($this->file, (string)json_encode(['n' => $n + 1, 'since' => $since]));
            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function reset(): void
    {
        @unlink($this->file);
        @unlink($this->file . '.lock');
    }
}
