<?php

/*
 * This file is part of Elpan software.
 *
 * (c) PT Elpan Solusi Digital <https://elpan.io>
 *
 * For the full copyright and license information, please view the LICENSE file
 * that was distributed with this source code.
 */

/*
 * Starts the fake Elpan server on a free loopback port for the whole run
 * and points the module at it (ELPAN_WHMCS_API_BASE), then loads the
 * WHMCS fakes and the module and its hooks as WHMCS would.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/stubs/whmcs.php';
require __DIR__ . '/FakeApi.php';

FakeApi::start();

define('WHMCS', true);
define('ELPAN_WHMCS_API_BASE', FakeApi::baseUrl());

require __DIR__ . '/../modules/servers/elpan/elpan.php';
require __DIR__ . '/../modules/servers/elpan/hooks.php';
