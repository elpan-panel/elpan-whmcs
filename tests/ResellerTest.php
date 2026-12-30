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
 * A Reseller product (its "Product type" setting is Reseller), as WHMCS
 * calls the module's functions, against the fake server's
 * `/api/v1/providers`.
 */
final class ResellerTest extends TestCase
{
    private const TOKEN = 'espat_0192_secret';

    private const SETUP_LINK = [
        'url' => 'https://provider.server.test/r/abc',
        'claimUrl' => 'https://provider.server.test/setup',
        'pin' => '4821 9037',
        'reason' => 'new_user',
        'expiresAt' => '2026-12-13T00:00:00+00:00',
    ];

    protected function setUp(): void
    {
        FakeApi::reset();
        WhmcsFake::reset();
        Capsule::$tables['tblhosting'] = [(object) ['id' => 42, 'server' => 7, 'packageid' => 3, 'username' => '', 'domainstatus' => 'Pending']];
        Capsule::$tables['tblemailtemplates'] = [(object) ['type' => 'product', 'name' => ProductSettings::DEFAULT_SETUP_EMAIL]];
    }

    public function testCreateSendsTheAllowanceTheFirstStaffUserAndThePassword(): void
    {
        FakeApi::route('POST', 'providers', 201, ['provider' => ['name' => 'tambora'], 'password' => null, 'setupLink' => null]);

        $result = elpan_CreateAccount(self::params([
            'username' => 'tambora',
            'configoption1' => '20Gi',
            'configoption2' => 'unlimited',
            'configoption3' => '',
            'configoption6' => 'on',
            'configoption7' => 'fixed:5000000/PT6H',
            'configoption8' => '5',
            'configoption11' => '0193a7c4-0000-7000-8000-000000000001',
            'configoption15' => '50',
            'configoption16' => '500Gi',
            'configoption17' => 'unlimited',
            'configoption18' => '',
            'configoption19' => 'on',
            'configoption20' => 'ownHostnames, apiKeys',
        ]));

        self::assertSame('success', $result);

        $requests = FakeApi::requests();
        self::assertCount(1, $requests);
        self::assertSame('POST', $requests[0]['method']);
        self::assertSame('/api/v1/providers', $requests[0]['path']);
        self::assertSame('Bearer ' . self::TOKEN, $requests[0]['authorization']);
        self::assertSame([
            'name' => 'tambora',
            'username' => 'tambora',
            'maxStorage' => '20Gi',
            'maxProcessLimit' => '',
            'maxCpuQuota' => 100,
            'maxIoWeight' => 100,
            'maxDomainLimit' => 5,
            'accounts' => 50,
            'storage' => '500Gi',
            'domains' => '',
            'overselling' => true,
            'persistentServices' => true,
            'ai' => true,
            'maxAiRate' => 'fixed:5000000/PT6H',
            'ipAddressGroups' => ['0193a7c4-0000-7000-8000-000000000001'],
            'defaultIpAddressGroup' => '0193a7c4-0000-7000-8000-000000000001',
            'ownPlans' => true,
            'offeredPlans' => true,
            'signInAsAccounts' => true,
            'ownHostnames' => false,
            'apiKeys' => false,
            'password' => 'Whmcs-Pass1',
        ], FakeApi::body(0));
        self::assertSame([], WhmcsFake::$apiCalls);

        // The password is not in the module log's request, and is masked.
        [, $action, $request, , , $replace] = WhmcsFake::$log[0];
        self::assertSame('CreateAccount', $action);
        self::assertStringNotContainsString('Whmcs-Pass1', $request);
        self::assertContains('Whmcs-Pass1', $replace);
    }

    public function testCreateWithASetupLinkMailsIt(): void
    {
        FakeApi::route('POST', 'providers', 201, ['provider' => ['name' => 'tambora'], 'password' => null, 'setupLink' => self::SETUP_LINK]);

        self::assertSame('success', elpan_CreateAccount(self::params(['username' => 'tambora', 'configoption12' => 'Setup link'])));
        self::assertArrayNotHasKey('password', FakeApi::body(0));

        [$command, $data] = WhmcsFake::$apiCalls[0];
        self::assertSame('SendEmail', $command);
        self::assertSame(ProductSettings::DEFAULT_SETUP_EMAIL, $data['messagename']);
        $vars = unserialize(base64_decode($data['customvars']));
        self::assertSame('tambora', $vars['elpan_username']);
        self::assertSame(self::SETUP_LINK['url'], $vars['elpan_setup_url']);

        [, , , $response] = WhmcsFake::$log[0];
        self::assertStringNotContainsString('4821', $response);
        self::assertStringNotContainsString('/r/abc', $response);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('staffAiRates')]
    public function testTheStaffAiRateComesFromACustomFieldOrAConfigurableOption(array $params, ?string $sent): void
    {
        FakeApi::route('POST', 'providers', 201, ['provider' => ['name' => 'tambora']]);

        self::assertSame('success', elpan_CreateAccount(self::params(['username' => 'tambora', ...$params])));

        $body = FakeApi::body(0);
        self::assertSame($sent !== null, \array_key_exists('staffAiRate', $body));
        self::assertSame($sent, $body['staffAiRate'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string|null}>
     */
    public static function staffAiRates(): iterable
    {
        yield 'not given' => [[], null];
        yield 'a custom field, in MTOK' => [['customfields' => ['override_resellerStaffAiRate' => 'fixed:20M/P30D']], 'fixed:20000000/P30D'];
        yield 'none turns it off' => [['customfields' => ['override_resellerStaffAiRate' => 'None']], ''];
        yield 'a configurable option' => [['configoptions' => ['resellerStaffAiRate' => 'fixed:5M/P30D']], 'fixed:5000000/P30D'];
        yield 'the custom field wins' => [[
            'customfields' => ['override_resellerStaffAiRate' => 'none'],
            'configoptions' => ['resellerStaffAiRate' => 'fixed:5M/P30D'],
        ], ''];
    }

    public function testAnUnlimitedStaffAiRateIsRefused(): void
    {
        $result = elpan_CreateAccount(self::params(['username' => 'tambora', 'customfields' => ['override_resellerStaffAiRate' => 'unlimited']]));

        self::assertStringContainsString('resellerStaffAiRate', $result);
        self::assertSame([], FakeApi::requests());
    }

    public function testCreateWithTheAllowanceAllBlankSendsOnlyTheFlags(): void
    {
        FakeApi::route('POST', 'providers', 201, ['provider' => ['name' => 'tambora']]);

        $params = self::params(['username' => 'tambora']);

        foreach ([1, 2, 3, 4, 5, 7, 8, 9, 10, 11, 15, 16, 17, 18, 20] as $position) {
            $params['configoption' . $position] = '';
        }

        self::assertSame('success', elpan_CreateAccount($params));
        self::assertSame(['name' => 'tambora', 'username' => 'tambora', 'overselling' => false, 'persistentServices' => false, 'password' => 'Whmcs-Pass1'], FakeApi::body(0));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function names(): iterable
    {
        yield 'a username Elpan takes' => ['tambora', 'tambora-supply.test', 'tambora'];
        yield 'capitals, an underscore, a dot' => ['Tambora_Supply.co', '', 'tambora-supply-co'];
        yield 'leading digits dropped' => ['42palawan', '', 'palawan'];
        yield 'no letter: the domain' => ['12345', 'Palawan-Hosting.test', 'palawan-hosting'];
        yield 'cut to 32, no trailing hyphen' => [str_repeat('a', 31) . '_b', '', str_repeat('a', 31)];
        yield 'nothing usable: the service id' => ['', '', 'r42'];
        yield 'nothing usable in either' => ['_99', '7.example', 'r42'];
    }

    #[DataProvider('names')]
    public function testCreateNamesTheResellerFromTheUsernameAndWritesItBack(string $username, string $domain, string $name): void
    {
        Capsule::$tables['tblhosting'][0]->username = $username;
        FakeApi::route('POST', 'providers', 201, ['provider' => ['name' => $name]]);

        self::assertSame('success', elpan_CreateAccount(self::params(['username' => $username, 'domain' => $domain])));
        self::assertMatchesRegularExpression('/^[a-z](?:[a-z0-9-]{0,30}[a-z0-9])?$/D', $name);
        self::assertSame($name, FakeApi::body(0)['name']);
        self::assertSame($name, FakeApi::body(0)['username']);
        self::assertSame($name, Capsule::$tables['tblhosting'][0]->username);
    }

    public function testCreatePassesTheServersRefusalOn(): void
    {
        FakeApi::route('POST', 'providers', 409, ['error' => 'A provider named "tambora" already exists.']);

        self::assertSame('Elpan answered 409: A provider named "tambora" already exists.', elpan_CreateAccount(self::params(['username' => 'tambora'])));
        self::assertSame('', Capsule::$tables['tblhosting'][0]->username);
    }

    public function testCreateOnAServerWithoutProvidersSaysWhatItNeeds(): void
    {
        self::assertStringEndsWith(
            'a Reseller product needs an Elpan server with providers, at its own hostname with a server API key (espat_…), not a provider\'s.',
            elpan_CreateAccount(self::params(['username' => 'tambora'])),
        );
    }

    public function testAnUnknownSwitchStopsBeforeTheServerIsAsked(): void
    {
        self::assertSame(
            '"Reseller: switched off" names "webmail", which is not a switch: give some of ownPlans, offeredPlans, signInAsAccounts, ownHostnames, apiKeys, comma-separated, or "none".',
            elpan_CreateAccount(self::params(['username' => 'tambora', 'configoption20' => 'apiKeys,webmail'])),
        );
        self::assertSame([], FakeApi::requests());
    }

    public function testTheOldNameOfTheOfferedPlansSwitchIsReadAsTheNewOne(): void
    {
        FakeApi::route('PATCH', 'providers/tambora', 200, ['name' => 'tambora']);

        self::assertSame('success', elpan_ChangePackage(self::params(['username' => 'tambora', 'configoption20' => 'operatorPlans'])));
        self::assertFalse(FakeApi::body(0)['offeredPlans'] ?? null);
        self::assertArrayNotHasKey('operatorPlans', FakeApi::body(0));
    }

    public function testChangePackageEditsTheAllowance(): void
    {
        FakeApi::route('PATCH', 'providers/tambora', 200, ['name' => 'tambora']);

        $params = self::params([
            'username' => 'tambora',
            'configoption7' => 'none',
            'configoption11' => '',
            'configoption20' => 'none',
            'configoptions' => ['resellerAccounts' => '80'],
            'customfields' => ['override_resellerStorage' => '1T'],
        ]);

        foreach ([1, 2, 3, 4, 5, 8, 9, 10] as $position) {
            $params['configoption' . $position] = '';
        }

        self::assertSame('success', elpan_ChangePackage($params));
        self::assertSame('PATCH', FakeApi::requests()[0]['method']);
        self::assertSame('/api/v1/providers/tambora', FakeApi::requests()[0]['path']);
        self::assertSame([
            'accounts' => 80,
            'storage' => '1T',
            'overselling' => false,
            'persistentServices' => false,
            'ai' => false,
            'ownPlans' => true,
            'offeredPlans' => true,
            'signInAsAccounts' => true,
            'ownHostnames' => true,
            'apiKeys' => true,
        ], FakeApi::body(0));
    }

    public function testTheProductTypeIsNotOverridden(): void
    {
        FakeApi::route('PATCH', 'accounts/tambora', 200, ['username' => 'tambora']);

        self::assertSame('success', elpan_ChangePackage(self::params([
            'username' => 'tambora',
            'configoption14' => 'Account',
            'customfields' => ['override_productType' => 'Reseller'],
            'configoptions' => ['productType' => 'Reseller'],
        ])));
        self::assertSame('/api/v1/accounts/tambora', FakeApi::requests()[0]['path']);
    }

    public function testSuspendGivesTheReason(): void
    {
        FakeApi::route('POST', 'providers/tambora/suspension', 200, ['name' => 'tambora', 'status' => 'suspended']);

        self::assertSame('success', elpan_SuspendAccount(self::params(['username' => 'tambora', 'suspendreason' => 'Overdue on Payment'])));
        self::assertSame(['reason' => 'Overdue on Payment'], FakeApi::body(0));
    }

    public function testSuspendWithoutAReasonSendsNoBody(): void
    {
        FakeApi::route('POST', 'providers/tambora/suspension', 200, ['name' => 'tambora', 'status' => 'suspended']);

        self::assertSame('success', elpan_SuspendAccount(self::params(['username' => 'tambora', 'suspendreason' => ''])));
        self::assertSame('', FakeApi::requests()[0]['body']);
    }

    /**
     * @return iterable<string, array{string, string, string, array<string, mixed>|null}>
     */
    public static function resellerActions(): iterable
    {
        yield 'unsuspend' => ['elpan_UnsuspendAccount', 'DELETE', '/api/v1/providers/tambora/suspension', null];
        yield 'terminate' => ['elpan_TerminateAccount', 'POST', '/api/v1/providers/tambora/termination', ['confirmed' => true]];
        yield 'password' => ['elpan_ChangePassword', 'PUT', '/api/v1/providers/tambora/users/tambora/password', ['password' => 'Whmcs-Pass1']];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    #[DataProvider('resellerActions')]
    public function testResellerActions(string $function, string $method, string $path, ?array $body): void
    {
        FakeApi::route($method, substr($path, \strlen('/api/v1/')), 200, ['name' => 'tambora']);

        self::assertSame('success', $function(self::params(['username' => 'tambora'])));
        self::assertSame($method, FakeApi::requests()[0]['method']);
        self::assertSame($path, FakeApi::requests()[0]['path']);

        if ($body !== null) {
            self::assertSame($body, FakeApi::body(0));
        }
    }

    public function testAnActionWithoutAUsernameAsksNothing(): void
    {
        self::assertSame('The service has no username: it names the Elpan provider.', elpan_TerminateAccount(self::params()));
        self::assertSame([], FakeApi::requests());
    }

    public function testTerminateIsRefusedWhileTheResellerOwnsAccounts(): void
    {
        FakeApi::route('POST', 'providers/tambora/termination', 409, ['error' => 'The provider still owns 3 accounts. Move them or terminate them first.']);

        self::assertSame(
            'Elpan answered 409: The provider still owns 3 accounts. Move them or terminate them first. Nothing was terminated. In Elpan\'s admin app, open Hosting Providers › tambora › Accounts and move its accounts to another owner or terminate them, then run Terminate again.',
            elpan_TerminateAccount(self::params(['username' => 'tambora'])),
        );
        self::assertCount(1, FakeApi::requests());
    }

    public function testSendSetupLinkResetsTheStaffUserAndMailsTheLink(): void
    {
        FakeApi::route('POST', 'providers/tambora/users/tambora/credential-resets', 200, ['user' => ['username' => 'tambora'], 'setupLink' => self::SETUP_LINK]);

        self::assertSame('success', elpan_SendSetupLink(self::params(['username' => 'tambora'])));
        self::assertSame(['confirmed' => true], FakeApi::body(0));
        self::assertSame('SendEmail', WhmcsFake::$apiCalls[0][0]);
        self::assertStringNotContainsString('4821', WhmcsFake::$log[0][3]);
    }

    public function testRestoreSaysAResellerIsNotRestored(): void
    {
        self::assertStringStartsWith('A terminated provider cannot be restored', elpan_RestoreAccount(self::params(['username' => 'tambora'])));
        self::assertSame([], FakeApi::requests());
    }

    public function testSingleSignOnSignsAWhmcsAdministratorInAsTheStaffUser(): void
    {
        WHMCS\Session::$values['adminid'] = 1;
        FakeApi::route('POST', 'providers/tambora/users/tambora/impersonations', 201, ['url' => 'https://provider.server.test/impersonate/xyz']);

        self::assertSame(
            ['success' => true, 'redirectTo' => 'https://provider.server.test/impersonate/xyz'],
            elpan_ServiceSingleSignOn(self::params(['username' => 'tambora'])),
        );
        self::assertStringNotContainsString('xyz', WhmcsFake::$log[0][3]);
    }

    public function testSingleSignOnOnAServerWithoutItSaysWhereToSignIn(): void
    {
        WHMCS\Session::$values['adminid'] = 1;
        FakeApi::route('POST', 'providers/tambora/users/tambora/impersonations', 404, ['type' => 'about:blank', 'title' => 'Not Found', 'status' => 404, 'detail' => 'No route found.'], 'application/problem+json');

        $result = elpan_ServiceSingleSignOn(self::params(['username' => 'tambora']));

        self::assertFalse($result['success']);
        self::assertStringStartsWith('Elpan answered 404: No route found.', $result['errorMsg'] ?? '');
        self::assertStringContainsString('Hosting Providers › tambora › Staff users', $result['errorMsg'] ?? '');
    }

    public function testSingleSignOnSendsTheCustomerToTheResellerPanel(): void
    {
        FakeApi::route('GET', 'server', 200, ['hostname' => 'server.test', 'controlUrl' => 'https://control.server.test/', 'providerUrl' => 'https://panel.reseller.test/']);

        self::assertSame(
            ['success' => true, 'redirectTo' => 'https://panel.reseller.test/'],
            elpan_ServiceSingleSignOn(self::params(['username' => 'tambora'])),
        );
        self::assertCount(1, FakeApi::requests());
        self::assertSame('GET', FakeApi::requests()[0]['method']);
    }

    public function testSingleSignOnForTheCustomerFallsBackToTheResellerHost(): void
    {
        // The server names no provider app: `providerUrl` null, or none.
        FakeApi::route('GET', 'server', 200, ['hostname' => 'server.test', 'controlUrl' => 'https://control.server.test/', 'providerUrl' => null]);

        self::assertSame(
            ['success' => true, 'redirectTo' => 'https://provider.server.test/'],
            elpan_ServiceSingleSignOn(self::params(['username' => 'tambora'])),
        );
    }

    public function testUsageUpdateRecordsTheProvidersStorageBesideTheAccounts(): void
    {
        Capsule::$tables['tblproducts'] = [
            (object) ['id' => 3, 'configoption14' => 'Reseller'],
            (object) ['id' => 4, 'configoption14' => 'Account'],
        ];
        Capsule::$tables['tblhosting'] = [
            (object) ['id' => 1, 'server' => 7, 'packageid' => 3, 'username' => 'tambora', 'domainstatus' => 'Active'],
            (object) ['id' => 2, 'server' => 7, 'packageid' => 4, 'username' => 'shop', 'domainstatus' => 'Active'],
            (object) ['id' => 3, 'server' => 7, 'packageid' => 3, 'username' => 'palawan', 'domainstatus' => 'Suspended'],
            (object) ['id' => 4, 'server' => 7, 'packageid' => 3, 'username' => 'gone', 'domainstatus' => 'Active'],
        ];
        FakeApi::route('GET', 'providers/tambora', 200, [
            'name' => 'tambora',
            'allowance' => ['accounts' => 50, 'storage' => '500Gi', 'bandwidth' => 'fixed:1Ti/P1M'],
            'usage' => ['accounts' => 12, 'storageAllocated' => '120Gi', 'accountsWithoutStorageLimit' => 0, 'storageUsed' => '1536Mi', 'domains' => 30, 'mailboxes' => 90, 'bandwidth' => ['bytes' => 2048 * 1048576, 'direction' => 'total']],
        ]);
        FakeApi::route('GET', 'providers/palawan', 200, [
            'name' => 'palawan',
            'allowance' => ['storage' => null],
            'usage' => ['storageUsed' => '0B'],
        ]);
        FakeApi::route('GET', 'accounts/shop', 200, ['username' => 'shop', 'usage' => ['storageBytes' => 1048576, 'storageLimitBytes' => null]]);

        self::assertSame('success', elpan_UsageUpdate(self::params(['serverid' => 7])));

        [$tambora, $shop, $palawan, $gone] = Capsule::$tables['tblhosting'];
        self::assertSame(1536, $tambora->diskusage);
        self::assertSame(512000, $tambora->disklimit);
        self::assertSame('now()', $tambora->lastupdate);
        self::assertSame(2048, $tambora->bwusage);
        self::assertSame(1048576, $tambora->bwlimit);
        self::assertSame(1, $shop->diskusage);
        self::assertObjectNotHasProperty('bwusage', $shop, 'a panel that does not count it');
        self::assertSame(0, $palawan->diskusage);
        self::assertSame(0, $palawan->disklimit);
        self::assertObjectNotHasProperty('diskusage', $gone);
        self::assertSame(
            ['/api/v1/providers/tambora', '/api/v1/accounts/shop', '/api/v1/providers/palawan', '/api/v1/providers/gone'],
            array_column(FakeApi::requests(), 'path'),
        );
    }

    /**
     * The parameters WHMCS passes for a Reseller product, with the
     * product's defaults.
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
            'configoptions' => [],
        ];
        $position = 0;

        foreach (elpan_ConfigOptions() as $option) {
            $params['configoption' . ++$position] = $option['Default'] ?? '';
        }

        $params['configoption' . ProductSettings::position('productType')] = ProductSettings::TYPE_RESELLER;

        return array_replace($params, $overrides);
    }

    /**
     * @return iterable<string, array{mixed, ?int}>
     */
    public static function provideSizes(): iterable
    {
        yield 'binary' => ['500Gi', 500 * 1073741824];
        yield 'decimal' => ['500G', 500_000_000_000];
        yield 'an older server, always binary' => ['500GB', 500 * 1073741824];
        yield 'K' => ['3K', 3000];
        yield 'Ki' => ['3Ki', 3072];
        yield 'Mi' => ['1536Mi', 1536 * 1048576];
        yield 'Ti' => ['2Ti', 2 * 1099511627776];
        yield 'T' => ['2T', 2_000_000_000_000];
        yield 'bytes' => ['1000B', 1000];
        yield 'none used' => ['0B', 0];
        yield 'no limit' => [null, null];
        yield 'not a size' => ['plenty', null];
    }

    #[DataProvider('provideSizes')]
    public function testASizeOfTheServerInBytes(mixed $size, ?int $bytes): void
    {
        self::assertSame($bytes, elpan_sizeBytes($size));
    }
}
