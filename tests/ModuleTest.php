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

use Elpan\Whmcs\ProductSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * The module's functions as WHMCS calls them, against the fake server.
 */
final class ModuleTest extends TestCase
{
    private const TOKEN = 'espat_0192_secret';

    private const SETUP_LINK = [
        'url' => 'https://control.server.test/setup/abc',
        'claimUrl' => 'https://control.server.test/setup',
        'pin' => '4821 9037',
        'reason' => 'new_user',
        'expiresAt' => '2026-12-11T00:00:00+00:00',
    ];

    protected function setUp(): void
    {
        FakeApi::reset();
        WhmcsFake::reset();
        Capsule::$tables['tblhosting'] = [(object) ['id' => 42, 'server' => 7, 'username' => '', 'domainstatus' => 'Pending']];
        Capsule::$tables['tblemailtemplates'] = [(object) ['type' => 'product', 'name' => ProductSettings::DEFAULT_SETUP_EMAIL]];
    }

    public function testTheSettingsKeepTheirPositions(): void
    {
        // Existing products hold their values by position: never reorder.
        self::assertSame(
            [
                'storageLimit', 'processLimit', 'memoryLimit', 'cpuQuota', 'ioWeight', 'persistentServices', 'aiRateLimit', 'dnsZoneLimit', 'mailingListLimit', 'webhookEndpointLimit', 'ipAddressGroup', 'credentialHandoff', 'setupEmail',
                'productType', 'resellerAccounts', 'resellerStorage', 'resellerDomains', 'resellerMailboxes', 'resellerOverselling', 'resellerSwitchesOff',
                'plan',
                'builderAllowance', 'builderStartingCreditTokens', 'builderTopUpDays',
            ],
            array_keys(elpan_ConfigOptions()),
        );
        self::assertSame(14, ProductSettings::position('productType'));
        self::assertSame(24, ProductSettings::position('builderTopUpDays'));
    }

    public function testTheSettingsFitWhmcs(): void
    {
        // A product holds 24 module settings (configoption1 … 24).
        self::assertLessThanOrEqual(24, \count(elpan_ConfigOptions()));
    }

    public function testAConfigurableOptionSetsALimitAndACustomFieldOverridesIt(): void
    {
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        self::assertSame('success', elpan_ChangePackage(self::params([
            'username' => 'shop',
            'configoption1' => '10Gi',
            'configoption3' => '1Gi',
            'configoptions' => ['storageLimit' => '20Gi', 'memoryLimit' => '4Gi', 'credentialHandoff' => 'Setup link'],
            'customfields' => ['override_memoryLimit' => '8Gi'],
        ])));
        self::assertSame('20Gi', FakeApi::body(0)['storageLimit']);
        self::assertSame('8Gi', FakeApi::body(0)['memoryLimit']);
    }

    public function testCreateSendsTheLimitsAndTheDomainAndMailsTheSetupLink(): void
    {
        FakeApi::route('POST', 'accounts', 201, ['username' => 'shop', 'domain' => 'shop.example', 'setupLink' => self::SETUP_LINK]);

        $result = elpan_CreateAccount(self::params([
            'username' => 'shop',
            'domain' => ' Shop.Example ',
            'configoption1' => 'unlimited',
            'configoption2' => '',
            'configoption6' => 'on',
            'configoption7' => 'none',
            'configoption8' => '3',
            'configoption11' => '0193a7c4-0000-7000-8000-000000000001',
            'configoption12' => 'Setup link',
        ]));

        self::assertSame('success', $result);

        $requests = FakeApi::requests();
        self::assertCount(1, $requests);
        self::assertSame('POST', $requests[0]['method']);
        self::assertSame('/api/v1/accounts', $requests[0]['path']);
        self::assertSame('Bearer ' . self::TOKEN, $requests[0]['authorization']);
        self::assertSame('application/json', $requests[0]['contentType']);
        self::assertSame([
            'username' => 'shop',
            'storageLimit' => '',
            'memoryLimit' => '1Gi',
            'cpuQuota' => 100,
            'ioWeight' => 100,
            'persistentServices' => true,
            'aiRateLimit' => '',
            'dnsZoneLimit' => 3,
            'ipAddressGroup' => '0193a7c4-0000-7000-8000-000000000001',
            'domain' => 'shop.example',
        ], FakeApi::body(0));

        self::assertCount(1, WhmcsFake::$apiCalls);
        [$command, $data] = WhmcsFake::$apiCalls[0];
        self::assertSame('SendEmail', $command);
        self::assertSame(ProductSettings::DEFAULT_SETUP_EMAIL, $data['messagename']);
        self::assertSame(42, $data['id']);
        self::assertSame([
            'elpan_username' => 'shop',
            'elpan_setup_url' => self::SETUP_LINK['url'],
            'elpan_setup_claim_url' => self::SETUP_LINK['claimUrl'],
            'elpan_setup_pin' => self::SETUP_LINK['pin'],
            'elpan_setup_expires' => self::SETUP_LINK['expiresAt'],
        ], unserialize(base64_decode($data['customvars'])));
    }

    public function testTheModuleLogMasksTheKeyAndTheSetupLink(): void
    {
        FakeApi::route('POST', 'accounts', 201, ['username' => 'shop', 'domain' => null, 'setupLink' => self::SETUP_LINK]);

        elpan_CreateAccount(self::params(['username' => 'shop', 'configoption12' => 'Setup link']));

        [, $action, $request, $response, , $replace] = WhmcsFake::$log[0];
        self::assertSame('CreateAccount', $action);
        self::assertStringNotContainsString('4821', $response);
        self::assertStringNotContainsString('password', $request);
        self::assertContains(self::TOKEN, $replace);
        self::assertContains('Whmcs-Pass1', $replace);
    }

    public function testCreateRefusesBeforeAnythingWithoutTheSetupEmail(): void
    {
        Capsule::$tables['tblemailtemplates'] = [];

        $result = elpan_CreateAccount(self::params(['username' => 'shop', 'configoption12' => 'Setup link']));

        self::assertStringContainsString('no product email template "Elpan Account Setup"', $result);
        self::assertSame([], FakeApi::requests());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function passwordHandOffs(): iterable
    {
        yield 'the default' => ['Password'];
        yield 'a product saved before the setting' => [''];
    }

    #[DataProvider('passwordHandOffs')]
    public function testCreateGivesTheAccountTheServicePassword(string $handOff): void
    {
        Capsule::$tables['tblemailtemplates'] = [];
        FakeApi::route('POST', 'accounts', 201, ['username' => 'shop', 'domain' => null, 'setupLink' => self::SETUP_LINK]);
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        $result = elpan_CreateAccount(self::params(['username' => 'shop', 'configoption12' => $handOff]));

        self::assertSame('success', $result);
        self::assertSame('PATCH', FakeApi::requests()[1]['method']);
        self::assertSame(['password' => 'Whmcs-Pass1'], FakeApi::body(1));
        self::assertSame([], WhmcsFake::$apiCalls);
    }

    public function testCreateWithoutAPasswordToGiveAsksNothing(): void
    {
        self::assertSame(
            'The service has no password to give the account: set one on the service, or hand off a setup link.',
            elpan_CreateAccount(self::params(['username' => 'shop', 'password' => ''])),
        );
        self::assertSame([], FakeApi::requests());
    }

    public function testCreateSaysWhatToDoWhenTheAccountExistsButTheHandOffFailed(): void
    {
        FakeApi::route('POST', 'accounts', 201, ['username' => 'shop', 'domain' => null, 'setupLink' => self::SETUP_LINK]);
        WhmcsFake::$apiResult = ['result' => 'error', 'message' => 'Email Template not found'];

        $result = elpan_CreateAccount(self::params(['username' => 'shop', 'configoption12' => 'Setup link']));

        self::assertStringStartsWith('Account shop was created, but the setup email', $result);
        self::assertStringContainsString('do not run Create again', $result);
    }

    public function testCreateAddsTheDomainWhenTheServerIgnoredIt(): void
    {
        // Before elpan-panel 1.1.190 the server took no `domain` on creation.
        FakeApi::route('POST', 'accounts', 201, ['username' => 'shop', 'setupLink' => self::SETUP_LINK]);
        FakeApi::route('POST', 'accounts/shop/domains', 201, ['domain' => 'shop.example']);

        self::assertSame('success', elpan_CreateAccount(self::params(['username' => 'shop', 'domain' => 'shop.example', 'configoption12' => 'Setup link'])));
        self::assertSame('/api/v1/accounts/shop/domains', FakeApi::requests()[1]['path']);
        self::assertSame(['domain' => 'shop.example'], FakeApi::body(1));
    }

    public function testCreateSaysWhenTheDomainCouldNotBeAdded(): void
    {
        FakeApi::route('POST', 'accounts', 201, ['username' => 'shop', 'setupLink' => self::SETUP_LINK]);
        FakeApi::route('POST', 'accounts/shop/domains', 409, ['error' => 'The hostname shop.example is in use.']);

        self::assertSame(
            'Account shop was created, but its domain shop.example could not be added: Elpan answered 409: The hostname shop.example is in use. It exists: do not run Create again. Fix the cause, then add the domain on the server, and set the service Active.',
            elpan_CreateAccount(self::params(['username' => 'shop', 'domain' => 'shop.example', 'configoption12' => 'Setup link'])),
        );
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function domainCallsNotServed(): iterable
    {
        yield 'not served (404)' => [404];
        yield 'refused to a reseller key (403)' => [403];
    }

    #[DataProvider('domainCallsNotServed')]
    public function testCreateOnAServerThatDoesNotServeTheDomainCallReadsTheAccountBack(int $status): void
    {
        // A provider's API serves no POST …/domains; a server that answers
        // so is newer than domain-on-create, and took the domain itself.
        FakeApi::route('POST', 'accounts', 201, ['username' => 'shop', 'setupLink' => self::SETUP_LINK]);
        FakeApi::route('POST', 'accounts/shop/domains', $status, ['error' => 'Not here.']);
        FakeApi::route('GET', 'accounts/shop', 200, ['username' => 'shop', 'domains' => ['shop.example']]);

        self::assertSame('success', elpan_CreateAccount(self::params(['username' => 'shop', 'domain' => 'shop.example', 'configoption12' => 'Setup link'])));
        self::assertSame(['POST /api/v1/accounts', 'POST /api/v1/accounts/shop/domains', 'GET /api/v1/accounts/shop'], array_map(static fn (array $r): string => $r['method'] . ' ' . $r['path'], FakeApi::requests()));
    }

    public function testCreateSaysSoWhenTheAccountReadBackHasNoDomain(): void
    {
        FakeApi::route('POST', 'accounts', 201, ['username' => 'shop', 'setupLink' => self::SETUP_LINK]);
        FakeApi::route('POST', 'accounts/shop/domains', 404, ['error' => 'No route found.']);
        FakeApi::route('GET', 'accounts/shop', 200, ['username' => 'shop', 'domains' => []]);

        self::assertStringStartsWith(
            'Account shop was created, but its domain shop.example could not be added: Elpan answered 404: No route found.',
            elpan_CreateAccount(self::params(['username' => 'shop', 'domain' => 'shop.example', 'configoption12' => 'Setup link'])),
        );
    }

    public function testCreateWithTheDomainAnsweredMakesNoSecondCall(): void
    {
        FakeApi::route('POST', 'accounts', 201, ['username' => 'shop', 'domain' => 'shop.example', 'setupLink' => self::SETUP_LINK]);

        self::assertSame('success', elpan_CreateAccount(self::params(['username' => 'shop', 'domain' => 'shop.example', 'configoption12' => 'Setup link'])));
        self::assertCount(1, FakeApi::requests());
    }

    public function testCreatePassesTheServersRefusalOn(): void
    {
        FakeApi::route('POST', 'accounts', 409, ['error' => 'The username shop belonged to a deleted account; usernames are never reused.']);

        $result = elpan_CreateAccount(self::params(['username' => 'shop']));

        self::assertSame('Elpan answered 409: The username shop belonged to a deleted account; usernames are never reused.', $result);
        self::assertSame([], WhmcsFake::$apiCalls);
    }

    public function testCreateMakesAUsernameWhenTheServicesIsNotOneAndRecordsIt(): void
    {
        FakeApi::route('POST', 'accounts', 201, ['username' => 'x', 'domain' => null, 'setupLink' => self::SETUP_LINK]);

        self::assertSame('success', elpan_CreateAccount(self::params(['username' => '1shop_example', 'configoption12' => 'Setup link'])));

        $username = FakeApi::body(0)['username'];
        self::assertIsString($username);
        self::assertMatchesRegularExpression('/^u42[a-z]{8}$/', $username);
        self::assertSame($username, Capsule::$tables['tblhosting'][0]->username);
    }

    public function testAnInvalidSettingStopsBeforeTheServerIsAsked(): void
    {
        $result = elpan_CreateAccount(self::params(['username' => 'shop', 'configoption4' => '-1']));

        self::assertSame('CPU quota is -1, but it has no "unlimited": give a number, or leave it blank for the server\'s default.', $result);
        self::assertSame([], FakeApi::requests());
    }

    public function testChangePackageSendsOnlyTheSettingsGivenAndTheOverrides(): void
    {
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        $result = elpan_ChangePackage(self::params([
            'username' => 'shop',
            'configoption1' => '20Gi',
            'configoption2' => '',
            'configoption3' => '',
            'configoption4' => '',
            'configoption5' => '',
            'configoption9' => '-1',
            'customfields' => ['override_storageLimit' => '50Gi', 'override_memoryLimit' => ''],
        ]));

        self::assertSame('success', $result);
        self::assertSame(['storageLimit' => '50Gi', 'persistentServices' => false, 'mailingListLimit' => ''], FakeApi::body(0));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string}>
     */
    public static function languages(): iterable
    {
        yield 'none: the provider\'s' => [[], null];
        yield 'the customer\'s choice' => [['configoptions' => ['locale' => 'id_ID']], 'id_ID'];
        yield 'the service\'s field wins' => [['configoptions' => ['locale' => 'id_ID'], 'customfields' => ['override_locale' => 'ms_MY']], 'ms_MY'];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('languages')]
    public function testCreateSendsTheLanguageTheServiceNames(array $params, ?string $locale): void
    {
        FakeApi::route('POST', 'accounts', 201, ['username' => 'shop', 'domain' => null, 'setupLink' => null]);
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        self::assertSame('success', elpan_CreateAccount(self::params(['username' => 'shop', 'password' => 'Secret-Horse-7', ...$params])));
        self::assertSame($locale, FakeApi::body(0)['locale'] ?? null);
    }

    public function testTheAppServerLimitsComeFromAFieldOrAnOption(): void
    {
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        self::assertSame('success', elpan_ChangePackage(self::params([
            'username' => 'shop',
            'customfields' => ['override_appServerLimit' => '3'],
            'configoptions' => ['appServerLimit' => '1', 'appIdleMinutes' => '30'],
        ])));
        self::assertSame(3, FakeApi::body(0)['appServerLimit']);
        self::assertSame(30, FakeApi::body(0)['appIdleMinutes']);

        self::assertSame('success', elpan_ChangePackage(self::params(['username' => 'shop', 'customfields' => ['override_appServerLimit' => 'unlimited']])));
        self::assertSame('', FakeApi::body(1)['appServerLimit']);
        self::assertArrayNotHasKey('appIdleMinutes', FakeApi::body(1));

        $result = elpan_ChangePackage(self::params(['username' => 'shop', 'customfields' => ['override_appIdleMinutes' => '-1']]));
        self::assertStringContainsString('appIdleMinutes', $result);
        self::assertCount(2, FakeApi::requests());
    }

    public function testTheBandwidthLimitComesFromAFieldOrAnOption(): void
    {
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        self::assertSame('success', elpan_ChangePackage(self::params([
            'username' => 'shop',
            'customfields' => ['override_bandwidthLimit' => 'anchored:100G/P1M'],
            'configoptions' => ['bandwidthLimit' => 'anchored:10G/P1M', 'bandwidthAction' => 'Notify'],
        ])));
        self::assertSame('anchored:100G/P1M', FakeApi::body(0)['bandwidthLimit']);
        self::assertSame('notify', FakeApi::body(0)['bandwidthAction']);

        self::assertSame('success', elpan_ChangePackage(self::params(['username' => 'shop', 'customfields' => ['override_bandwidthLimit' => 'unlimited']])));
        self::assertSame('', FakeApi::body(1)['bandwidthLimit']);
        self::assertArrayNotHasKey('bandwidthAction', FakeApi::body(1));

        $anchored = 'anchored:100G/P1M/15th 06:00 (Asia/Jakarta)';
        self::assertSame('success', elpan_ChangePackage(self::params(['username' => 'shop', 'customfields' => ['override_bandwidthLimit' => $anchored]])));
        self::assertSame($anchored, FakeApi::body(2)['bandwidthLimit']);

        foreach ([['override_bandwidthLimit' => '100G'], ['override_bandwidthAction' => 'stop']] as $fields) {
            $result = elpan_ChangePackage(self::params(['username' => 'shop', 'customfields' => $fields]));
            self::assertStringContainsString(substr((string) key($fields), 9), $result);
        }

        self::assertCount(3, FakeApi::requests());
    }

    #[DataProvider('bandwidthLimits')]
    public function testUsageUpdateRecordsTheMonthlyBandwidthLimit(?string $limit, int $megabytes): void
    {
        Capsule::$tables['tblhosting'] = [(object) ['id' => 1, 'server' => 7, 'username' => 'shop', 'domainstatus' => 'Active']];
        FakeApi::route('GET', 'accounts/shop', 200, ['username' => 'shop', 'usage' => ['storageBytes' => 0, 'storageLimitBytes' => null, 'bandwidth' => ['bytes' => 5 * 1048576, 'limit' => $limit]]]);

        self::assertSame('success', elpan_UsageUpdate(self::params(['serverid' => 7])));

        self::assertSame(5, Capsule::$tables['tblhosting'][0]->bwusage);
        self::assertSame($megabytes, Capsule::$tables['tblhosting'][0]->bwlimit);
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function bandwidthLimits(): iterable
    {
        yield 'none' => [null, 0];
        yield 'a calendar month, in GB' => ['anchored:100G/P1M', 95367];
        yield 'any month, in GiB' => ['100Gi/P1M', 102400];
        yield 'a fraction' => ['anchored:1.5Gi/P1M', 1536];
        yield 'bytes' => ['fixed:10485760/P1M', 10];
        yield 'the least of its monthly parts' => ['anchored:1Gi/P1D,anchored:20Gi/P1M,10Gi/P1M', 10240];
        yield 'a day is no month' => ['anchored:1Gi/P1D', 0];
        yield 'nor is a bucket' => ['1G/P1M/30G', 0];
        yield 'nor is a named bucket' => ['bucket:1G/P1M/30G', 0];
        yield 'any month, named' => ['sliding:100Gi/P1M', 102400];
        yield 'a month from the 15th' => ['anchored:100Gi/P1M/15th', 102400];
        yield 'a month in a time zone' => ['anchored:100Gi/P1M (Asia/Jakarta)', 102400];
        yield 'a month from the 15th, in a time zone' => ['anchored:100Gi/P1M/15th 06:00 (Asia/Jakarta)', 102400];
        yield 'three months are no month' => ['anchored:1Gi/P3M', 0];
    }

    public function testCreateOnAPlanSendsThePlanAndNoLimits(): void
    {
        FakeApi::route('POST', 'accounts', 201, ['username' => 'shop', 'domain' => null, 'setupLink' => null]);
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        $result = elpan_CreateAccount(self::params([
            'username' => 'shop',
            'password' => 'Secret-Horse-7',
            'configoption1' => '10Gi',
            'configoption6' => 'on',
            'configoption11' => '0193a7c4-0000-7000-8000-000000000001',
            'configoption' . ProductSettings::position('plan') => 'Basic',
        ]));

        self::assertSame('success', $result);
        self::assertSame([
            'username' => 'shop',
            'plan' => 'Basic',
            'ipAddressGroup' => '0193a7c4-0000-7000-8000-000000000001',
        ], FakeApi::body(0));
    }

    public function testChangePackageSendsThePlanTheCustomerChose(): void
    {
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        self::assertSame('success', elpan_ChangePackage(self::params([
            'username' => 'shop',
            'configoption1' => '20Gi',
            'configoption' . ProductSettings::position('plan') => 'Basic',
            'configoptions' => ['plan' => 'Business 20'],
        ])));
        self::assertSame(['plan' => 'Business 20'], FakeApi::body(0));

        // A product with no plan sends its limits.
        self::assertSame('success', elpan_ChangePackage(self::params(['username' => 'shop', 'configoption1' => '20Gi'])));
        self::assertSame(['storageLimit' => '20Gi', 'persistentServices' => false], array_intersect_key(FakeApi::body(1), ['storageLimit' => 1, 'persistentServices' => 1, 'plan' => 1]));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function accountActions(): iterable
    {
        yield 'suspend' => ['elpan_SuspendAccount', 'POST', '/api/v1/accounts/shop/suspension'];
        yield 'unsuspend' => ['elpan_UnsuspendAccount', 'DELETE', '/api/v1/accounts/shop/suspension'];
        yield 'terminate' => ['elpan_TerminateAccount', 'POST', '/api/v1/accounts/shop/termination'];
        yield 'restore' => ['elpan_RestoreAccount', 'DELETE', '/api/v1/accounts/shop/termination'];
        yield 'password' => ['elpan_ChangePassword', 'PATCH', '/api/v1/accounts/shop'];
    }

    #[DataProvider('accountActions')]
    public function testAccountActions(string $function, string $method, string $path): void
    {
        FakeApi::route($method, substr($path, \strlen('/api/v1/')), 200, ['username' => 'shop', 'status' => 'active']);

        self::assertSame('success', $function(self::params(['username' => 'shop'])));
        self::assertSame($method, FakeApi::requests()[0]['method']);
        self::assertSame($path, FakeApi::requests()[0]['path']);
    }

    public function testAnActionWithoutAUsernameAsksNothing(): void
    {
        self::assertSame('The service has no username: it names the Elpan account.', elpan_SuspendAccount(self::params()));
        self::assertSame([], FakeApi::requests());
    }

    public function testAProblemDocumentGivesItsDetail(): void
    {
        FakeApi::route('POST', 'accounts/shop/suspension', 401, ['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'detail' => 'Invalid API key.'], 'application/problem+json');

        self::assertSame('Elpan answered 401: Invalid API key.', elpan_SuspendAccount(self::params(['username' => 'shop'])));
    }

    public function testSendSetupLinkIssuesANewLinkAndMailsIt(): void
    {
        FakeApi::route('POST', 'accounts/shop/setup-links', 201, ['username' => 'shop'] + self::SETUP_LINK);

        self::assertSame('success', elpan_SendSetupLink(self::params(['username' => 'shop'])));
        self::assertSame(['reason' => 'credential_reset'], FakeApi::body(0));
        self::assertSame('SendEmail', WhmcsFake::$apiCalls[0][0]);
    }

    public function testSingleSignOnImpersonatesForAWhmcsAdministrator(): void
    {
        WHMCS\Session::$values['adminid'] = 1;
        FakeApi::route('POST', 'accounts/shop/impersonations', 201, ['url' => 'https://control.server.test/impersonate/xyz']);

        self::assertSame(
            ['success' => true, 'redirectTo' => 'https://control.server.test/impersonate/xyz'],
            elpan_ServiceSingleSignOn(self::params(['username' => 'shop'])),
        );
    }

    public function testSingleSignOnSendsTheHolderToTheSignInPage(): void
    {
        FakeApi::route('GET', 'server', 200, ['hostname' => 'server.test', 'controlUrl' => 'https://control.server.test/']);

        self::assertSame(
            ['success' => true, 'redirectTo' => 'https://control.server.test/'],
            elpan_ServiceSingleSignOn(self::params(['username' => 'shop'])),
        );
        self::assertSame('GET', FakeApi::requests()[0]['method']);
        self::assertCount(1, FakeApi::requests());
    }

    public function testUsageUpdateRecordsStorageAndBandwidthInMegabytes(): void
    {
        Capsule::$tables['tblhosting'] = [
            (object) ['id' => 1, 'server' => 7, 'username' => 'shop', 'domainstatus' => 'Active'],
            (object) ['id' => 2, 'server' => 7, 'username' => 'gone', 'domainstatus' => 'Suspended'],
            (object) ['id' => 3, 'server' => 7, 'username' => 'old', 'domainstatus' => 'Terminated'],
            (object) ['id' => 4, 'server' => 8, 'username' => 'other', 'domainstatus' => 'Active'],
        ];
        FakeApi::route('GET', 'accounts/shop', 200, ['username' => 'shop', 'usage' => ['storageBytes' => 3 * 1048576 + 5, 'storageLimitBytes' => 10 * 1073741824, 'bandwidth' => ['month' => '2026-12', 'bytesIn' => 1048576, 'bytesOut' => 7 * 1048576, 'bytes' => 7 * 1048576 + 9, 'direction' => 'out']]]);

        self::assertSame('success', elpan_UsageUpdate(self::params(['serverid' => 7])));

        $shop = Capsule::$tables['tblhosting'][0];
        self::assertSame(3, $shop->diskusage);
        self::assertSame(10240, $shop->disklimit);
        self::assertSame(7, $shop->bwusage);
        self::assertObjectNotHasProperty('bwlimit', $shop, 'a panel without bandwidth limits');
        self::assertSame('now()', $shop->lastupdate);
        self::assertSame(['/api/v1/accounts/shop', '/api/v1/accounts/gone'], array_column(FakeApi::requests(), 'path'));
    }

    public function testListAccountsForTheServerSyncTool(): void
    {
        FakeApi::route('GET', 'accounts', 200, ['accounts' => [
            ['id' => 'a', 'username' => 'shop', 'status' => 'active', 'privateIpAddress' => '10.0.0.2'],
            ['id' => 'b', 'username' => 'blog', 'status' => 'suspended', 'privateIpAddress' => '10.0.0.3'],
            ['id' => 'c', 'username' => 'gone', 'status' => 'pendingdelete', 'privateIpAddress' => '10.0.0.4'],
        ], 'next' => null]);
        FakeApi::route('GET', 'accounts/shop', 200, ['username' => 'shop', 'domains' => ['shop.example'], 'ipAddresses' => ['192.0.2.10']]);
        FakeApi::route('GET', 'accounts/blog', 200, ['username' => 'blog', 'domains' => [], 'ipAddresses' => []]);

        $result = elpan_ListAccounts(self::params());

        self::assertTrue($result['success']);
        $accounts = $result['accounts'] ?? [];
        self::assertSame(['shop', 'blog'], array_column($accounts, 'uniqueIdentifier'));
        self::assertSame(['shop.example', ''], array_column($accounts, 'domain'));
        self::assertSame(['192.0.2.10', ''], array_column($accounts, 'primaryip'));
        self::assertSame(['Active', 'Suspended'], array_column($accounts, 'status'));
        self::assertSame('limit=1000&offset=0', FakeApi::requests()[0]['query']);
    }

    public function testTestConnection(): void
    {
        FakeApi::route('GET', 'ping', 200, ['message' => 'pong', 'server' => ['id' => 'x'], 'admin_user' => ['id' => 'y', 'username' => 'billing']]);

        self::assertSame(['success' => true, 'error' => ''], elpan_TestConnection(self::params()));
        self::assertSame(
            ['success' => false, 'error' => 'The server has no API key: put the Elpan server API key (espat_…) in the server\'s Access Hash.'],
            elpan_TestConnection(self::params(['serveraccesshash' => ''])),
        );
    }

    public function testTestConnectionWithAResellerKey(): void
    {
        // The provider API (provider.<server>) names the provider and the
        // staff user the key acts as, not an admin user.
        FakeApi::route('GET', 'ping', 200, [
            'message' => 'pong',
            'server' => ['id' => 'x', 'name' => null],
            'provider' => ['id' => 'r', 'name' => 'tambora'],
            'staff_user' => ['id' => 's', 'name' => 'tambora'],
            'api_key' => ['id' => 'k', 'name' => 'whmcs'],
        ]);

        self::assertSame(['success' => true, 'error' => ''], elpan_TestConnection(self::params()));
    }

    public function testTestConnectionWarnsWhenTheServerSaysNotWhoTheKeyIs(): void
    {
        FakeApi::route('GET', 'ping', 200, ['message' => 'pong']);

        self::assertSame(
            ['success' => true, 'error' => 'The key works, but the server did not say which admin user or provider it acts as.'],
            elpan_TestConnection(self::params()),
        );
    }

    /**
     * The parameters WHMCS passes, with the product's defaults.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function params(array $overrides = []): array
    {
        $params = [
            'serviceid' => 42,
            'serverid' => 7,
            'serverhostname' => 'server.test',
            'serverport' => '',
            'serveraccesshash' => self::TOKEN,
            'username' => '',
            'password' => 'Whmcs-Pass1',
            'domain' => '',
            'customfields' => [],
        ];
        $position = 0;

        foreach (elpan_ConfigOptions() as $option) {
            $params['configoption' . ++$position] = $option['Default'] ?? '';
        }

        return array_replace($params, $overrides);
    }
}
