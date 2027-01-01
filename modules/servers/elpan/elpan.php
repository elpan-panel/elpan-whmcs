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
 * Elpan provisioning module for WHMCS.
 *
 * Creates, changes, suspends and terminates Elpan accounts over the
 * server's API (`/api/v1`), with a server API key in the WHMCS server's
 * Access Hash, or providers (what other panels call resellers) for a product whose
 * "Product type" is Reseller
 * (reseller.php). README.md says how to set it up; elpan-docs-admin
 * "Billing systems" is the server's side.
 */

declare(strict_types=1);

use Elpan\Whmcs\ApiClient;
use Elpan\Whmcs\ApiError;
use Elpan\Whmcs\BuilderTopUp;
use Elpan\Whmcs\ProductSettings;
use Elpan\Whmcs\SettingError;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/ApiError.php';
require_once __DIR__ . '/lib/SettingError.php';
require_once __DIR__ . '/lib/ApiClient.php';
require_once __DIR__ . '/lib/Tokens.php';
require_once __DIR__ . '/lib/ProductSettings.php';
require_once __DIR__ . '/lib/BuilderTopUp.php';
require_once __DIR__ . '/reseller.php';
require_once __DIR__ . '/topup.php';

/**
 * @return array<string, string|bool>
 */
function elpan_MetaData(): array
{
    return [
        'DisplayName' => 'Elpan',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultNonSSLPort' => '443',
        'DefaultSSLPort' => '443',
        'ServiceSingleSignOnLabel' => 'Log in to Elpan',
        'ListAccountsUniqueIdentifierDisplayName' => 'Username',
        'ListAccountsUniqueIdentifierField' => 'username',
    ];
}

/**
 * @return array<string, array<string, string>>
 */
function elpan_ConfigOptions(): array
{
    return ProductSettings::configOptions();
}

/**
 * Asks the server's `ping` with the key. The admin API answers the admin
 * user the key acts as (`admin_user`); a provider's API, at
 * `provider.<server>`, the provider and its staff user (`provider`,
 * `staff_user`, `api_key`). Either is a working key.
 *
 * @param array<string, mixed> $params
 *
 * @return array{success: bool, error: string}
 */
function elpan_TestConnection(array $params): array
{
    try {
        $reply = elpan_request($params, 'TestConnection', 'GET', 'ping');
    } catch (ApiError $e) {
        return ['success' => false, 'error' => $e->describe()];
    }

    $admin = is_array($reply['admin_user'] ?? null) ? elpan_string($reply['admin_user']['username'] ?? null) : '';
    $staff = is_array($reply['staff_user'] ?? null) ? elpan_string($reply['staff_user']['name'] ?? $reply['staff_user']['username'] ?? null) : '';
    $provider = is_array($reply['provider'] ?? null) ? elpan_string($reply['provider']['name'] ?? null) : '';

    if ($admin !== '' || ($provider !== '' && $staff !== '')) {
        return ['success' => true, 'error' => ''];
    }

    return ['success' => true, 'error' => 'The key works, but the server did not say which admin user or provider it acts as.'];
}

/**
 * Creates the account, on the product's plan or with its limits, and with
 * the order's domain when it has one, then hands the holder their
 * credential: the setup link by the setup email, or the service's
 * password.
 *
 * @param array<string, mixed> $params
 */
function elpan_CreateAccount(array $params): string
{
    if (($settings = ProductSettings::fromParams($params))->isReseller()) {
        return elpan_resellerCreate($params, $settings);
    }

    try {
        $body = ['username' => elpan_username($params)] + $settings->accountLimits();
    } catch (SettingError $e) {
        return $e->getMessage();
    }

    $template = $settings->setupEmail();

    if ($settings->handsOffPassword() && elpan_param($params, 'password') === '') {
        return 'The service has no password to give the account: set one on the service, or hand off a setup link.';
    }

    if (!$settings->handsOffPassword()) {
        if ($template === '') {
            return 'The product hands off a setup link but names no setup email: set its "Setup email" module setting, or hand off the password.';
        }

        if (!elpan_templateExists($template)) {
            return sprintf('There is no product email template "%s" for the setup link: create it (the module\'s README.md, "The setup email") or name another in the product\'s "Setup email" setting. Nothing was created.', $template);
        }
    }

    if (($group = $settings->ipAddressGroup()) !== null) {
        $body['ipAddressGroup'] = $group;
    }

    if (($locale = $settings->locale()) !== null) {
        $body['locale'] = $locale;
    }

    $domain = strtolower(trim(elpan_param($params, 'domain')));

    if ($domain !== '') {
        $body['domain'] = $domain;
    }

    try {
        $created = elpan_request($params, 'CreateAccount', 'POST', 'accounts', $body);
    } catch (ApiError $e) {
        return $e->describe();
    }

    $username = $body['username'];

    if ($username !== elpan_param($params, 'username')) {
        Capsule::table('tblhosting')
            ->where('id', (int) elpan_param($params, 'serviceid'))
            ->update(['username' => $username]);
    }

    $stuck = sprintf('Account %s was created, but ', $username);
    $after = ' It exists: do not run Create again. Fix the cause, then %s, and set the service Active.';

    if ($settings->handsOffPassword()) {
        try {
            elpan_request($params, 'CreateAccount', 'PATCH', 'accounts/' . rawurlencode($username), ['password' => elpan_param($params, 'password')]);
        } catch (ApiError $e) {
            return $stuck . 'its password could not be set: ' . $e->describe() . sprintf($after, 'use Change Password');
        }
    } else {
        $error = elpan_sendSetupEmail($params, $template, $username, $created['setupLink'] ?? null);

        if ($error !== null) {
            return $stuck . $error . sprintf($after, 'use Send setup link');
        }
    }

    // A server before elpan-panel 1.1.190 ignores `domain` on creation and
    // answers no `domain`: the domain is added in a second call.
    if ($domain !== '' && !is_string($created['domain'] ?? null)) {
        $error = elpan_addDomainAfterCreate($params, $username, $domain);

        if ($error !== null) {
            return $stuck . sprintf('its domain %s could not be added: ', $domain) . $error . sprintf($after, 'add the domain on the server');
        }
    }

    return 'success';
}

/**
 * The domain of an account just created, on a server that did not take it
 * with the creation. Null when the account has it, or why not.
 *
 * Only a server before elpan-panel 1.1.190 needs this call. A newer one
 * that does not serve it, as a provider's API does not (adding a domain to
 * an existing account is the operator's), refuses it with 403 or 404 (405
 * from a proxy): that server took the domain on creation if it could, so
 * the account is read back and the domain looked for on it.
 *
 * @param array<string, mixed> $params
 */
function elpan_addDomainAfterCreate(array $params, string $username, string $domain): ?string
{
    $path = 'accounts/' . rawurlencode($username);

    try {
        elpan_request($params, 'CreateAccount', 'POST', $path . '/domains', ['domain' => $domain]);

        return null;
    } catch (ApiError $e) {
        if (!in_array($e->status, [403, 404, 405], true)) {
            return $e->describe();
        }

        $refusal = $e;
    }

    try {
        $account = elpan_request($params, 'CreateAccount', 'GET', $path);
    } catch (ApiError $e) {
        return $refusal->describe();
    }

    $domains = is_array($account['domains'] ?? null) ? $account['domains'] : [];

    return in_array($domain, $domains, true) ? null : $refusal->describe();
}

/**
 * @param array<string, mixed> $params
 */
function elpan_SuspendAccount(array $params): string
{
    if (elpan_isReseller($params)) {
        return elpan_resellerSuspend($params);
    }

    return elpan_run($params, 'SuspendAccount', 'POST', 'suspension');
}

/**
 * @param array<string, mixed> $params
 */
function elpan_UnsuspendAccount(array $params): string
{
    if (elpan_isReseller($params)) {
        return elpan_resellerUnsuspend($params);
    }

    return elpan_run($params, 'UnsuspendAccount', 'DELETE', 'suspension');
}

/**
 * Terminates the account: it is disabled and marked for deletion, and the
 * server deletes it when its grace period has passed (or an administrator
 * does, if the server's purges are not automatic). Restore takes it back
 * until then.
 *
 * @param array<string, mixed> $params
 */
function elpan_TerminateAccount(array $params): string
{
    if (elpan_isReseller($params)) {
        return elpan_resellerTerminate($params);
    }

    return elpan_run($params, 'TerminateAccount', 'POST', 'termination');
}

/**
 * @param array<string, mixed> $params
 */
function elpan_ChangePassword(array $params): string
{
    if (elpan_isReseller($params)) {
        return elpan_resellerChangePassword($params);
    }

    return elpan_run($params, 'ChangePassword', 'PATCH', '', ['password' => elpan_param($params, 'password')]);
}

/**
 * Sends the product's limits, or its plan when it names one. A blank
 * setting is not sent, so the account keeps what it has for it; a product
 * without a plan takes the account off the plan it followed only if a
 * limit it sends changes.
 *
 * @param array<string, mixed> $params
 */
function elpan_ChangePackage(array $params): string
{
    if (($settings = ProductSettings::fromParams($params))->isReseller()) {
        return elpan_resellerChangePackage($params, $settings);
    }

    try {
        $limits = $settings->accountLimits();
    } catch (SettingError $e) {
        return $e->getMessage();
    }

    return elpan_run($params, 'ChangePackage', 'PATCH', '', $limits);
}

/**
 * @return array<string, string>
 */
function elpan_AdminCustomButtonArray(): array
{
    return [
        'Send setup link' => 'SendSetupLink',
        'Restore terminated account' => 'RestoreAccount',
        'Grant AI Site Builder top-ups' => BuilderTopUp::FUNCTION,
    ];
}

/**
 * Issues a new setup link and sends it by the setup email. The account's
 * password stops working and its sessions end.
 *
 * @param array<string, mixed> $params
 */
function elpan_SendSetupLink(array $params): string
{
    $template = ProductSettings::fromParams($params)->setupEmail();

    if ($template === '' || !elpan_templateExists($template)) {
        return sprintf('There is no product email template "%s" for the setup link: create it (the module\'s README.md, "The setup email") or name another in the product\'s "Setup email" setting.', $template);
    }

    if (elpan_isReseller($params)) {
        return elpan_resellerSendSetupLink($params, $template);
    }

    $username = elpan_param($params, 'username');

    try {
        $link = elpan_request($params, 'SendSetupLink', 'POST', 'accounts/' . rawurlencode($username) . '/setup-links', ['reason' => 'credential_reset']);
    } catch (ApiError $e) {
        return $e->describe();
    }

    return elpan_sendSetupEmail($params, $template, $username, $link) ?? 'success';
}

/**
 * Takes a terminated account back before it is deleted. It comes back
 * suspended: set the service Suspended, then Unsuspend it.
 *
 * @param array<string, mixed> $params
 */
function elpan_RestoreAccount(array $params): string
{
    if (elpan_isReseller($params)) {
        return 'A terminated provider cannot be restored: its name is never given again. Create a new service for a new provider.';
    }

    return elpan_run($params, 'RestoreAccount', 'DELETE', 'termination');
}

/**
 * A WHMCS administrator is signed in as the account (an impersonation, which
 * the account's records show as one); the holder is sent to the account
 * panel's sign-in page, since a sign-in of their own is theirs to make.
 *
 * @param array<string, mixed> $params
 *
 * @return array{success: bool, redirectTo?: string, errorMsg?: string}
 */
function elpan_ServiceSingleSignOn(array $params): array
{
    if (elpan_isReseller($params)) {
        return elpan_resellerSingleSignOn($params);
    }

    try {
        if (elpan_isAdmin()) {
            $reply = elpan_request($params, 'ServiceSingleSignOn', 'POST', 'accounts/' . rawurlencode(elpan_param($params, 'username')) . '/impersonations');
            $url = $reply['url'] ?? null;
        } else {
            $reply = elpan_request($params, 'ServiceSingleSignOn', 'GET', 'server');
            $url = $reply['controlUrl'] ?? null;
        }
    } catch (ApiError $e) {
        return ['success' => false, 'errorMsg' => $e->describe()];
    }

    if (!is_string($url) || $url === '') {
        return ['success' => false, 'errorMsg' => 'The server answered no URL to sign in at.'];
    }

    return ['success' => true, 'redirectTo' => $url];
}

/**
 * The daily usage import: each active or suspended service on this server
 * gets its account's storage use and limit, in MB (0 is no limit), and its
 * bandwidth of the calendar month (UTC) and its monthly limit; a Reseller
 * product's service, its accounts' storage use and bandwidth together, and
 * its allowance of both.
 *
 * @param array<string, mixed> $params
 */
function elpan_UsageUpdate(array $params): string
{
    $services = Capsule::table('tblhosting')
        ->where('server', (int) elpan_param($params, 'serverid'))
        ->whereIn('domainstatus', ['Active', 'Suspended'])
        ->where('username', '!=', '')
        ->get(['id', 'username', 'packageid']);

    $errors = [];
    $resellerProducts = [];

    foreach ($services as $service) {
        $row = get_object_vars($service);
        $username = elpan_string($row['username'] ?? null);
        $product = (int) elpan_string($row['packageid'] ?? null);

        if ($resellerProducts[$product] ??= elpan_productIsReseller($product)) {
            try {
                $figures = elpan_resellerUsage($params, $username);
            } catch (ApiError $e) {
                $errors[] = $username . ': ' . $e->describe();

                continue;
            }

            if (is_array($figures)) {
                Capsule::table('tblhosting')
                    ->where('id', (int) elpan_string($row['id'] ?? null))
                    ->update($figures + ['lastupdate' => Capsule::raw('now()')]);
            }

            continue;
        }

        try {
            $account = elpan_request($params, 'UsageUpdate', 'GET', 'accounts/' . rawurlencode($username));
        } catch (ApiError $e) {
            if ($e->status !== 404) {
                $errors[] = $username . ': ' . $e->describe();
            }

            continue;
        }

        $usage = is_array($account['usage'] ?? null) ? $account['usage'] : [];
        $used = $usage['storageBytes'] ?? null;
        $limit = $usage['storageLimitBytes'] ?? null;

        if (!is_int($used)) {
            continue;
        }

        Capsule::table('tblhosting')
            ->where('id', (int) elpan_string(get_object_vars($service)['id'] ?? null))
            ->update([
                'diskusage' => intdiv($used, 1048576),
                'disklimit' => is_int($limit) ? intdiv($limit, 1048576) : 0,
                'lastupdate' => Capsule::raw('now()'),
            ] + elpan_bandwidthUsage($usage) + elpan_bandwidthLimit($usage['bandwidth'] ?? null, 'limit'));
    }

    return $errors === [] ? 'success' : implode('; ', $errors);
}

/**
 * The month's bandwidth of a `usage`, in MB, as WHMCS keeps it: incoming,
 * outgoing or both, as the server is set. Nothing from a panel that does not
 * count it.
 *
 * @param array<array-key, mixed> $usage
 *
 * @return array{bwusage?: int}
 */
function elpan_bandwidthUsage(array $usage): array
{
    $bytes = is_array($usage['bandwidth'] ?? null) ? $usage['bandwidth']['bytes'] ?? null : null;

    return is_int($bytes) ? ['bwusage' => intdiv($bytes, 1048576)] : [];
}

/**
 * The Server Sync Tool's list: every account on the server that is not
 * being deleted, with its first domain and its first shared address.
 * Elpan has no product names and no contact address, so those are blank.
 *
 * @param array<string, mixed> $params
 *
 * @return array{success: bool, error?: string, accounts?: list<array<string, string>>}
 */
function elpan_ListAccounts(array $params): array
{
    $accounts = [];
    $offset = 0;

    try {
        do {
            $page = elpan_request($params, 'ListAccounts', 'GET', 'accounts?limit=1000&offset=' . $offset);
            $rows = is_array($page['accounts'] ?? null) ? $page['accounts'] : [];

            foreach ($rows as $row) {
                $username = is_array($row) ? elpan_string($row['username'] ?? null) : '';
                $status = is_array($row) ? elpan_string($row['status'] ?? null) : '';

                if ($username === '' || !in_array($status, ['active', 'suspended'], true)) {
                    continue;
                }

                $account = elpan_request($params, 'ListAccounts', 'GET', 'accounts/' . rawurlencode($username));
                $domains = is_array($account['domains'] ?? null) ? $account['domains'] : [];
                $addresses = is_array($account['ipAddresses'] ?? null) ? $account['ipAddresses'] : [];

                $accounts[] = [
                    'email' => '',
                    'username' => $username,
                    'domain' => elpan_string($domains[0] ?? null),
                    'uniqueIdentifier' => $username,
                    'product' => '',
                    'primaryip' => elpan_string($addresses[0] ?? null),
                    'created' => date('Y-m-d H:i:s'),
                    'status' => $status === 'suspended' ? 'Suspended' : 'Active',
                ];
            }

            $next = $page['next'] ?? null;
            $offset = is_int($next) ? $next : -1;
        } while ($offset > 0);
    } catch (ApiError $e) {
        return ['success' => false, 'error' => $e->describe()];
    }

    return ['success' => true, 'accounts' => $accounts];
}

/**
 * One account operation: `$action` is under `accounts/<username>/`, or the
 * account itself when empty.
 *
 * @param array<string, mixed>          $params
 * @param 'GET'|'POST'|'PUT'|'PATCH'|'DELETE' $method
 * @param array<string, mixed>|null     $body
 */
function elpan_run(array $params, string $function, string $method, string $action, ?array $body = null): string
{
    $username = elpan_param($params, 'username');

    if ($username === '') {
        return 'The service has no username: it names the Elpan account.';
    }

    $path = 'accounts/' . rawurlencode($username) . ($action === '' ? '' : '/' . $action);

    try {
        elpan_request($params, $function, $method, $path, $body);
    } catch (ApiError $e) {
        return $e->describe();
    }

    return 'success';
}

/**
 * A request to the server, logged to the module log with the key, the
 * password and the setup link masked.
 *
 * @param array<string, mixed>          $params
 * @param 'GET'|'POST'|'PUT'|'PATCH'|'DELETE' $method
 * @param array<string, mixed>|null     $body
 *
 * @return array<string, mixed>
 *
 * @throws ApiError
 */
function elpan_request(array $params, string $function, string $method, string $path, ?array $body = null): array
{
    $masked = [elpan_param($params, 'serveraccesshash'), elpan_param($params, 'password')];
    $request = $method . ' ' . $path . ($body === null ? '' : ' ' . json_encode(array_diff_key($body, ['password' => true])));

    try {
        $reply = ApiClient::fromParams($params)->request($method, $path, $body);
    } catch (ApiError $e) {
        elpan_log($function, $request, $e->describe(), $masked);

        throw $e;
    }

    $logged = $reply;

    if (isset($logged['setupLink'])) {
        $logged['setupLink'] = '(masked)';
    }

    foreach (['url', 'claimUrl', 'pin', 'password'] as $secret) {
        if (isset($logged[$secret])) {
            $logged[$secret] = '(masked)';
        }
    }

    elpan_log($function, $request, (string) json_encode($logged), $masked);

    return $reply;
}

/**
 * @param list<string> $masked
 */
function elpan_log(string $function, string $request, string $response, array $masked): void
{
    if (function_exists('logModuleCall')) {
        logModuleCall('elpan', $function, $request, $response, '', array_values(array_filter($masked, static fn (string $s): bool => $s !== '')));
    }
}

/**
 * Sends the setup email with the link in its merge fields. Null when sent,
 * or why not.
 *
 * @param array<string, mixed> $params
 */
function elpan_sendSetupEmail(array $params, string $template, string $username, mixed $link): ?string
{
    if (!is_array($link) || !is_string($link['url'] ?? null)) {
        return 'the server answered no setup link.';
    }

    $vars = [
        'elpan_username' => $username,
        'elpan_setup_url' => $link['url'],
        'elpan_setup_claim_url' => elpan_string($link['claimUrl'] ?? null),
        'elpan_setup_pin' => elpan_string($link['pin'] ?? null),
        'elpan_setup_expires' => elpan_string($link['expiresAt'] ?? null),
    ];

    $result = localAPI('SendEmail', [
        'messagename' => $template,
        'id' => (int) elpan_param($params, 'serviceid'),
        'customvars' => base64_encode(serialize($vars)),
    ]);

    if (($result['result'] ?? null) === 'success') {
        return null;
    }

    return sprintf('the setup email "%s" was not sent: %s', $template, is_string($result['message'] ?? null) ? $result['message'] : 'no reason given');
}

function elpan_templateExists(string $template): bool
{
    return Capsule::table('tblemailtemplates')
        ->where('type', 'product')
        ->where('name', $template)
        ->exists();
}

/**
 * The service's username when Elpan takes it (a lowercase letter, then up
 * to 15 lowercase letters and digits); otherwise one made of the service
 * id. Elpan never reuses a username, so a taken one is refused, not reused.
 *
 * @param array<string, mixed> $params
 */
function elpan_username(array $params): string
{
    $username = strtolower(trim(elpan_param($params, 'username')));

    if (preg_match('/^[a-z][a-z0-9]{0,15}$/', $username) === 1) {
        return $username;
    }

    $made = 'u' . elpan_param($params, 'serviceid');

    while (strlen($made) < 11) {
        $made .= 'abcdefghijklmnopqrstuvwxyz'[random_int(0, 25)];
    }

    return substr($made, 0, 16);
}

/**
 * Whether the service's product is a Reseller product.
 *
 * @param array<string, mixed> $params
 */
function elpan_isReseller(array $params): bool
{
    return ProductSettings::fromParams($params)->isReseller();
}

/**
 * Whether a WHMCS administrator is signed in to this request.
 */
function elpan_isAdmin(): bool
{
    $id = class_exists('WHMCS\Session') ? WHMCS\Session::get('adminid') : null;

    if ($id === null || $id === '') {
        $id = $_SESSION['adminid'] ?? null;
    }

    return is_numeric($id) && (int) $id > 0;
}

/**
 * @param array<string, mixed> $params
 */
function elpan_param(array $params, string $key): string
{
    return elpan_string($params[$key] ?? null);
}

/**
 * A scalar as a string; anything else is empty.
 */
function elpan_string(mixed $value): string
{
    return is_scalar($value) ? (string) $value : '';
}

/**
 * The monthly bandwidth limit, in MB, beside the month's use: the least of
 * the limit's parts of one month (`fixed:100G/P1M`, or `100G/P1M` for any
 * month), and 0, no limit, for one that has none, such as a limit of a day.
 * Nothing from a panel without bandwidth limits: WHMCS keeps what it has.
 *
 * @param mixed  $figures what the server answers
 * @param string $key     the limit's name in it, in RateLimiter notation
 *
 * @return array{bwlimit?: int}
 */
function elpan_bandwidthLimit(mixed $figures, string $key): array
{
    if (!is_array($figures) || !array_key_exists($key, $figures)) {
        return [];
    }

    $monthly = [];

    foreach (explode(',', elpan_string($figures[$key])) as $part) {
        // A month whichever day it starts on: `anchored:100G/P1M/15th (Asia/Jakarta)`.
        if (preg_match('~^(?:(?:(?:fixed|sliding):)?(?=[^/]+/P1M$)|anchored:)(\d+(?:\.\d+)?)([KMGT]i?)?/P1M(?:[/\s].*)?$~D', trim($part), $m) !== 1) {
            continue;
        }

        $suffix = $m[2] ?? '';
        $power = $suffix === '' ? 0 : (int) strpos('KMGT', $suffix[0]) + 1;
        $monthly[] = (float) $m[1] * (strlen($suffix) === 2 ? 1024 : 1000) ** $power;
    }

    return ['bwlimit' => $monthly === [] ? 0 : (int) (min($monthly) / 1048576)];
}
