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
 * The module's hooks, which WHMCS loads from the module's directory: a
 * AI Site Builder top-up addon that becomes active has its credits granted
 * (lib/BuilderTopUp.php; README.md, "AI Site Builder top-ups"). It loads only
 * the classes it needs: elpan.php is WHMCS's to load.
 */

declare(strict_types=1);

use Elpan\Whmcs\BuilderTopUp;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/Tokens.php';
require_once __DIR__ . '/lib/ProductSettings.php';
require_once __DIR__ . '/lib/BuilderTopUp.php';

$elpanAddonActive = static function (array $vars): void {
    BuilderTopUp::onAddonActive($vars);
};

// On payment or the order's acceptance.
add_hook('AddonActivation', 1, $elpanAddonActive);

// On any change to Active, such as an administrator's.
add_hook('AddonActivated', 1, $elpanAddonActive);
