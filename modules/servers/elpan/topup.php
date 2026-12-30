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
 * The admin button "Grant AI Site Builder top-ups", which the addon hook runs
 * too (lib/BuilderTopUp.php; README.md, "AI Site Builder top-ups").
 */

declare(strict_types=1);

use Elpan\Whmcs\ApiError;
use Elpan\Whmcs\BuilderTopUp;
use Elpan\Whmcs\ProductSettings;
use Elpan\Whmcs\SettingError;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Grants the tokens of every active top-up addon of the service that has
 * not had them, as `top_up` grants that expire after the product's
 * top-up validity. Each addon once, whatever runs this how often.
 *
 * @param array<string, mixed> $params
 */
function elpan_GrantBuilderTopUps(array $params): string
{
    $settings = ProductSettings::fromParams($params);

    if ($settings->isReseller()) {
        return 'A Reseller product has no AI Site Builder credits of its own: a top-up addon goes on an Account product\'s service.';
    }

    $username = elpan_param($params, 'username');

    if ($username === '') {
        return 'The service has no username: it names the Elpan account.';
    }

    try {
        $expiresAt = $settings->topUpExpiresAt(new DateTimeImmutable());
    } catch (SettingError $e) {
        return $e->getMessage();
    }

    BuilderTopUp::ensureTable();

    $serviceId = (int) elpan_param($params, 'serviceid');
    $errors = [];

    foreach (BuilderTopUp::pending($serviceId) as $id => [$name, $tokens]) {
        try {
            if (!BuilderTopUp::claim($id, $serviceId, $username, $tokens, $expiresAt)) {
                continue;
            }
        } catch (RuntimeException $e) {
            $errors[] = sprintf('"%s" (addon #%d) was not granted: its claim could not be recorded (%s). Press "Grant AI Site Builder top-ups" again.', $name, $id, $e->getMessage());

            continue;
        }

        $body = ['tokens' => $tokens, 'source' => 'top_up'];

        if ($expiresAt !== null) {
            $body['expiresAt'] = $expiresAt;
        }

        try {
            $reply = elpan_request($params, BuilderTopUp::FUNCTION, 'POST', 'accounts/' . rawurlencode($username) . '/site-builder/grants', $body);
        } catch (ApiError $e) {
            BuilderTopUp::release($id);
            $errors[] = sprintf('"%s" (addon #%d) was not granted: %s Fix the cause, then press "Grant AI Site Builder top-ups".', $name, $id, $e->describe());

            continue;
        }

        // The answer is the account's metering, its grants newest first.
        $grants = is_array($reply['grants'] ?? null) ? $reply['grants'] : [];
        $newest = is_array($grants[0] ?? null) ? $grants[0] : [];
        BuilderTopUp::granted($id, elpan_string($newest['id'] ?? null));
    }

    return $errors === [] ? 'success' : implode(' ', $errors);
}
