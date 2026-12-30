<?php

declare(strict_types=1);

/*
 * This file is part of Elpan software.
 *
 * (c) PT Elpan Solusi Digital <https://elpan.io>
 *
 * For the full copyright and license information, please view the LICENSE file
 * that was distributed with this source code.
 */

namespace Elpan\Whmcs;

/**
 * A product setting, or its custom-field override, that the module cannot
 * send. Nothing has been asked of the server when it is thrown.
 */
final class SettingError extends \RuntimeException {}
