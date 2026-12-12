#!/usr/local/bin/php
<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

/* The boot hook prints these lines on the console once the login prompt is up. */

require_once('script/load_phalcon.php');

// no key, secret or password in any trace or log line
\OPNsense\CalmWall\Engine\Secrets::quietTraces();

use OPNsense\CalmWall\Adapter\Media;
use OPNsense\CalmWall\Engine\Console;
use OPNsense\Core\Config;

$lan = (string)(Config::getInstance()->object()->interfaces->lan->ipaddr ?? '');
echo Console::screen(Console::lines($lan, Media::live()));
