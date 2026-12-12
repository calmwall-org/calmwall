<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\Retention;

/**
 * CalmWall's own copies of config.xml, root only. A copy holds secrets and never goes through the
 * API; only its metadata does.
 */
class Snapshots
{
    public const DIR = '/conf/calmwall/snapshots';
    public const CONFIG = '/conf/config.xml';
    public const MIN_FREE = 5 * 1024 * 1024;

    private string $dir;
    private string $config;

    public function __construct(?string $dir = null, ?string $config = null)
    {
        $this->dir = $dir ?? self::DIR;
        $this->config = $config ?? self::CONFIG;
    }

    /** @return array[] newest first */
    public function list(): array
    {
        $out = [];
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            $meta = json_decode((string)file_get_contents($file), true);
            if (is_array($meta) && isset($meta['id']) && is_file($this->path($meta['id']))) {
                $out[] = $meta;
            }
        }
        usort($out, fn($a, $b) => [$b['time'], $b['id']] <=> [$a['time'], $a['id']]);
        return $out;
    }

    public function get(string $id): ?array
    {
        if (!self::validId($id) || !is_file($this->dir . "/$id.json")) {
            return null;
        }
        $meta = json_decode((string)file_get_contents($this->dir . "/$id.json"), true);
        return is_array($meta) ? $meta : null;
    }

    public function path(string $id): string
    {
        return $this->dir . '/' . $id . '.xml';
    }

    public static function validId(string $id): bool
    {
        return preg_match(\OPNsense\CalmWall\Engine\ConfigdArgs::BACKUP_ID, $id) === 1;
    }

    public function create(string $kind, string $reason, string $status = 'done', array $extra = []): array
    {
        $this->ensureDir();
        if (@disk_free_space($this->dir) !== false && disk_free_space($this->dir) < self::MIN_FREE) {
            throw new \RuntimeException('not enough free space for a backup');
        }
        $content = $this->readConfig();
        $parsed = ConfigReader::string($content);
        if ($parsed === null) {
            throw new \RuntimeException('config.xml could not be read');
        }
        $time = time();
        do {
            $id = date('Ymd-His', $time) . '-' . bin2hex(random_bytes(2));
        } while (is_file($this->path($id)));
        $old = umask(0077);
        try {
            file_put_contents($this->path($id), $content, LOCK_EX);
            chmod($this->path($id), 0600);
            $meta = array_merge([
                'id' => $id, 'time' => $time, 'kind' => $kind, 'status' => $status, 'reason' => $reason,
                'summary' => '', 'note' => '', 'size' => strlen($content), 'sha256' => hash('sha256', $content),
                'calmwall_version' => self::calmwallVersion(), 'model_version' => $parsed['calmwall_version'],
                'opnsense_version' => self::opnsenseVersion(), 'caller' => null,
            ], $extra);
            $this->writeMeta($meta);
        } finally {
            umask($old);
        }
        $this->prune();
        return $meta;
    }

    /** taken at the first saved change, because by apply time config.xml already holds it */
    public function open(): array
    {
        return $this->current() ?? $this->create('auto', 'before a change', 'open');
    }

    public function current(): ?array
    {
        foreach ($this->list() as $m) {
            if ($m['status'] === 'open') {
                return $m;
            }
        }
        return null;
    }

    public function update(string $id, array $fields): ?array
    {
        $meta = $this->get($id);
        if ($meta === null) {
            return null;
        }
        $meta = array_merge($meta, $fields);
        $this->writeMeta($meta);
        return $meta;
    }

    public function delete(string $id): bool
    {
        if (!self::validId($id)) {
            return false;
        }
        @unlink($this->path($id));
        return @unlink($this->dir . "/$id.json");
    }

    /** the copy is complete and is a CalmWall config of this or an older model version */
    public function verify(string $id, ?string $installedModel = null): ?string
    {
        $meta = $this->get($id);
        if ($meta === null || !is_file($this->path($id))) {
            return 'not found';
        }
        $content = (string)file_get_contents($this->path($id));
        if (hash('sha256', $content) !== ($meta['sha256'] ?? '')) {
            return 'damaged';
        }
        $parsed = ConfigReader::string($content);
        if ($parsed === null || $parsed['calmwall_version'] === null) {
            return 'damaged';
        }
        if ($installedModel !== null && version_compare($parsed['calmwall_version'], $installedModel, '>')) {
            return 'newer';
        }
        return null;
    }

    public function prune(): array
    {
        $gone = Retention::prune($this->list());
        foreach ($gone as $id) {
            $this->delete($id);
        }
        return $gone;
    }

    private function ensureDir(): void
    {
        foreach ([dirname($this->dir), $this->dir] as $d) {
            if (!is_dir($d)) {
                mkdir($d, 0700, true);
            }
            @chmod($d, 0700);
        }
    }

    /** read config.xml under a shared lock (OPNsense writes it under an exclusive one) */
    private function readConfig(): string
    {
        $fh = fopen($this->config, 'r');
        if ($fh === false) {
            throw new \RuntimeException('config.xml cannot be opened');
        }
        try {
            $waited = 0;
            while (!flock($fh, LOCK_SH | LOCK_NB)) {
                if ($waited++ > 100) {
                    throw new \RuntimeException('config.xml is locked');
                }
                usleep(100000);
            }
            $content = stream_get_contents($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }
        return (string)$content;
    }

    private function writeMeta(array $meta): void
    {
        $file = $this->dir . '/' . $meta['id'] . '.json';
        file_put_contents($file . '.tmp', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
        chmod($file . '.tmp', 0600);
        rename($file . '.tmp', $file);
    }

    public static function calmwallVersion(): string
    {
        $info = json_decode((string)@file_get_contents('/usr/local/opnsense/version/calmwall'), true);
        return (string)($info['product_version'] ?? '');
    }

    public static function opnsenseVersion(): string
    {
        $info = json_decode((string)@file_get_contents('/usr/local/opnsense/version/core'), true);
        return (string)($info['product_version'] ?? '');
    }
}
