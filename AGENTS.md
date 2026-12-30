# elpan-whmcs

The Elpan provisioning module for WHMCS: `modules/servers/elpan/`, PHP
functions WHMCS calls (`elpan_CreateAccount` …) and a small client of the
server API (`/api/v1`). README.md is its documentation and must stay true;
the server's side is elpan-docs-admin `docs/integrations/billing-systems.md`,
and the two must agree. The work that brought it here is elpan-issues
`plans/whmcs-module.md`.

## The API

The contract is the server's admin API, nowhere else: the OpenAPI document
the server serves (`/api/docs.json` on its admin host), which comes from
elpan-panel `packages/app-admin/src/Controller/Api/V1/` and the operations'
DTOs in `packages/app-admin/src/Operation/` (`Account/AccountLimitsInput.php`
says what `""`, `"default"` and a missing field mean). When the module and
the API disagree, find out which is wrong; a change the API needs is
elpan-panel's, made there first.

## Rules

- **The module settings keep their positions.** WHMCS gives them to the
  module as `configoption1` … by position, so `ProductSettings::OPTIONS` is
  append-only: never reorder, rename or remove one, or every existing
  product reads the wrong value. `ModuleTest` pins the order.
- **PHP 8.1** is the floor (the WHMCS it runs in decides the PHP); PHPStan
  runs with `phpVersion: 80100`. No syntax or function newer than 8.1.
- **No runtime dependencies**: `modules/servers/elpan/` is the whole
  module, copied into WHMCS as it is. Composer is for the development
  tools only.
- **WHMCS's conventions first**: the password hand-off and the welcome
  email's merge fields by default, `whmcs.json` and `logo.png` as in
  WHMCS's sample module. Operators expect what every panel's module does;
  Elpan's own ways (the setup link) are a product's choice, not the default.
- **Secrets stay out of logs**: the key, passwords, setup links, PINs and
  impersonation URLs are masked in `logModuleCall` (`elpan_request`). A new
  response field that is a credential gets masked with it.
- **Always HTTPS, always verified**: the key is a bearer token. The only
  other base URL is the tests' (`ELPAN_WHMCS_API_BASE`, which WHMCS never
  defines).
- **Every failure message says what is wrong and what to do**, and a
  refusal from the server is passed on as the server gave it.
- An impersonation (a WHMCS administrator's single sign-on) is never given
  to a customer: the customer gets the account panel's sign-in page.
- `make check` (php -l, PHPStan at level max, PHPUnit) passes before a
  commit. The tests use the fake server (`tests/fake-api/`, `php -S` on
  loopback) and the WHMCS fakes (`tests/stubs/whmcs.php`), never a real
  server or WHMCS; a new WHMCS function or table the module uses gets its
  fake there.
- Pushing, and publishing a release archive (`make dist`), leave this
  machine and need the user's go-ahead.
