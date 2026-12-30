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
 * The Reseller product: a product whose "Product type" setting is Reseller
 * provisions an Elpan provider (elpan-issues plans/reseller-accounts.md
 * §10) over the admin API's `/api/v1/providers`, instead of an account.
 * elpan.php hands each WHMCS function over to these when the product is
 * one.
 *
 * The service's username is the provider's name and its first staff
 * user's username, the same string: Create makes it from the WHMCS
 * username (README.md, "The provider's name") and writes it back to the
 * service when it differs, so every later call finds the provider by it.
 */

declare(strict_types=1);

use Elpan\Whmcs\ApiError;
use Elpan\Whmcs\ProductSettings;
use Elpan\Whmcs\SettingError;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Creates the reseller with the product's allowance and its first staff
 * user, then hands the staff user their credential: the service's password
 * (sent with the creation) or the setup link by the setup email.
 *
 * @param array<string, mixed> $params
 */
function elpan_resellerCreate(array $params, ProductSettings $settings): string
{
    try {
        $allowance = $settings->allowance();
    } catch (SettingError $e) {
        return $e->getMessage();
    }

    $template = $settings->setupEmail();

    if ($settings->handsOffPassword() && elpan_param($params, 'password') === '') {
        return 'The service has no password to give the reseller\'s staff user: set one on the service, or hand off a setup link.';
    }

    if (!$settings->handsOffPassword()) {
        if ($template === '') {
            return 'The product hands off a setup link but names no setup email: set its "Setup email" module setting, or hand off the password.';
        }

        if (!elpan_templateExists($template)) {
            return sprintf('There is no product email template "%s" for the setup link: create it (the module\'s README.md, "The setup email") or name another in the product\'s "Setup email" setting. Nothing was created.', $template);
        }
    }

    $name = elpan_resellerName($params);
    $body = ['name' => $name, 'username' => $name] + $allowance;

    if ($settings->handsOffPassword()) {
        $body['password'] = elpan_param($params, 'password');
    }

    try {
        $created = elpan_request($params, 'CreateAccount', 'POST', 'providers', $body);
    } catch (ApiError $e) {
        if ($e->status === 404) {
            return $e->describe() . ' The server has no providers: a Reseller product needs an Elpan server with providers, at its own hostname with a server API key (espat_…), not a provider\'s.';
        }

        return $e->describe();
    }

    if ($name !== elpan_param($params, 'username')) {
        Capsule::table('tblhosting')
            ->where('id', (int) elpan_param($params, 'serviceid'))
            ->update(['username' => $name]);
    }

    if (!$settings->handsOffPassword()) {
        $error = elpan_sendSetupEmail($params, $template, $name, $created['setupLink'] ?? null);

        if ($error !== null) {
            return sprintf('Reseller %s was created, but ', $name) . $error . ' It exists: do not run Create again. Fix the cause, then use Send setup link, and set the service Active.';
        }
    }

    return 'success';
}

/**
 * Sends the product's allowance. A blank setting is not sent, so the
 * reseller keeps what it has for it.
 *
 * @param array<string, mixed> $params
 */
function elpan_resellerChangePackage(array $params, ProductSettings $settings): string
{
    try {
        $allowance = $settings->allowance();
    } catch (SettingError $e) {
        return $e->getMessage();
    }

    return elpan_resellerRun($params, 'ChangePackage', 'PATCH', '', $allowance);
}

/**
 * Suspends the reseller with the reason WHMCS gives: its staff cannot sign
 * in, its API keys are refused, and each of its accounts is held suspended
 * until it is unsuspended.
 *
 * @param array<string, mixed> $params
 */
function elpan_resellerSuspend(array $params): string
{
    $reason = trim(elpan_param($params, 'suspendreason'));

    return elpan_resellerRun($params, 'SuspendAccount', 'POST', 'suspension', $reason === '' ? null : ['reason' => $reason]);
}

/**
 * Lifts the reseller's suspension, and the hold it placed on its accounts;
 * an account suspended for another reason stays so.
 *
 * @param array<string, mixed> $params
 */
function elpan_resellerUnsuspend(array $params): string
{
    return elpan_resellerRun($params, 'UnsuspendAccount', 'DELETE', 'suspension');
}

/**
 * Terminates the reseller, which the server refuses (409) while it owns
 * accounts (plans/reseller-accounts.md D7): a billing event never takes
 * its customers down. The operator moves or terminates them first.
 *
 * @param array<string, mixed> $params
 */
function elpan_resellerTerminate(array $params): string
{
    $name = elpan_param($params, 'username');

    if ($name === '') {
        return 'The service has no username: it names the Elpan provider.';
    }

    try {
        elpan_request($params, 'TerminateAccount', 'POST', 'providers/' . rawurlencode($name) . '/termination', ['confirmed' => true]);
    } catch (ApiError $e) {
        if ($e->status === 409) {
            return $e->describe() . sprintf(' Nothing was terminated. In Elpan\'s admin app, open Hosting Providers › %s › Accounts and move its accounts to another owner or terminate them, then run Terminate again.', $name);
        }

        return $e->describe();
    }

    return 'success';
}

/**
 * Sets the password of the reseller's first staff user, the service's
 * username.
 *
 * @param array<string, mixed> $params
 */
function elpan_resellerChangePassword(array $params): string
{
    return elpan_resellerRun($params, 'ChangePassword', 'PUT', elpan_resellerStaffPath($params, 'password'), ['password' => elpan_param($params, 'password')]);
}

/**
 * Resets the staff user's credentials and sends the new setup link by the
 * setup email. Their password stops working and their sessions end.
 *
 * @param array<string, mixed> $params
 */
function elpan_resellerSendSetupLink(array $params, string $template): string
{
    $name = elpan_param($params, 'username');

    if ($name === '') {
        return 'The service has no username: it names the Elpan provider.';
    }

    try {
        $reset = elpan_request($params, 'SendSetupLink', 'POST', 'providers/' . rawurlencode($name) . '/' . elpan_resellerStaffPath($params, 'credential-resets'), ['confirmed' => true]);
    } catch (ApiError $e) {
        return $e->describe();
    }

    return elpan_sendSetupEmail($params, $template, $name, $reset['setupLink'] ?? null) ?? 'success';
}

/**
 * A WHMCS administrator is signed in to the provider app as the provider's
 * staff user; the customer is sent to the provider app's sign-in page.
 *
 * The administrator's sign-in calls `POST /api/v1/providers/{name}/users/
 * {username}/impersonations` (`elpanctl provider user impersonate`),
 * answered 201 `{"url": …}` as the account's `impersonations` is: a
 * one-shot link, opened within minutes. A server from before the providers
 * answers 404, and the message says where to sign in instead.
 *
 * The customer goes to the provider app the admin API's `GET /api/v1/server`
 * names in `providerUrl`: its address on the server's own hostname, null
 * only on a server without one, where `https://provider.<hostname>/` is
 * where it is served.
 *
 * @param array<string, mixed> $params
 *
 * @return array{success: bool, redirectTo?: string, errorMsg?: string}
 */
function elpan_resellerSingleSignOn(array $params): array
{
    $name = elpan_param($params, 'username');

    if ($name === '') {
        return ['success' => false, 'errorMsg' => 'The service has no username: it names the Elpan provider.'];
    }

    try {
        if (elpan_isAdmin()) {
            $reply = elpan_request($params, 'ServiceSingleSignOn', 'POST', 'providers/' . rawurlencode($name) . '/' . elpan_resellerStaffPath($params, 'impersonations'));
            $url = $reply['url'] ?? null;
        } else {
            $reply = elpan_request($params, 'ServiceSingleSignOn', 'GET', 'server');
            $url = $reply['providerUrl'] ?? null;
            $hostname = elpan_string($reply['hostname'] ?? null);

            // A server that names no provider app (`providerUrl` null, or
            // one from before it) serves it at provider.<server>.
            if (!is_string($url) && $hostname !== '') {
                $url = 'https://provider.' . $hostname . '/';
            }
        }
    } catch (ApiError $e) {
        $message = $e->describe();

        if ($e->status === 404 && elpan_isAdmin()) {
            $message .= sprintf(' If the provider exists, this server cannot sign you in as its staff user from WHMCS: in Elpan\'s admin app, open Hosting Providers › %s › Staff users and use Sign in as.', $name);
        }

        return ['success' => false, 'errorMsg' => $message];
    }

    if (!is_string($url) || $url === '') {
        return ['success' => false, 'errorMsg' => 'The server answered no URL to sign in at.'];
    }

    return ['success' => true, 'redirectTo' => $url];
}

/**
 * One service's usage: the storage the reseller's accounts use, its storage
 * allowance (0 is no limit), its accounts' bandwidth of the month and its
 * monthly allowance of that, in MB. False when the reseller is not on the
 * server.
 *
 * @param array<string, mixed> $params
 *
 * @return array{diskusage: int, disklimit: int, bwusage?: int, bwlimit?: int}|false|null null when the server gave no figure
 *
 * @throws ApiError
 */
function elpan_resellerUsage(array $params, string $name): array|false|null
{
    try {
        $reseller = elpan_request($params, 'UsageUpdate', 'GET', 'providers/' . rawurlencode($name));
    } catch (ApiError $e) {
        if ($e->status === 404) {
            return false;
        }

        throw $e;
    }

    $usage = is_array($reseller['usage'] ?? null) ? $reseller['usage'] : [];
    $allowance = is_array($reseller['allowance'] ?? null) ? $reseller['allowance'] : [];
    $used = elpan_sizeBytes($usage['storageUsed'] ?? null);

    if ($used === null) {
        return null;
    }

    $limit = elpan_sizeBytes($allowance['storage'] ?? null);

    return [
        'diskusage' => intdiv($used, 1048576),
        'disklimit' => $limit === null ? 0 : intdiv($limit, 1048576),
    ] + elpan_bandwidthUsage($usage) + elpan_bandwidthLimit($allowance, 'bandwidth');
}

/**
 * One provider operation: `$action` is under `providers/<name>/`, or the
 * reseller itself when empty.
 *
 * @param array<string, mixed>                $params
 * @param 'GET'|'POST'|'PUT'|'PATCH'|'DELETE' $method
 * @param array<string, mixed>|null           $body
 */
function elpan_resellerRun(array $params, string $function, string $method, string $action, ?array $body = null): string
{
    $name = elpan_param($params, 'username');

    if ($name === '') {
        return 'The service has no username: it names the Elpan provider.';
    }

    try {
        elpan_request($params, $function, $method, 'providers/' . rawurlencode($name) . ($action === '' ? '' : '/' . $action), $body);
    } catch (ApiError $e) {
        return $e->describe();
    }

    return 'success';
}

/**
 * `users/<username>/<action>`: the reseller's first staff user, whose
 * username is the reseller's name.
 *
 * @param array<string, mixed> $params
 */
function elpan_resellerStaffPath(array $params, string $action): string
{
    return 'users/' . rawurlencode(elpan_param($params, 'username')) . '/' . $action;
}

/**
 * The provider's name, which is also its first staff user's username: the
 * service's username made into a name Elpan takes (a lowercase letter,
 * then up to 31 lowercase letters, digits and hyphens, not ending with
 * one): lowercased, every run of other characters a hyphen, leading
 * characters up to the first letter dropped, cut to 32. A username that
 * gives nothing (all digits, say) gives way to the first label of the
 * service's domain, made the same way, then to `r<service id>`.
 *
 * @param array<string, mixed> $params
 */
function elpan_resellerName(array $params): string
{
    $domain = strtolower(trim(elpan_param($params, 'domain')));

    foreach ([elpan_param($params, 'username'), explode('.', $domain)[0]] as $candidate) {
        $name = strtolower(trim($candidate));
        $name = (string) preg_replace('/[^a-z0-9]+/', '-', $name);
        $name = (string) preg_replace('/^[^a-z]+/', '', $name);
        $name = rtrim(substr($name, 0, 32), '-');

        if (preg_match('/^[a-z](?:[a-z0-9-]{0,30}[a-z0-9])?$/D', $name) === 1) {
            return $name;
        }
    }

    return 'r' . elpan_param($params, 'serviceid');
}

/**
 * Whether the service's product is a Reseller product, from the product's
 * row: for the usage import, which runs per server, not per product.
 */
function elpan_productIsReseller(int $productId): bool
{
    $column = 'configoption' . ProductSettings::position('productType');

    foreach (Capsule::table('tblproducts')->where('id', $productId)->get(['id', $column]) as $product) {
        return strcasecmp(elpan_string(get_object_vars($product)[$column] ?? null), ProductSettings::TYPE_RESELLER) === 0;
    }

    return false;
}

/**
 * A size as the admin API writes one, in bytes; null for none: `500Gi` is
 * binary, `500G` decimal, `0B` bytes. A server from before `Gi` writes
 * `500GB`, which is binary; a newer one never writes a `GB`.
 */
function elpan_sizeBytes(mixed $size): ?int
{
    if (!is_string($size) || preg_match('/^(\d+)(B|[KMGT](?:i|B)?)$/D', trim($size), $m) !== 1) {
        return null;
    }

    if ($m[2] === 'B') {
        return (int) $m[1];
    }

    $base = strlen($m[2]) === 1 ? 1000 : 1024;

    return (int) $m[1] * $base ** (int) (strpos('KMGT', $m[2][0]) + 1);
}
