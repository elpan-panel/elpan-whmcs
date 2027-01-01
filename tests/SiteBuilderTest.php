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

use Elpan\Whmcs\BuilderTopUp;
use Elpan\Whmcs\ProductSettings;
use Elpan\Whmcs\Tokens;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/**
 * AI Site Builder's settings (the allowance, the starting credits) and its
 * top-ups: the addon hook, the admin button, each addon granted once
 * (elpan-issues plans/site-builder.md §8, §9, step 10); their amounts in
 * tokens (plans/site-builder-tokens.md).
 */
final class SiteBuilderTest extends TestCase
{
    private const TOKEN = 'espat_0192_secret';

    private const GRANTS = 'accounts/shop/site-builder/grants';

    protected function setUp(): void
    {
        FakeApi::reset();
        WhmcsFake::reset();
        Capsule::$tables['tblhosting'] = [(object) ['id' => 42, 'server' => 7, 'packageid' => 3, 'username' => 'shop', 'domainstatus' => 'Active']];
        Capsule::$tables['tblproducts'] = [(object) ['id' => 3, 'servertype' => 'elpan', 'configoption14' => 'Account']];
        Capsule::$tables['tbladdons'] = [
            (object) ['id' => 5, 'name' => '3 MTOK AI Site Builder credits'],
            (object) ['id' => 6, 'name' => 'Daily backups'],
            (object) ['id' => 7, 'name' => '300 AI Site Builder credits'],
            (object) ['id' => 8, 'name' => 'AI Site Builder for 3 months'],
        ];
        Capsule::$tables['tblhostingaddons'] = [];
    }

    public function testCreateSendsTheAllowanceAndTheStartingCredits(): void
    {
        FakeApi::route('POST', 'accounts', 201, ['username' => 'shop', 'domain' => null]);
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        self::assertSame('success', elpan_CreateAccount(self::params([
            self::option('builderAllowance') => 'fixed:1500000/PT5H,fixed:6000000/P7D',
            self::option('builderStartingCreditTokens') => '3000000',
        ])));

        $body = FakeApi::body(0);
        self::assertSame('fixed:1500000/PT5H,fixed:6000000/P7D', $body['builderAllowance']);
        self::assertSame(3000000, $body['builderStartingCreditTokens']);
        self::assertArrayNotHasKey('builderStartingCredits', $body);
    }

    public function testAmountsMayBeWrittenAsThePanelShowsThem(): void
    {
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        self::assertSame('success', elpan_ChangePackage(self::params([
            self::option('aiRateLimit') => 'fixed:500k/PT3H,fixed:5 MTOK/P7D',
            self::option('builderAllowance') => 'fixed:1.5M/PT5H,fixed:6 MTOK/P7D',
            self::option('builderStartingCreditTokens') => '2.5 MTOK',
        ])));

        $body = FakeApi::body(0);
        self::assertSame('fixed:500000/PT3H,fixed:5000000/P7D', $body['aiRateLimit']);
        self::assertSame('fixed:1500000/PT5H,fixed:6000000/P7D', $body['builderAllowance']);
        self::assertSame(2500000, $body['builderStartingCreditTokens']);
    }

    public function testBlankSettingsAreLeftToTheServer(): void
    {
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        self::assertSame('success', elpan_ChangePackage(self::params()));
        self::assertArrayNotHasKey('builderAllowance', FakeApi::body(0));
        self::assertArrayNotHasKey('builderStartingCreditTokens', FakeApi::body(0));
    }

    public function testNoneIsNoAllowanceAndZeroNoCredits(): void
    {
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        self::assertSame('success', elpan_ChangePackage(self::params([
            self::option('builderAllowance') => 'None',
            self::option('builderStartingCreditTokens') => '0',
        ])));
        self::assertSame('', FakeApi::body(0)['builderAllowance']);
        self::assertSame(0, FakeApi::body(0)['builderStartingCreditTokens']);
    }

    public function testAnOverrideAndAConfigurableOptionSetThem(): void
    {
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        self::assertSame('success', elpan_ChangePackage(self::params([
            self::option('builderAllowance') => 'fixed:4000000/P30D',
            self::option('builderStartingCreditTokens') => '3M',
            'configoptions' => ['builderAllowance' => 'fixed:8M/P30D', 'builderStartingCreditTokens' => '5M'],
            'customfields' => ['override_builderStartingCreditTokens' => '10 MTOK'],
        ])));
        self::assertSame('fixed:8000000/P30D', FakeApi::body(0)['builderAllowance']);
        self::assertSame(10000000, FakeApi::body(0)['builderStartingCreditTokens']);
    }

    public function testAProductOnAPlanSendsNeither(): void
    {
        FakeApi::route('PATCH', 'accounts/shop', 200, ['username' => 'shop']);

        self::assertSame('success', elpan_ChangePackage(self::params([
            self::option('plan') => 'Business',
            self::option('builderAllowance') => 'fixed:4000000/P30D',
            self::option('builderStartingCreditTokens') => '3000000',
        ])));
        self::assertSame(['plan' => 'Business'], FakeApi::body(0));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidSettings(): iterable
    {
        yield 'no server default allowance' => ['builderAllowance', 'default', 'AI Site Builder allowance is "default", which the server does not have'];
        yield 'no unlimited allowance' => ['builderAllowance', 'unlimited', 'AI Site Builder allowance is "unlimited", which the server does not have'];
        yield 'tokens not a number' => ['builderStartingCreditTokens', '-5', 'AI Site Builder starting credits (tokens) is "-5": give a whole number of tokens, such as 3M, 3 MTOK or 3000000'];
        yield 'tokens not whole' => ['builderStartingCreditTokens', '1.5', 'AI Site Builder starting credits (tokens) is "1.5": give a whole number of tokens'];
        yield 'tokens not unlimited' => ['builderStartingCreditTokens', 'unlimited', 'AI Site Builder starting credits (tokens) is "unlimited"'];
    }

    #[DataProvider('invalidSettings')]
    public function testAnInvalidSettingStopsBeforeTheServerIsAsked(string $key, string $value, string $message): void
    {
        self::assertStringStartsWith($message, elpan_ChangePackage(self::params([self::option($key) => $value])));
        self::assertSame([], FakeApi::requests());
    }

    public function testAResellerProductSendsTheCeilings(): void
    {
        FakeApi::route('PATCH', 'providers/shop', 200, ['provider' => ['name' => 'shop']]);

        self::assertSame('success', elpan_ChangePackage(self::params([
            self::option('productType') => 'Reseller',
            self::option('aiRateLimit') => 'fixed:5M/PT6H',
            self::option('builderAllowance') => 'fixed:6M/P7D',
            self::option('builderStartingCreditTokens') => 'unlimited',
        ])));
        self::assertSame('fixed:5000000/PT6H', FakeApi::body(0)['maxAiRate']);
        self::assertSame('fixed:6000000/P7D', FakeApi::body(0)['maxBuilderAllowance']);
        self::assertSame('', FakeApi::body(0)['maxBuilderStartingCreditTokens']);

        self::assertSame('success', elpan_ChangePackage(self::params([
            self::option('productType') => 'Reseller',
            self::option('builderAllowance') => 'unlimited',
            self::option('builderStartingCreditTokens') => '3 MTOK',
        ])));
        self::assertSame('', FakeApi::body(1)['maxBuilderAllowance']);
        self::assertSame(3000000, FakeApi::body(1)['maxBuilderStartingCreditTokens']);
        self::assertArrayNotHasKey('maxBuilderStartingCredits', FakeApi::body(1));
    }

    public function testAResellerProductRefusesNone(): void
    {
        self::assertStringStartsWith(
            'AI Site Builder allowance is "none", which a Reseller product does not take',
            elpan_ChangePackage(self::params([self::option('productType') => 'Reseller', self::option('builderAllowance') => 'none'])),
        );
        self::assertSame([], FakeApi::requests());
    }

    /**
     * @return iterable<string, array{string, ?int}>
     */
    public static function addonNames(): iterable
    {
        yield 'amount first' => ['3 MTOK AI Site Builder credits', 3000000];
        yield 'after a colon' => ['AI Site Builder credits: 1.5 MTOK', 1500000];
        yield 'kTOK' => ['AI Site Builder: 500 kTOK', 500000];
        yield 'no space' => ['AI Site Builder 750kTOK', 750000];
        yield 'with a validity' => ['AI Site Builder top-up, 3 MTOK (3 months)', 3000000];
        yield 'the old name' => ['3 MTOK Site Builder credits', 3000000];
        yield 'whole tokens' => ['3,000,000 AI Site Builder tokens', 3000000];
        yield 'TOK' => ['AI Site Builder 900 TOK', 900];
        yield 'one token' => ['AI Site Builder 1 token', 1];
        yield 'a GTOK' => ['AI Site Builder 1 GTOK', 1000000000];
        yield 'credits are no unit' => ['300 AI Site Builder credits', null];
        yield 'not whole tokens' => ['AI Site Builder 1.5 TOK', null];
        yield 'not AI Site Builder' => ['3 MTOK AI credits', null];
        yield 'no number' => ['AI Site Builder credits', null];
        yield 'no amount' => ['AI Site Builder for 3 months', null];
        yield 'zero' => ['0 MTOK AI Site Builder credits', null];
        yield 'another addon' => ['Daily backups', null];
    }

    #[DataProvider('addonNames')]
    public function testATopUpAddonIsKnownByItsName(string $name, ?int $tokens): void
    {
        self::assertSame($tokens, BuilderTopUp::tokensInName($name));
    }

    /**
     * @return iterable<string, array{string, ?int}>
     */
    public static function amounts(): iterable
    {
        yield 'whole tokens' => ['3000000', 3000000];
        yield 'grouped' => ['3,000,000', 3000000];
        yield 'M' => ['3M', 3000000];
        yield 'MTOK' => ['3 MTOK', 3000000];
        yield 'a decimal' => ['1.5 MTOK', 1500000];
        yield 'k' => ['300k', 300000];
        yield 'kTOK' => ['250 kTOK', 250000];
        yield 'any case' => ['2.6mtok', 2600000];
        yield 'G' => ['1.25G', 1250000000];
        yield 'TOK' => ['500 TOK', 500];
        yield 'tokens' => ['500 tokens', 500];
        yield 'zero' => ['0', 0];
        yield 'trailing zeros' => ['1.50M', 1500000];
        yield 'not whole' => ['1.5', null];
        yield 'below a token' => ['1.2345k', null];
        yield 'negative' => ['-5', null];
        yield 'a word' => ['unlimited', null];
        yield 'a comma decimal' => ['1,5M', null];
        yield 'too large' => ['99999999G', null];
    }

    #[DataProvider('amounts')]
    public function testAnAmountIsWholeTokens(string $value, ?int $tokens): void
    {
        self::assertSame($tokens, Tokens::parse($value));
    }

    public function testANotationKeepsWhatIsNotAnAmount(): void
    {
        self::assertSame('fixed:1500000/PT5H,fixed:6000000/P7D', Tokens::inNotation('fixed:1.5M/PT5H,fixed:6000000/P7D'));
        self::assertSame('fixed:lots/PT5H', Tokens::inNotation('fixed:lots/PT5H'));
        self::assertSame('default', Tokens::inNotation('default'));
    }

    public function testANotationOfEveryPolicyIsWholeTokens(): void
    {
        // A sliding window: no prefix.
        self::assertSame('6000000/P7D', Tokens::inNotation('6 MTOK/P7D'));
        self::assertSame(
            'anchored:4000000/P1W/monday 06:00 (Asia/Jakarta),sliding:1500000/PT5H',
            Tokens::inNotation('anchored:4M/P1W/monday 06:00 (Asia/Jakarta),sliding:1.5M/PT5H'),
        );
        // A token bucket: the refill and the burst, not the interval.
        self::assertSame('250000/PT1H/1500000', Tokens::inNotation('250k/PT1H/1.5M'));
        // A compound of the three.
        self::assertSame(
            'fixed:1500000/PT5H,250000/PT1H/6000000,20000000/P30D',
            Tokens::inNotation('fixed:1.5M/PT5H,250k/PT1H/6M,20M/P30D'),
        );
        self::assertSame('lots/PT1H/1500000', Tokens::inNotation('lots/PT1H/1.5M'));
    }

    public function testTheButtonGrantsEachActiveTopUpOnceWithTheValidity(): void
    {
        self::addons([[100, 5, 'Active'], [101, 6, 'Active'], [102, 5, 'Pending'], [103, 5, 'Active'], [104, 7, 'Active']]);
        FakeApi::route('POST', self::GRANTS, 200, ['username' => 'shop', 'grants' => [['id' => 'g1', 'tokens' => 3000000, 'leftTokens' => 3000000]]]);

        self::assertContains('Grant AI Site Builder top-ups', array_keys(elpan_AdminCustomButtonArray()));
        $before = time();
        self::assertSame('success', elpan_GrantBuilderTopUps(self::params()));

        // Addons 100 and 103 (two orders of the top-up); not the backups,
        // not the one still pending, not one whose name gives no tokens.
        $requests = FakeApi::requests();
        self::assertCount(2, $requests);
        self::assertSame('/api/v1/' . self::GRANTS, $requests[0]['path']);
        $body = FakeApi::body(0);
        self::assertSame(3000000, $body['tokens']);
        self::assertArrayNotHasKey('credits', $body);
        self::assertSame('top_up', $body['source']);
        self::assertIsString($body['expiresAt']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $body['expiresAt']);
        $expires = strtotime($body['expiresAt']);
        self::assertGreaterThanOrEqual($before + 90 * 86400, $expires);
        self::assertLessThanOrEqual(time() + 90 * 86400, $expires);

        $claims = Capsule::$tables[BuilderTopUp::TABLE];
        self::assertSame([100, 103], array_column($claims, 'addon_id'));
        self::assertSame(['g1', 'g1'], array_column($claims, 'grant_id'));
        self::assertSame([3000000, 3000000], array_column($claims, 'tokens'));
        self::assertSame(['now()', 'now()'], array_column($claims, 'granted_at'));

        // Again: nothing more.
        self::assertSame('success', elpan_GrantBuilderTopUps(self::params()));
        self::assertCount(2, FakeApi::requests());
    }

    public function testABlankValidityGivesCreditsThatNeverExpire(): void
    {
        self::addons([[100, 5, 'Active']]);
        FakeApi::route('POST', self::GRANTS, 200, ['username' => 'shop', 'grants' => []]);

        self::assertSame('success', elpan_GrantBuilderTopUps(self::params([self::option('builderTopUpDays') => ''])));
        self::assertSame(['tokens' => 3000000, 'source' => 'top_up'], FakeApi::body(0));
    }

    public function testAnInvalidValidityStopsBeforeTheServerIsAsked(): void
    {
        self::addons([[100, 5, 'Active']]);

        self::assertStringStartsWith(
            'AI Site Builder top-up validity is "3 months": give the days',
            elpan_GrantBuilderTopUps(self::params([self::option('builderTopUpDays') => '3 months'])),
        );
        self::assertSame([], FakeApi::requests());
    }

    public function testARefusedGrantCanBeGrantedLater(): void
    {
        self::addons([[100, 5, 'Active']]);
        FakeApi::route('POST', self::GRANTS, 404, ['error' => 'Account not found.']);

        self::assertSame(
            '"3 MTOK AI Site Builder credits" (addon #100) was not granted: Elpan answered 404: Account not found. Fix the cause, then press "Grant AI Site Builder top-ups".',
            elpan_GrantBuilderTopUps(self::params()),
        );
        self::assertSame([], Capsule::$tables[BuilderTopUp::TABLE]);

        FakeApi::route('POST', self::GRANTS, 200, ['username' => 'shop', 'grants' => [['id' => 'g2']]]);
        self::assertSame('success', elpan_GrantBuilderTopUps(self::params()));
        self::assertSame(['g2'], array_column(Capsule::$tables[BuilderTopUp::TABLE], 'grant_id'));
    }

    public function testAClaimTakenMeanwhileIsNotGrantedAgain(): void
    {
        // A run at the same time took the claim after this one read the
        // addons: the table's key refuses the second, which grants nothing.
        self::addons([[100, 5, 'Active']]);
        BuilderTopUp::ensureTable();
        self::assertTrue(BuilderTopUp::claim(100, 42, 'shop', 3000000, null));
        self::assertFalse(BuilderTopUp::claim(100, 42, 'shop', 3000000, null));
        self::assertCount(1, Capsule::$tables[BuilderTopUp::TABLE]);
    }

    public function testAResellerProductHasNoTopUps(): void
    {
        self::addons([[100, 5, 'Active']]);

        self::assertStringStartsWith('A Reseller product has no AI Site Builder credits', elpan_GrantBuilderTopUps(self::params([self::option('productType') => 'Reseller'])));
        self::assertSame([], FakeApi::requests());
    }

    public function testTheHooksGrantATopUpOnceThroughModuleCustom(): void
    {
        self::addons([[100, 5, 'Active']]);
        FakeApi::route('POST', self::GRANTS, 200, ['username' => 'shop', 'grants' => [['id' => 'g1']]]);
        self::runModuleCustom();

        // A payment runs AddonActivation, then AddonActivated; a retried
        // one runs them again.
        foreach (['AddonActivation', 'AddonActivated', 'AddonActivation'] as $hook) {
            self::fire($hook, ['id' => 100, 'userid' => 1, 'serviceid' => 42, 'addonid' => 5]);
        }

        self::assertSame([['ModuleCustom', ['serviceid' => 42, 'func_name' => 'GrantBuilderTopUps']]], WhmcsFake::$apiCalls);
        self::assertCount(1, FakeApi::requests());
        self::assertSame([], WhmcsFake::$activity);
    }

    public function testTheHooksLeaveOtherAddonsAndServicesAlone(): void
    {
        Capsule::$tables['tblhosting'][] = (object) ['id' => 43, 'packageid' => 4, 'username' => 'web'];
        Capsule::$tables['tblhosting'][] = (object) ['id' => 44, 'packageid' => 8, 'username' => 'agency'];
        Capsule::$tables['tblproducts'][] = (object) ['id' => 4, 'servertype' => 'cpanel'];
        Capsule::$tables['tblproducts'][] = (object) ['id' => 8, 'servertype' => 'elpan', 'configoption14' => 'Reseller'];
        self::runModuleCustom();

        self::fire('AddonActivation', ['id' => 101, 'serviceid' => 42, 'addonid' => 6]);
        self::fire('AddonActivation', ['id' => 104, 'serviceid' => 42, 'addonid' => 8]);
        self::fire('AddonActivation', ['id' => 102, 'serviceid' => 43, 'addonid' => 5]);
        self::fire('AddonActivation', ['id' => 103, 'serviceid' => 44, 'addonid' => 5]);

        self::assertSame([], WhmcsFake::$apiCalls);
        self::assertSame([], WhmcsFake::$activity);
    }

    public function testATopUpNamedInCreditsIsGrantedNothingAndTheHookSaysWhy(): void
    {
        // Credits are the balance's name, not a unit: "300 credits" is no
        // amount, never read as 300 tokens.
        self::addons([[104, 7, 'Active']]);
        self::runModuleCustom();

        self::fire('AddonActivation', ['id' => 104, 'serviceid' => 42, 'addonid' => 7]);

        self::assertSame([], WhmcsFake::$apiCalls);
        self::assertSame(['Elpan: "300 AI Site Builder credits" (addon #104) of service #42 was granted nothing: its name gives no amount in tokens. Name the addon with one, such as "3 MTOK AI Site Builder credits", then press "Grant AI Site Builder top-ups" on the service.'], WhmcsFake::$activity);
    }

    public function testAHookThatFailsSaysSoInTheActivityLog(): void
    {
        self::addons([[100, 5, 'Active']]);
        WhmcsFake::$apiResult = ['result' => 'error', 'message' => 'Elpan answered 404: Account not found.'];

        self::fire('AddonActivation', ['id' => 100, 'serviceid' => 42, 'addonid' => 5]);

        self::assertSame(['Elpan: the AI Site Builder credits of "3 MTOK AI Site Builder credits" (addon #100) were not granted to service #42: Elpan answered 404: Account not found.'], WhmcsFake::$activity);
    }

    /**
     * The service's addons: [tblhostingaddons id, tbladdons id, status].
     *
     * @param list<array{int, int, string}> $addons
     */
    private static function addons(array $addons): void
    {
        foreach ($addons as [$id, $addon, $status]) {
            Capsule::$tables['tblhostingaddons'][] = (object) ['id' => $id, 'hostingid' => 42, 'addonid' => $addon, 'status' => $status];
        }
    }

    /**
     * ModuleCustom as WHMCS runs it: the module function with the
     * service's parameters.
     */
    private static function runModuleCustom(): void
    {
        WhmcsFake::$commands['ModuleCustom'] = static function (array $data): array {
            $function = 'elpan_' . (is_string($data['func_name'] ?? null) ? $data['func_name'] : '');
            $result = $function(self::params(['serviceid' => $data['serviceid'] ?? 0]));

            return $result === 'success' ? ['result' => 'success'] : ['result' => 'error', 'message' => $result];
        };
    }

    /**
     * @param array<string, mixed> $vars
     */
    private static function fire(string $hook, array $vars): void
    {
        foreach (WhmcsFake::$hooks[$hook] ?? [] as $function) {
            $function($vars);
        }
    }

    private static function option(string $key): string
    {
        return 'configoption' . ProductSettings::position($key);
    }

    /**
     * The parameters WHMCS passes for service 42, with the product's
     * defaults.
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
            'username' => 'shop',
            'password' => 'Whmcs-Pass1',
            'domain' => '',
            'customfields' => [],
            'configoptions' => [],
        ];
        $position = 0;

        foreach (elpan_ConfigOptions() as $option) {
            $params['configoption' . ++$position] = $option['Default'] ?? '';
        }

        return array_replace($params, $overrides);
    }
}
