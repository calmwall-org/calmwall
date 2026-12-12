<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall;

use OPNsense\CalmWall\Engine\Csp;
use OPNsense\CalmWall\Ui\UiStrings;

/**
 * The CalmWall app (/ui/calmwall): its own full page inside the OPNsense GUI session;
 * login, ACL and CSRF come from OPNsense.
 */
class IndexController extends \OPNsense\Base\IndexController
{
    private const VERSION_FILE = '/usr/local/opnsense/version/calmwall';
    private const JS_DIR = '/usr/local/opnsense/www/js/calmwall';

    /** no OPNsense "default" layout: the app renders its own full page */
    public function initialize()
    {
        $this->view->session = $this->session;
    }

    public function indexAction()
    {
        $info = is_readable(self::VERSION_FILE) ? (json_decode(file_get_contents(self::VERSION_FILE), true) ?? []) : [];
        $version = preg_replace('/[^A-Za-z0-9._-]/', '', ($info['product_version'] ?? '0') . '-' . ($info['product_hash'] ?? ''));
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES;
        $this->view->app_version = $version;
        $this->view->strings_json = json_encode(UiStrings::all(), $flags);
        $this->view->importmap_json = json_encode(['imports' => $this->importMap($version)], $flags);
        $this->response->setHeader('Content-Security-Policy', Csp::header($this->view->importmap_json));
        // older browsers ignore frame-ancestors; set it here rather than rely on the core default
        $this->response->setHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->view->pick('OPNsense/CalmWall/app');
    }

    /** "cw/<file>.js" -> "/ui/js/calmwall/<file>.js?v=<version>": an update never runs stale cached modules */
    private function importMap(string $version): array
    {
        $map = [];
        $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::JS_DIR, \FilesystemIterator::SKIP_DOTS));
        foreach ($iter as $file) {
            if ($file->getExtension() !== 'js') {
                continue;
            }
            $rel = ltrim(substr($file->getPathname(), strlen(self::JS_DIR)), '/');
            $map['cw/' . $rel] = '/ui/js/calmwall/' . $rel . '?v=' . $version;
        }
        ksort($map);
        return $map;
    }
}
