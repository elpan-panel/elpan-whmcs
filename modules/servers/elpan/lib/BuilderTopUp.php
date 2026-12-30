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

use WHMCS\Database\Capsule;

/**
 * AI Site Builder top-ups (README.md, "AI Site Builder top-ups"): a product
 * addon whose name says "AI Site Builder" and an amount in tokens, such as
 * "3 MTOK AI Site Builder credits", gives the service's account credits of
 * that many tokens when it becomes active (hooks.php), or when an
 * administrator presses "Grant AI Site Builder top-ups" (topup.php).
 *
 * Each service addon (tblhostingaddons: the line WHMCS made for one order
 * of the addon) is granted once: its claim, a row in {@see self::TABLE}
 * keyed by its id, is taken before the server is asked, so a hook that
 * runs twice, a retried payment or a press of the button grants nothing
 * more. The claim goes again when the server refuses the grant.
 *
 * What the hooks need is here rather than in elpan.php, which WHMCS loads
 * itself: hooks.php loads only this and {@see ProductSettings}.
 */
final class BuilderTopUp
{
    public const TABLE = 'mod_elpan_builder_topups';

    /**
     * What the admin button and ModuleCustom name.
     */
    public const FUNCTION = 'GrantBuilderTopUps';

    /**
     * The tokens an addon of this name gives: a name with "AI Site Builder"
     * in it and an amount in tokens as the panel shows one ("3 MTOK AI Site
     * Builder credits", "AI Site Builder credits: 1.5 MTOK", "AI Site
     * Builder: 500 kTOK", "3,000,000 AI Site Builder tokens"). Null for any
     * other addon, and for a name that gives no unit ("300 AI Site Builder
     * credits"), which {@see self::lacksAmount()} tells.
     */
    public static function tokensInName(string $name): ?int
    {
        if (stripos($name, 'site builder') === false) {
            return null;
        }

        if (preg_match('/(?<![\d,.])(\d{1,3}(?:,\d{3})+|\d+(?:\.\d+)?)\s*(?:([kmg])?tok\b|(?:(?:ai\s+)?site\s+builder\s+)?tokens?\b)/i', $name, $m) !== 1) {
            return null;
        }

        $tokens = Tokens::parse($m[1] . ($m[2] ?? '') . ' TOK');

        return $tokens !== null && $tokens > 0 ? $tokens : null;
    }

    /**
     * Whether a name looks like a top-up's but says no amount in tokens:
     * "AI Site Builder" and credits or tokens, as "300 AI Site Builder
     * credits". Such an addon is granted nothing, and the hook says why.
     */
    public static function lacksAmount(string $name): bool
    {
        return self::tokensInName($name) === null
            && stripos($name, 'site builder') !== false
            && preg_match('/\b(?:credits?|tokens?|[kmg]?tok)\b/i', $name) === 1;
    }

    /**
     * The hook on an addon that becomes active: AddonActivation (on payment
     * or the order's acceptance) and AddonActivated (on any change to
     * Active, as an administrator's). A top-up addon of an Elpan Account
     * service not granted yet has its tokens granted through WHMCS's
     * ModuleCustom, which runs {@see self::FUNCTION} with the service's
     * module parameters. A failure goes to the activity log with what to do.
     *
     * @param array<mixed> $vars the hook's: id (tblhostingaddons), serviceid, addonid (tbladdons)
     */
    public static function onAddonActive(array $vars): void
    {
        $serviceId = self::int($vars['serviceid'] ?? null);
        $id = self::int($vars['id'] ?? null);
        $name = self::addonName(self::int($vars['addonid'] ?? null));

        if ($serviceId <= 0 || stripos($name, 'site builder') === false || !self::serviceIsAccount($serviceId)) {
            return;
        }

        if (self::lacksAmount($name)) {
            logActivity(\sprintf('Elpan: "%s" (addon #%d) of service #%d was granted nothing: its name gives no amount in tokens. Name the addon with one, such as "3 MTOK AI Site Builder credits", then press "Grant AI Site Builder top-ups" on the service.', $name, $id, $serviceId));

            return;
        }

        if (self::tokensInName($name) === null) {
            return;
        }

        if (Capsule::schema()->hasTable(self::TABLE) && self::claimed($id)) {
            return;
        }

        $result = localAPI('ModuleCustom', ['serviceid' => $serviceId, 'func_name' => self::FUNCTION]);

        if (($result['result'] ?? null) !== 'success') {
            $message = \is_string($result['message'] ?? null) ? $result['message'] : 'no reason given';

            logActivity(\sprintf('Elpan: the AI Site Builder credits of "%s" (addon #%d) were not granted to service #%d: %s', $name, $id, $serviceId, $message));
        }
    }

    /**
     * The service's active top-up addons not granted yet: addon id =>
     * [its name, its tokens].
     *
     * @return array<int, array{string, int}>
     */
    public static function pending(int $serviceId): array
    {
        $pending = [];
        $rows = Capsule::table('tblhostingaddons')
            ->where('hostingid', $serviceId)
            ->where('status', 'Active')
            ->get(['id', 'addonid']);

        foreach ($rows as $row) {
            $vars = get_object_vars($row);
            $id = self::int($vars['id'] ?? null);
            $name = self::addonName(self::int($vars['addonid'] ?? null));
            $tokens = self::tokensInName($name);

            if ($tokens !== null && !self::claimed($id)) {
                $pending[$id] = [$name, $tokens];
            }
        }

        return $pending;
    }

    /**
     * Takes the claim of a service addon. False when it was taken already,
     * by an earlier grant or by a run at the same time.
     *
     * @throws \RuntimeException when the claim could not be recorded
     */
    public static function claim(int $id, int $serviceId, string $username, int $tokens, ?string $expiresAt): bool
    {
        try {
            Capsule::table(self::TABLE)->insert([
                'addon_id' => $id,
                'service_id' => $serviceId,
                'username' => $username,
                'tokens' => $tokens,
                'expires_at' => $expiresAt ?? '',
                'grant_id' => '',
            ]);
        } catch (\Exception $e) {
            if (self::claimed($id)) {
                return false;
            }

            throw new \RuntimeException($e->getMessage(), 0, $e);
        }

        return true;
    }

    /**
     * Records the grant the server made for a claim.
     */
    public static function granted(int $id, string $grantId): void
    {
        Capsule::table(self::TABLE)->where('addon_id', $id)->update([
            'grant_id' => $grantId,
            'granted_at' => Capsule::raw('now()'),
        ]);
    }

    /**
     * Lets a claim go: the server did not grant it.
     */
    public static function release(int $id): void
    {
        Capsule::table(self::TABLE)->where('addon_id', $id)->delete();
    }

    public static function claimed(int $id): bool
    {
        return Capsule::table(self::TABLE)->where('addon_id', $id)->exists();
    }

    /**
     * The table of the claims, made the first time a top-up is granted.
     */
    public static function ensureTable(): void
    {
        $schema = Capsule::schema();

        if ($schema->hasTable(self::TABLE)) {
            return;
        }

        $schema->create(self::TABLE, static function (\Illuminate\Database\Schema\Blueprint $table): void {
            $table->unsignedInteger('addon_id')->primary();
            $table->unsignedInteger('service_id');
            $table->string('username', 64);
            $table->unsignedBigInteger('tokens');
            $table->string('expires_at', 32);
            $table->string('grant_id', 64);
            $table->timestamp('granted_at')->nullable();
        });
    }

    /**
     * Whether the service is an Elpan Account product's (not a Reseller
     * product's, not another module's).
     */
    private static function serviceIsAccount(int $serviceId): bool
    {
        $type = 'configoption' . ProductSettings::position('productType');

        foreach (Capsule::table('tblhosting')->where('id', $serviceId)->get(['id', 'packageid']) as $service) {
            $product = self::int(get_object_vars($service)['packageid'] ?? null);

            foreach (Capsule::table('tblproducts')->where('id', $product)->get(['id', 'servertype', $type]) as $row) {
                $vars = get_object_vars($row);

                return ($vars['servertype'] ?? null) === 'elpan'
                    && strcasecmp(self::string($vars[$type] ?? null), ProductSettings::TYPE_RESELLER) !== 0;
            }
        }

        return false;
    }

    /**
     * A predefined addon's name (tbladdons); blank when there is none.
     */
    private static function addonName(int $addonId): string
    {
        foreach (Capsule::table('tbladdons')->where('id', $addonId)->get(['id', 'name']) as $addon) {
            return self::string(get_object_vars($addon)['name'] ?? null);
        }

        return '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function string(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
