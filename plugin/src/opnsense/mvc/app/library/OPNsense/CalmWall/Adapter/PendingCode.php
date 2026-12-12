<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

/**
 * The two-step secret being set up for one session. Every guess runs under an exclusive lock, so
 * parallel requests cannot get more tries than allowed.
 */
final class PendingCode
{
    private string $file;
    private int $ttl;

    public function __construct(string $file, int $ttl)
    {
        $this->file = $file;
        $this->ttl = $ttl;
    }

    public function save(array $p): void
    {
        RootFile::writePrivate($this->file, (string)json_encode($p));
        // setup keys of other sessions that were left behind
        foreach (glob(dirname($this->file) . '/totp-*') ?: [] as $f) {
            if ($f !== $this->file && $f !== $this->file . '.lock' && time() - (int)@filemtime($f) > $this->ttl) {
                @unlink($f);
            }
        }
    }

    public function load(): ?array
    {
        if (!is_file($this->file) || time() - (int)@filemtime($this->file) > $this->ttl) {
            return null;
        }
        $p = json_decode((string)@file_get_contents($this->file), true);
        return is_array($p) && time() - (int)($p['time'] ?? 0) <= $this->ttl ? $p : null;
    }

    public function drop(): void
    {
        @unlink($this->file);
        @unlink($this->file . '.lock');
    }

    /**
     * @param callable(string $seed): bool $right
     * @return string expired|too_many|wrong|ok
     */
    public function guess(callable $right, int $maxTries): string
    {
        if (!RootFile::privateDir(dirname($this->file))) {
            return 'expired';
        }
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return 'expired';
        }
        try {
            $p = $this->load();
            if ($p === null) {
                return 'expired';
            }
            if ((int)$p['tries'] >= $maxTries) {
                @unlink($this->file);
                return 'too_many';
            }
            $p['tries'] = (int)$p['tries'] + 1;
            $this->save($p);
            if (!$right((string)$p['seed'])) {
                return 'wrong';
            }
            $p['verified'] = time();
            $this->save($p);
            return 'ok';
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
