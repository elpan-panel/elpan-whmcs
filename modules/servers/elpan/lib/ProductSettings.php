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
 * The product's module settings, and how they become the fields of the
 * server API's account create and edit, or of a reseller's (a product
 * whose "Product type" is Reseller).
 *
 * WHMCS hands the settings over by position (`configoption1` …), so the
 * order of {@see self::OPTIONS} is fixed: a new setting goes at the end,
 * and none is ever removed or moved, or every existing product would read
 * the wrong value. WHMCS keeps 24 (`configoption1` … 24), and all 24 are
 * used since AI Site Builder's three: a new setting is read from a product
 * custom field or a configurable option alone ({@see self::FIELD_ONLY}).
 *
 * A service overrides a setting with a custom field named
 * `override_<key>` (`override_storageLimit`) that is not empty.
 */
final class ProductSettings
{
    /** A byte size ("10Gi", 2^30 each; "10G" is 10^9); "unlimited" or "-1" is no limit. */
    private const SIZE = 'size';

    /** A positive whole number; there is no "no limit". */
    private const NUMBER = 'number';

    /** A count; "unlimited" or "-1" is no limit. */
    private const COUNT = 'count';

    private const FLAG = 'flag';

    /** The AI budget: RateLimiter notation in tokens, "default", or "none". */
    private const AI = 'ai';

    /** Read by the module itself, not sent as a limit. */
    private const MODULE = 'module';

    /** A bandwidth limit: RateLimiter notation in bytes; "unlimited" or "none" is no limit. */
    private const BANDWIDTH = 'bandwidth';

    /** What happens when the bandwidth is used up: "websites" or "notify". */
    private const BANDWIDTH_ACTION = 'bandwidthAction';

    /** A reseller's pool: a count; "unlimited" or "-1" is no limit. */
    private const POOL_COUNT = 'pool-count';

    /** A reseller's pool: a byte size; "unlimited" or "-1" is no limit. */
    private const POOL_SIZE = 'pool-size';

    private const POOL_FLAG = 'pool-flag';

    /** The reseller's switches that are off: a list, or "none". */
    private const SWITCHES = 'switches';

    /** A hosting plan's name on the server; blank for none. */
    private const PLAN = 'plan';

    /**
     * AI Site Builder's allowance: windows or token buckets in RateLimiter notation,
     * amounts in tokens, or "none". A reseller's: the most it may give one
     * account, or "unlimited".
     */
    private const BUILDER = 'builder';

    /**
     * AI Site Builder credits in tokens ({@see Tokens::parse()}), 0 for none.
     * A reseller's: the most it may give one account, or "unlimited".
     */
    private const TOKENS = 'tokens';

    public const TYPE_ACCOUNT = 'Account';

    public const TYPE_RESELLER = 'Reseller';

    /**
     * The reseller's switches (elpan-issues plans/reseller-accounts.md §3),
     * each on unless the product lists it.
     */
    public const SWITCH_NAMES = ['ownPlans', 'offeredPlans', 'signInAsAccounts', 'ownHostnames', 'apiKeys'];

    /**
     * Switch names a product may still carry from before the server renamed
     * them (elpan-issues plans/account-ownership.md): read as the new name.
     */
    private const SWITCH_ALIASES = ['operatorPlans' => 'offeredPlans'];

    /**
     * A Reseller product's per-account ceilings: the account limit setting
     * => the reseller's field.
     */
    private const CEILINGS = [
        'storageLimit' => 'maxStorage',
        'processLimit' => 'maxProcessLimit',
        'memoryLimit' => 'maxMemory',
        'cpuQuota' => 'maxCpuQuota',
        'ioWeight' => 'maxIoWeight',
        'dnsZoneLimit' => 'maxDomainLimit',
        'mailingListLimit' => 'maxMailingLists',
        'webhookEndpointLimit' => 'maxWebhookEndpoints',
    ];

    /**
     * A Reseller product's pools: the setting => the reseller's field.
     */
    private const POOLS = [
        'resellerAccounts' => 'accounts',
        'resellerStorage' => 'storage',
        'resellerDomains' => 'domains',
        'resellerMailboxes' => 'mailboxes',
        'resellerOverselling' => 'overselling',
    ];

    public const HANDOFF_SETUP_LINK = 'Setup link';

    public const HANDOFF_PASSWORD = 'Password';

    public const DEFAULT_SETUP_EMAIL = 'Elpan Account Setup';

    /**
     * key => [kind, WHMCS ConfigOptions entry]. Positions are fixed: see
     * the class comment.
     *
     * @var array<string, array{string, array<string, string>}>
     */
    private const OPTIONS = [
        'storageLimit' => [self::SIZE, [
            'FriendlyName' => 'Storage limit',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Such as 10Gi or 500Mi (10G is 10 billion bytes); "unlimited" for no limit; blank for the server\'s default. Reseller: the most for one account',
            'Default' => '1Gi',
        ]],
        'processLimit' => [self::NUMBER, [
            'FriendlyName' => 'Process limit',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Processes the account may run; blank for the server\'s default. Reseller: the most for one account',
            'Default' => '64',
        ]],
        'memoryLimit' => [self::SIZE, [
            'FriendlyName' => 'Memory limit',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Such as 512Mi or 2Gi; "unlimited" for no limit; blank for the server\'s default. Reseller: the most for one account',
            'Default' => '1Gi',
        ]],
        'cpuQuota' => [self::NUMBER, [
            'FriendlyName' => 'CPU quota',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Percent of one core: 100 is one core, 200 two; blank for the server\'s default. Reseller: the most for one account',
            'Default' => '100',
        ]],
        'ioWeight' => [self::NUMBER, [
            'FriendlyName' => 'I/O weight',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Share of disk I/O, 10 to 1000; blank for the server\'s default (100). Reseller: the most for one account',
            'Default' => '100',
        ]],
        'persistentServices' => [self::FLAG, [
            'FriendlyName' => 'Persistent services',
            'Type' => 'yesno',
            'Description' => 'The account\'s services keep running without a session. Reseller: whether it may give this',
        ]],
        'aiRateLimit' => [self::AI, [
            'FriendlyName' => 'AI budget',
            'Type' => 'text',
            'Size' => '25',
            'Description' => 'In tokens, such as fixed:5M/PT6H (5 MTOK in 6 hours; 5000000 as well); "default" for the server\'s; "none" for no AI; blank leaves it to the server. Reseller: the most for one account ("default": no ceiling; "none": no AI)',
            'Default' => '',
        ]],
        'dnsZoneLimit' => [self::COUNT, [
            'FriendlyName' => 'Domain limit',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Domains the holder may have and add themselves; 0 for none (only you add them); "unlimited"; blank for the server\'s default. Reseller: the most for one account',
            'Default' => '',
        ]],
        'mailingListLimit' => [self::COUNT, [
            'FriendlyName' => 'Mailing list limit',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Mailing lists; 0 for none; "unlimited"; blank for the server\'s default. Reseller: the most for one account',
            'Default' => '',
        ]],
        'webhookEndpointLimit' => [self::COUNT, [
            'FriendlyName' => 'Webhook endpoint limit',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Webhook endpoints; 0 turns webhooks off; "unlimited"; blank for the server\'s default. Reseller: the most for one account',
            'Default' => '',
        ]],
        'ipAddressGroup' => [self::MODULE, [
            'FriendlyName' => 'IP address group',
            'Type' => 'text',
            'Size' => '40',
            'Description' => 'The id of a shared IP address group (elpanctl ip-address-group list); blank for the server\'s default. Applies when the account is created. Reseller: the one group its accounts go on',
            'Default' => '',
        ]],
        'credentialHandoff' => [self::MODULE, [
            'FriendlyName' => 'Credential hand-off',
            'Type' => 'dropdown',
            'Options' => self::HANDOFF_PASSWORD . ',' . self::HANDOFF_SETUP_LINK,
            'Description' => 'Password: the account (Reseller: its first staff user) gets the service\'s password, which the welcome email carries. Setup link: the holder sets their own from a link sent by the setup email',
            'Default' => self::HANDOFF_PASSWORD,
        ]],
        'setupEmail' => [self::MODULE, [
            'FriendlyName' => 'Setup email',
            'Type' => 'text',
            'Size' => '40',
            'Description' => 'With the setup link: the product email template that carries it (README.md, "The setup email")',
            'Default' => self::DEFAULT_SETUP_EMAIL,
        ]],
        'productType' => [self::MODULE, [
            'FriendlyName' => 'Product type',
            'Type' => 'dropdown',
            'Options' => self::TYPE_ACCOUNT . ',' . self::TYPE_RESELLER,
            'Description' => 'Account: a hosting account. Reseller: a reseller, its allowance and its first staff user (README.md, "Reseller products")',
            'Default' => self::TYPE_ACCOUNT,
        ]],
        'resellerAccounts' => [self::POOL_COUNT, [
            'FriendlyName' => 'Reseller: accounts',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Accounts the provider may own; "unlimited"; blank for no limit on creation, unchanged on a change of product',
            'Default' => '',
        ]],
        'resellerStorage' => [self::POOL_SIZE, [
            'FriendlyName' => 'Reseller: storage',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Such as 500Gi: the sum of its accounts\' storage limits (with overselling, of their use); "unlimited"; blank as above',
            'Default' => '',
        ]],
        'resellerDomains' => [self::POOL_COUNT, [
            'FriendlyName' => 'Reseller: domains',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Domains on all its accounts together; "unlimited"; blank as above',
            'Default' => '',
        ]],
        'resellerMailboxes' => [self::POOL_COUNT, [
            'FriendlyName' => 'Reseller: mailboxes',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Mailboxes on all its accounts together; "unlimited"; blank as above',
            'Default' => '',
        ]],
        'resellerOverselling' => [self::POOL_FLAG, [
            'FriendlyName' => 'Reseller: overselling',
            'Type' => 'yesno',
            'Description' => 'Count its storage as its accounts\' use rather than the sum of their limits',
        ]],
        'resellerSwitchesOff' => [self::SWITCHES, [
            'FriendlyName' => 'Reseller: switched off',
            'Type' => 'text',
            'Size' => '40',
            'Description' => 'What the provider may not do, comma-separated: ownPlans, offeredPlans, signInAsAccounts, ownHostnames, apiKeys; "none" for all on; blank leaves them to the server (all on when created)',
            'Default' => '',
        ]],
        'plan' => [self::PLAN, [
            'FriendlyName' => 'Plan',
            'Type' => 'text',
            'Size' => '25',
            'Description' => 'A hosting plan on the server, by name (elpanctl plan list; with a provider\'s key, one of its plans or one the server offers it): the account takes every limit of the plan and follows its changes, and the limits above are not sent. Blank: the limits above. Account products only',
            'Default' => '',
        ]],
        'builderAllowance' => [self::BUILDER, [
            'FriendlyName' => 'AI Site Builder allowance',
            'Type' => 'text',
            'Size' => '40',
            'Description' => 'In tokens, rate limit notation: fixed:4M/P30D is 4 MTOK in 30 days from the first use (4000000 as well), anchored:4M/P1M 4 MTOK each calendar month, 4M/P30D 4 MTOK in any 30 days, 200k/PT1H/4M 4 MTOK saved up and 200 kTOK more each hour; "none" for no allowance; blank leaves it to the server. Reseller: the most for one account ("unlimited": no ceiling)',
            'Default' => '',
        ]],
        'builderStartingCreditTokens' => [self::TOKENS, [
            'FriendlyName' => 'AI Site Builder starting credits (tokens)',
            'Type' => 'text',
            'Size' => '15',
            'Description' => 'Credits the account is given once, at creation or its first change of product with them, in tokens: 3M, 3 MTOK or 3000000; 500k or 500 kTOK; 0 for none; blank leaves it to the server. Reseller: the most for one account ("unlimited": no ceiling)',
            'Default' => '',
        ]],
        'builderTopUpDays' => [self::MODULE, [
            'FriendlyName' => 'AI Site Builder top-up validity',
            'Type' => 'text',
            'Size' => '10',
            'Description' => 'Days the credits of a top-up addon stay valid (README.md, "AI Site Builder top-ups"); blank: they never expire',
            'Default' => '90',
        ]],
    ];

    /**
     * Settings a service cannot override: they decide what the service is,
     * or are read where a service's custom fields are not (the top-up
     * validity, by the addon hook).
     */
    private const NOT_OVERRIDDEN = ['productType', 'builderTopUpDays'];

    /**
     * Settings with no module setting, as WHMCS has no position left: read
     * from the custom field `override_<key>` or the configurable option
     * `<key>` alone. key => the name an error gives it.
     */
    private const FIELD_ONLY = [
        'resellerStaffAiRate' => 'Reseller: AI budget of its staff (resellerStaffAiRate)',
        'locale' => 'Language (locale)',
        'appServerLimit' => 'App server limit (appServerLimit)',
        'appIdleMinutes' => 'App idle minutes (appIdleMinutes)',
        'bandwidthLimit' => 'Bandwidth limit (bandwidthLimit)',
        'bandwidthAction' => 'When the bandwidth is used up (bandwidthAction)',
    ];

    /**
     * The account limits among them, an Account product's alone: key =>
     * kind.
     */
    private const FIELD_ONLY_LIMITS = [
        'appServerLimit' => self::COUNT,
        'appIdleMinutes' => self::NUMBER,
        'bandwidthLimit' => self::BANDWIDTH,
        'bandwidthAction' => self::BANDWIDTH_ACTION,
    ];

    /**
     * @param array<string, string> $values key => the value in force
     */
    private function __construct(private readonly array $values) {}

    /**
     * What `ConfigOptions` returns, in the fixed order.
     *
     * @return array<string, array<string, string>>
     */
    public static function configOptions(): array
    {
        $options = [];

        foreach (self::OPTIONS as $key => [, $option]) {
            $options[$key] = $option;
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $params the module parameters
     */
    public static function fromParams(array $params): self
    {
        $customFields = \is_array($params['customfields'] ?? null) ? $params['customfields'] : [];
        $values = [];
        $position = 0;

        $configurable = \is_array($params['configoptions'] ?? null) ? $params['configoptions'] : [];

        foreach (self::OPTIONS as $key => [$kind]) {
            ++$position;
            $value = '';

            if (!\in_array($key, self::NOT_OVERRIDDEN, true)) {
                $value = self::scalar($customFields['override_' . $key] ?? '');

                if ($value === '' && $kind !== self::MODULE) {
                    $value = self::scalar($configurable[$key] ?? '');
                }
            }

            if ($value === '') {
                $value = self::scalar($params['configoption' . $position] ?? '');
            }

            $values[$key] = $value;
        }

        foreach (array_keys(self::FIELD_ONLY) as $key) {
            $value = self::scalar($customFields['override_' . $key] ?? '');
            $values[$key] = $value === '' ? self::scalar($configurable[$key] ?? '') : $value;
        }

        return new self($values);
    }

    /**
     * The limits to send. A blank setting is left out: on creation the
     * server's default applies, on a change of product the account keeps
     * what it has.
     *
     * @return array<string, int|string|bool>
     *
     * @throws SettingError
     */
    public function limits(): array
    {
        $fields = [];

        foreach (self::OPTIONS as $key => [$kind, $option]) {
            $value = $this->values[$key];
            $name = $option['FriendlyName'];

            if ($kind === self::FLAG) {
                $fields[$key] = \in_array(strtolower($value), ['on', '1', 'yes', 'true'], true);

                continue;
            }

            if (!\in_array($kind, [self::SIZE, self::NUMBER, self::COUNT, self::AI, self::BUILDER, self::TOKENS], true) || $value === '') {
                continue;
            }

            $fields[$key] = match ($kind) {
                self::SIZE => self::isUnlimited($value) ? '' : $value,
                self::NUMBER => self::number($name, $value),
                self::COUNT => self::isUnlimited($value) ? '' : self::count($name, $value),
                self::BUILDER => self::builderAllowance($name, $value),
                self::TOKENS => self::tokens($name, $value),
                default => strtolower($value) === 'none' ? '' : Tokens::inNotation($value),
            };
        }

        foreach (self::FIELD_ONLY_LIMITS as $key => $kind) {
            $value = $this->values[$key];
            $name = self::FIELD_ONLY[$key];

            if ($value === '') {
                continue;
            }

            $fields[$key] = match ($kind) {
                self::NUMBER => self::number($name, $value),
                self::COUNT => self::isUnlimited($value) ? '' : self::count($name, $value),
                self::BANDWIDTH => self::bandwidth($name, $value),
                self::BANDWIDTH_ACTION => self::bandwidthAction($name, $value),
            };
        }

        return $fields;
    }

    /**
     * What an account create or a change of product sends for the
     * account's limits: the plan when the product names one, whose limits
     * the server gives the account, and none of the limits (the server
     * refuses a plan with limits beside it); else the limits.
     *
     * @return array<string, int|string|bool>
     *
     * @throws SettingError
     */
    public function accountLimits(): array
    {
        $plan = $this->plan();

        return $plan === null ? $this->limits() : ['plan' => $plan];
    }

    /**
     * The hosting plan the product names; null for none.
     */
    public function plan(): ?string
    {
        return $this->values['plan'] === '' ? null : $this->values['plan'];
    }

    /**
     * The provider's allowance and switches to send, as the admin API's
     * provider create and edit take them: the pools, the account limits as
     * the most it may give one account, the address group as the one its
     * accounts go on, the switches. A blank setting is left out, as for an
     * account; "unlimited" is "" (no limit) for every one of them.
     *
     * @return array<string, int|string|bool|list<string>>
     *
     * @throws SettingError
     */
    public function allowance(): array
    {
        $fields = [];

        foreach (self::CEILINGS + self::POOLS as $key => $field) {
            [$kind, $option] = self::OPTIONS[$key];
            $value = $this->values[$key];
            $name = $option['FriendlyName'];

            if ($kind === self::POOL_FLAG) {
                $fields[$field] = \in_array(strtolower($value), ['on', '1', 'yes', 'true'], true);

                continue;
            }

            if ($value === '') {
                continue;
            }

            if (self::isUnlimited($value)) {
                $fields[$field] = '';

                continue;
            }

            $fields[$field] = match ($kind) {
                self::NUMBER => self::number($name, $value),
                self::COUNT, self::POOL_COUNT => self::count($name, $value),
                default => $value,
            };
        }

        $fields['persistentServices'] = \in_array(strtolower($this->values['persistentServices']), ['on', '1', 'yes', 'true'], true);

        $ai = $this->values['aiRateLimit'];

        if (strtolower($ai) === 'none') {
            $fields['ai'] = false;
        } elseif ($ai !== '') {
            $fields['ai'] = true;
            $fields['maxAiRate'] = strtolower($ai) === 'default' ? '' : Tokens::inNotation($ai);
        }

        $staffAi = $this->values['resellerStaffAiRate'];

        if ($staffAi !== '') {
            if (self::isUnlimited($staffAi) || strtolower($staffAi) === 'default') {
                throw new SettingError(\sprintf('%s is "%s", which the server does not have: give a rate such as fixed:20M/P30D (20 MTOK in 30 days), "none" for no AI Assistant for its staff, or leave it blank.', self::FIELD_ONLY['resellerStaffAiRate'], $staffAi));
            }

            $fields['staffAiRate'] = strtolower($staffAi) === 'none' ? '' : Tokens::inNotation($staffAi);
        }

        $builder = $this->values['builderAllowance'];

        if ($builder !== '') {
            if (strtolower($builder) === 'none') {
                throw new SettingError('AI Site Builder allowance is "none", which a Reseller product does not take: its accounts have AI Site Builder when they have AI (set AI budget to "none" for neither). Give the largest allowance it may give one account, "unlimited", or leave it blank.');
            }

            $fields['maxBuilderAllowance'] = self::isUnlimited($builder) ? '' : self::builderAllowance('AI Site Builder allowance', $builder);
        }

        $tokens = $this->values['builderStartingCreditTokens'];

        if ($tokens !== '') {
            $fields['maxBuilderStartingCreditTokens'] = self::isUnlimited($tokens) ? '' : self::tokens(self::OPTIONS['builderStartingCreditTokens'][1]['FriendlyName'], $tokens);
        }

        if (($group = $this->ipAddressGroup()) !== null) {
            $fields['ipAddressGroups'] = [$group];
            $fields['defaultIpAddressGroup'] = $group;
        }

        return $fields + $this->switches();
    }

    /**
     * Whether the product is a reseller rather than an account. A product
     * saved before the setting existed has it blank: an account.
     */
    public function isReseller(): bool
    {
        return strcasecmp($this->values['productType'], self::TYPE_RESELLER) === 0;
    }

    /**
     * The position (`configoption<n>`) of a setting.
     */
    public static function position(string $key): int
    {
        $position = array_search($key, array_keys(self::OPTIONS), true);

        if (!\is_int($position)) {
            throw new \LogicException('No setting ' . $key);
        }

        return $position + 1;
    }

    public function ipAddressGroup(): ?string
    {
        return $this->values['ipAddressGroup'] === '' ? null : $this->values['ipAddressGroup'];
    }

    /**
     * The language a new account's control panel starts in, as the server
     * names it (`id_ID`); null for its provider's default.
     */
    public function locale(): ?string
    {
        return $this->values['locale'] === '' ? null : $this->values['locale'];
    }

    /**
     * The password unless the product chose the setup link: a product
     * saved before the setting existed has it blank.
     */
    public function handsOffPassword(): bool
    {
        return strcasecmp($this->values['credentialHandoff'], self::HANDOFF_SETUP_LINK) !== 0;
    }

    /**
     * The template of the setup email; blank for none.
     */
    public function setupEmail(): string
    {
        return $this->values['setupEmail'];
    }

    /**
     * Every switch, off when the product lists it; none when it is blank.
     *
     * @return array<string, bool>
     *
     * @throws SettingError
     */
    private function switches(): array
    {
        $value = $this->values['resellerSwitchesOff'];

        if ($value === '') {
            return [];
        }

        $off = strtolower($value) === 'none' ? [] : array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $s): bool => $s !== ''));
        $switches = [];

        $off = array_map(static fn (string $name): string => self::SWITCH_ALIASES[$name] ?? $name, $off);

        foreach ($off as $name) {
            if (!\in_array($name, self::SWITCH_NAMES, true)) {
                throw new SettingError(\sprintf('"Reseller: switched off" names "%s", which is not a switch: give some of %s, comma-separated, or "none".', $name, implode(', ', self::SWITCH_NAMES)));
            }
        }

        foreach (self::SWITCH_NAMES as $name) {
            $switches[$name] = !\in_array($name, $off, true);
        }

        return $switches;
    }

    private static function scalar(mixed $value): string
    {
        return \is_scalar($value) ? trim((string) $value) : '';
    }

    private static function isUnlimited(string $value): bool
    {
        return $value === '-1' || strtolower($value) === 'unlimited';
    }

    private static function number(string $name, string $value): int
    {
        if ($value === '-1') {
            throw new SettingError(\sprintf('%s is -1, but it has no "unlimited": give a number, or leave it blank for the server\'s default.', $name));
        }

        if (!ctype_digit($value) || (int) $value < 1) {
            throw new SettingError(\sprintf('%s is "%s": give a whole number above 0, or leave it blank for the server\'s default.', $name, $value));
        }

        return (int) $value;
    }

    /**
     * When a top-up's credits expire, an ISO 8601 time the product's
     * validity after `$now`; null when they never do (the setting is
     * blank).
     *
     * @throws SettingError
     */
    public function topUpExpiresAt(\DateTimeImmutable $now): ?string
    {
        $days = $this->values['builderTopUpDays'];

        if ($days === '') {
            return null;
        }

        if (!ctype_digit($days) || (int) $days < 1 || (int) $days > 36500) {
            throw new SettingError(\sprintf('AI Site Builder top-up validity is "%s": give the days a top-up\'s credits stay valid (such as 90), or leave it blank for credits that never expire.', $days));
        }

        return $now->setTimezone(new \DateTimeZone('UTC'))->modify('+' . $days . ' days')->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * The allowance as the account create and edit take it: "none" is ""
     * (no allowance); a notation, its amounts made whole tokens, is the
     * server's to check, as the AI budget's is. The server has no default allowance and no unlimited
     * one.
     */
    private static function builderAllowance(string $name, string $value): string
    {
        $lower = strtolower($value);

        if ($lower === 'none') {
            return '';
        }

        if ($lower === 'default' || self::isUnlimited($value)) {
            throw new SettingError(\sprintf('%s is "%s", which the server does not have: give windows such as fixed:4M/P30D (4 MTOK in 30 days), "none" for no allowance, or leave it blank.', $name, $value));
        }

        return Tokens::inNotation($value);
    }

    private static function tokens(string $name, string $value): int
    {
        $tokens = Tokens::parse($value);

        if ($tokens === null) {
            throw new SettingError(\sprintf('%s is "%s": give a whole number of tokens, such as 3M, 3 MTOK or 3000000 (0 for none), or leave it blank for the server\'s default.', $name, $value));
        }

        return $tokens;
    }

    private static function count(string $name, string $value): int
    {
        if (!ctype_digit($value)) {
            throw new SettingError(\sprintf('%s is "%s": give a whole number, "unlimited", or leave it blank for the server\'s default.', $name, $value));
        }

        return (int) $value;
    }

    /**
     * A bandwidth limit, which the server reads: here only what cannot be
     * one is refused, so that the order's error names the setting.
     *
     * @throws SettingError
     */
    private static function bandwidth(string $name, string $value): string
    {
        if (self::isUnlimited($value) || strtolower($value) === 'none') {
            return '';
        }

        if (preg_match('~^[^/\s]+/P[^/\s]+([/\s].*)?$~D', $value) !== 1) {
            throw new SettingError(\sprintf('%s is "%s": give an amount and a period, such as anchored:100G/P1M (100 GB each calendar month), "unlimited", or leave it blank for the server\'s default.', $name, $value));
        }

        return $value;
    }

    /**
     * @throws SettingError
     */
    private static function bandwidthAction(string $name, string $value): string
    {
        $action = strtolower($value);

        if (!\in_array($action, ['websites', 'notify'], true)) {
            throw new SettingError(\sprintf('%s is "%s": give "websites" (its websites stop) or "notify" (nothing stops), or leave it blank for the server\'s default.', $name, $value));
        }

        return $action;
    }
}
