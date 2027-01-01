# elpan-whmcs

The Elpan provisioning module for WHMCS. WHMCS creates an Elpan account
when an order is paid, changes its limits with the product, suspends it
when an invoice is overdue and terminates it when the service is
cancelled. It gives the account AI Site Builder's allowance and starting
credits, and sells top-ups of credits as a product addon
([AI Site Builder](#ai-site-builder)). A product can be a reseller instead: the
module then provisions an Elpan provider (Elpan's word for a reseller),
its allowance and its first staff user ([Reseller products](#reseller-products)). It talks to the server's API
(`/api/v1`) with a server API key; nothing is installed on the Elpan
server.

The server's side is the fleet manager documentation's
[Billing systems](https://elpan.io/docs/fleet/billing-systems)
page: the admin user and the key the module needs, and the API operations
it calls.

## Requirements

- WHMCS 8.13 on PHP 8.1 or later, or WHMCS 9 (which needs PHP 8.2), with
  the curl extension.
- An Elpan server that WHMCS reaches over HTTPS, with a certificate WHMCS
  trusts.
- A server API key with the `all:readwrite` scope.

## Install

Unpack the release archive (`make dist`) in WHMCS's root directory, or
copy `modules/servers/elpan/` to `modules/servers/elpan/` there. Upgrading
is the same; remove what an older version left there first (it had
`login.php`, `clientarea.tpl` and `controlpanel.tpl`, none of which this
version uses).

The module has a `hooks.php` (the [top-ups](#ai-site-builder-top-ups)),
which WHMCS loads from the module's directory by itself. WHMCS detects a
module's hooks when the module is activated: after upgrading from a
version without it, if a paid top-up is not granted, save one of the
Elpan servers (**System Settings › Servers**) and use the service's
**Grant AI Site Builder top-ups** button.

## Connect a server

On the Elpan server, as root:

```bash
elpanctl server admin-user create whmcs
elpanctl server api-key create whmcs whmcs --scope=all:readwrite
```

The second command prints the key, `espat_…`, once. An admin user of its
own keeps WHMCS's actions apart from yours, and deleting that user revokes
its keys.

In WHMCS, **System Settings › Servers › Add New Server**:

| Field | Value |
| --- | --- |
| Module | Elpan |
| Hostname | the server's hostname, such as `server.example.net` (the API is at `https://<hostname>/api/v1`) |
| Access Hash | the key, `espat_…` |
| Username, Password | unused |
| Port | blank, or the port when it is not 443 |

**Test Connection** asks the server's `ping` with the key. The module
always uses HTTPS and checks the certificate, whatever the server's
"Secure" box says.

### A provider's own WHMCS

A provider sells its accounts from a WHMCS of its own with the same
module and an **Account** product. Its server in WHMCS is the provider
panel, `https://provider.<server>/`: the Hostname is
`provider.server.example.net` (the API is at
`https://provider.server.example.net/api/v1`), and the Access Hash a
provider API key, `erpat_…`, made on the provider panel's API Keys page
with the read-write scope (the operator must allow the provider API
keys). Test Connection names the provider and its staff user.

Create, Change Package, Change Password, Suspend, Unsuspend, Terminate,
Restore, Send setup link, both single sign-ons, the usage import and
Server Sync work as on the operator's own server, on the provider's
accounts only: a limit beyond the provider's allowance or its
per-account ceilings, or an IP address group it may not use, is refused
with the server's 422. Three things are not there:

- adding a domain to an existing account, which is the operator's. An
  Elpan server new enough to have providers takes the order's domain with
  the account, so the module does not need it; if a create reply ever
  lacks the domain and the second request is refused with 403 or 404, the
  module reads the account back and is content when the domain is on it.
- a Reseller product: providers are the operator's to create.
- [AI Site Builder top-ups](#ai-site-builder-top-ups): credits are granted
  through the operator's API only (the operator pays for them), so a
  top-up addon on a provider's WHMCS is refused and stays ungranted. The
  allowance and the starting credits of an Account product work, within
  the provider's ceilings.

### The operator's own accounts with a provider key

Every account on an Elpan server belongs to a provider; the operator's
own customers belong to the server's default provider (`server`). An
Account product on the operator's server may therefore use that
provider's API key instead of a server API key: the Hostname is
`provider.<server>`, the Access Hash an `erpat_…` key made by one of the
default provider's staff users. The key reaches that provider's accounts
and nothing else on the server, and the module works as it does on a
provider's own WHMCS (above), with the same three things missing. A
Reseller product still needs the server API key.

## Products

A product of the type **Shared Hosting** with the module **Elpan** has these
module settings. A blank one leaves the value to the server: its default
when the account is created, what the account already has when the
product changes. **Product type** chooses what the product is: an
**Account** (the default, and what a product saved before the setting
reads as) or a **Reseller** ([Reseller products](#reseller-products)).

| Setting | What |
| --- | --- |
| Storage limit | Disk space, such as `10Gi` ([sizes](#sizes)); `unlimited` for no limit. |
| Process limit | Processes the account may run. |
| Memory limit | Such as `2Gi`; `unlimited` for no limit. |
| CPU quota | Percent of one core: `100` is one core. |
| I/O weight | Share of disk I/O, 10 to 1000. |
| Persistent services | The account's services keep running without a session. |
| AI budget | The AI cost budget in rate limit notation, in [tokens](#tokens) (`fixed:5M/PT6H` is 5 MTOK, $5, in 6 hours); `default` for the server's; `none` for no AI. |
| Domain limit | Domains the holder may have for them to add one more; `0` for none, which also keeps them from removing one; `unlimited`. |
| Mailing list limit | Mailing lists; `0` for none; `unlimited`. |
| Webhook endpoint limit | Webhook endpoints; `0` turns webhooks off; `unlimited`. |
| IP address group | The id of the shared IP address group the account's sites are served on (`elpanctl ip-address-group list`). Applies when the account is created. |
| Credential hand-off | **Password** (the default) or **Setup link**, below. |
| Setup email | With the setup link: the product email template that carries it; `Elpan Account Setup` by default. |
| Product type | **Account** (the default) or **Reseller**. |
| Reseller: … | A Reseller product's pools and switches, below; an Account product ignores them. |
| Plan | A hosting plan on the server, by name (`elpanctl plan list`; with a provider's key, one of the reseller's plans or one the server offers it). The account takes every limit of the plan and follows it when the plan changes; the limits above are then not sent. Blank: the limits above. A Reseller product ignores it. |
| AI Site Builder allowance | AI Site Builder's subscription in rate limit notation, amounts in [tokens](#tokens): `fixed:4M/P30D` (4 MTOK in 30 days from the first use), `anchored:4M/P1M` (each calendar month), `4M/P30D` (in any 30 days), `200k/PT1H/4M` (4 MTOK saved up, 200 kTOK more each hour); `none` for no allowance. [AI Site Builder](#ai-site-builder). |
| AI Site Builder starting credits (tokens) | Credits the account is given once, in [tokens](#tokens), such as `3M`; `0` for none. |
| AI Site Builder top-up validity | Days a [top-up](#ai-site-builder-top-ups)'s credits stay valid, `90` by default; blank: they never expire. |

The process limit, CPU quota and I/O weight have no "unlimited"; `-1`
there is refused before anything is sent. In the others `-1` means
`unlimited`, as it did in older versions of the module.

[Limits](https://elpan.io/docs/admin/accounts/limits) explains each limit
and the server's defaults.

### Sizes

`Gi` is 2³⁰ bytes and `G` is 1,000,000,000, and the same for `Ki`, `Mi` and
`Ti` against `K`, `M` and `T`: `10Gi` is 7 % more than `10G`. This is how the
server reads and writes sizes. A server from before it knew `Gi` that way takes
both as 2³⁰, so `10Gi` means the same on every server.

### Plans

A product with a **Plan** puts its accounts on that hosting plan: Create
and Change Package send the plan's name and none of the limits (the
server refuses a plan with limits beside it), and when the plan changes on
the server, its accounts change with it. Change the plan's limits on the
server, not the product's. A product without a plan sends its limits as
before; an account on a plan that is sent a limit different from the
plan's leaves the plan and keeps the limits it then has. Moving a service
to a product with another plan moves the account to that plan.

How many git servers and mailboxes an account may have are limits of the
hosting plan alone: WHMCS keeps 24 settings for a product and all are used.
An account of a product without a plan has no git server until the server
gives it some (`gitServiceLimit`, 0 by default), and may have any number of
mailboxes until the server limits them (`mailboxLimit`).

App servers no longer come with persistent services: an account needs a
limit of its own for them, 0 by default. A product without a plan gives it
as the product custom field `override_appServerLimit` or a configurable
option `appServerLimit` (a whole number, `0` for none, `unlimited`). With
`appIdleMinutes`, given in the same way, an app stops after that many
minutes without a request, 1 to 1440, 10 by default.

A product without a plan gives a bandwidth limit in the same way:
`bandwidthLimit`, in bytes in rate limit notation (`anchored:100G/P1M` is 100 GB
each calendar month, UTC, `100G/P1M` 100 GB in any month; `unlimited` for
none), and `bandwidthAction`, what happens when it is used up: `websites`
(the account's websites stop until there is more) or `notify` (the account is
told and nothing stops).

### Per-service overrides and configurable options

A product custom field named `override_<setting>`, such as
`override_storageLimit` or `override_aiRateLimit`, overrides the product's
setting for a service when it is not empty. Make it **Admin Only** so the
customer cannot set it. The names are `storageLimit`, `processLimit`,
`memoryLimit`, `cpuQuota`, `ioWeight`, `persistentServices`,
`aiRateLimit`, `dnsZoneLimit`, `mailingListLimit`, `webhookEndpointLimit`,
`ipAddressGroup`, `credentialHandoff`, `setupEmail`, `resellerAccounts`,
`resellerStorage`, `resellerDomains`, `resellerMailboxes`,
`resellerOverselling`, `resellerSwitchesOff`, `resellerStaffAiRate`, `plan`,
`builderAllowance`, `builderStartingCreditTokens`, `appServerLimit`,
`appIdleMinutes`, `bandwidthLimit`, `bandwidthAction` and `locale`.
`resellerStaffAiRate` and the last five have
no module setting: a custom field or a configurable option is the only way
to give them.

A limit can also be what the customer orders: a configurable option
whose name is the setting's (`storageLimit`, or `storageLimit|Disk space`
to show another name), with the value in its sub-option's name
(`20Gi|20 GB`) or its quantity, sets it for the service when it is not
empty. A configurable option `plan` lets the customer choose the plan
(`Business 20|Business`). The override field wins over it. `credentialHandoff`,
`setupEmail` and `ipAddressGroup` are not taken from configurable
options, and **Product type** and **AI Site Builder top-up validity** from
neither.

### The language of an account

`locale` is the language that a new account's control panel starts in, as a
code such as `en_001` (English), `de_DE`, `ms_MY`, `vi_VN` or `pt_BR`. To
let the customer choose, make a configurable option `locale` with a
sub-option for each language you offer (`de_DE|Deutsch`). Without
it, the account starts in the provider's language, which the provider's
staff set on the **Brand** page of the provider panel. It applies when the
account is created; the holder can choose another language. A code the
server does not have is refused, and nothing is created.

## What each action does to an account

| WHMCS | Elpan |
| --- | --- |
| Create | Creates the account with the product's limits, or on its plan, and the order's domain, which gets everything an added domain gets (the zone, sign-in, mail access, mail and the website), and gives it the service's password (or sends a setup link, below). A server before elpan-panel 1.1.190 takes the domain in a second request. |
| Suspend, Unsuspend | Suspends the account (sign-in, mail, FTP, websites and databases stop; nothing is deleted) and takes it back. |
| Terminate | Terminates the account: it is disabled and marked for deletion. The server deletes it once its grace period has passed, if its purges run automatically; otherwise an administrator does. |
| Change Package | Sends the new product's limits, or its plan. |
| Change Password | Sets the account's password. Refused while it is suspended. |
| Log in to Elpan | For a WHMCS administrator: signs in to the account panel as the account. The account's records show it as an impersonation, as they do for one from the admin app. For the customer: opens the account panel's sign-in page, where they sign in with their own password; the server has no sign-in on the customer's behalf other than an impersonation. |
| Send setup link (admin button) | Issues a new setup link and sends it by the setup email. The account's password stops working and its sessions end. |
| Restore terminated account (admin button) | Takes back a terminated account before it is deleted. It comes back suspended: set the service to Suspended in WHMCS, then Unsuspend it. |
| An AI Site Builder top-up addon becomes active | Gives the account the addon's tokens as credits, once ([AI Site Builder top-ups](#ai-site-builder-top-ups)). |
| Grant AI Site Builder top-ups (admin button) | Gives the tokens of each of the service's active top-up addons that has not had them: after a failure, or for one added by hand. |
| Server Sync (Utilities › Server Sync) | Lists the server's accounts that are not being deleted, by username, with their first domain and shared address, to import into WHMCS. |
| Usage update (daily cron) | Records each account's storage use and limit, and its bandwidth of the calendar month (UTC), so WHMCS's usage figures and its overage billing work. The bandwidth is incoming and outgoing together, or one of them, as the server is set (`elpanctl server edit --bandwidth-direction`, or the admin app's Bandwidth page). The bandwidth limit is recorded beside it when it is one of a month, whichever day it starts on (`anchored:100G/P1M`, `anchored:100G/P1M/15th (Asia/Jakarta)`, `100G/P1M`), and 0, no limit, otherwise; what is billed over it is the product's overage settings in WHMCS. |

### The username

The account is created with the service's username when Elpan takes it (a
lowercase letter, then up to 15 lowercase letters and digits); otherwise
the module makes one from the service id, such as `u1234abcdefg`, and
writes it to the service. Elpan never reuses a username: one that belonged
to a deleted account is refused, and the service needs another.

### Credential hand-off

With **Password**, the default, the account gets the password WHMCS made
for the service, and the product's welcome email carries it
(`{$service_username}`, `{$service_password}`), as with any other panel.

With **Setup link**, the module sends the setup email instead: a
single-use link where the holder sets their own password, and a PIN for a
hand-off over the phone. Take `{$service_password}` out of the product's
welcome email then: the account does not have that password.

If the account was created but the hand-off or the domain failed, Create
says so and leaves the service Pending. Do not run Create again (the
username is taken): fix the cause, use **Send setup link** or **Change
Password**, or add the domain on the server, and set the service Active.

### The setup email

For a product that hands off a setup link, and for **Send setup link**:
create a product email template (**System Settings › Email Templates ›
Create New Email Template**, type **Product/Service**) named as the
product's Setup email setting, `Elpan Account Setup` by default. Create
refuses, and creates nothing, while the template is missing. Besides
WHMCS's own merge fields, it has:

| Merge field | What |
| --- | --- |
| `{$elpan_username}` | The account's username. |
| `{$elpan_setup_url}` | The single-use setup link. |
| `{$elpan_setup_claim_url}` | The page where the holder enters the username and the PIN instead, as for a hand-off over the phone. |
| `{$elpan_setup_pin}` | The PIN. |
| `{$elpan_setup_expires}` | When the link and the PIN expire (ISO 8601). |

For example:

```
Subject: Your hosting account is ready

Dear {$client_name},

Your hosting account for {$service_domain} is ready. Your username is
{$elpan_username}. Choose your password here:

{$elpan_setup_url}

The link works once, until {$elpan_setup_expires}. If it does not open,
go to {$elpan_setup_claim_url} and enter your username and this PIN:
{$elpan_setup_pin}
```

## Reseller products

A product whose **Product type** is **Reseller** provisions an Elpan
provider, Elpan's word for a reseller: a party that runs hosting accounts
from the server in its own name, from the provider panel at
`https://provider.<server>/`, within the allowance the operator gives it
(the admin documentation's Hosting providers pages). Its server in WHMCS is the operator's, with the server API key,
as for an Account product. WHMCS's product type **Reseller Account** fits
it, but it is the module setting that decides.

### Its settings

The account limits are read as the most the provider may give one of its
accounts (its per-account ceilings), and the `Reseller: …` settings are
its pools and switches. `unlimited` is no limit in every one of them; a
blank one is left to the server, as for an account (no limit when the
provider is created, unchanged on Change Package).

| Setting | For a provider |
| --- | --- |
| Storage limit, Process limit, Memory limit, CPU quota, I/O weight, Domain limit, Mailing list limit, Webhook endpoint limit | The most it may give one account (`maxStorage`, `maxProcessLimit`, `maxMemory`, `maxCpuQuota`, `maxIoWeight`, `maxDomainLimit`, `maxMailingLists`, `maxWebhookEndpoints`). |
| Persistent services | Whether it may give its accounts persistent services. |
| AI budget | `none`: its accounts get no AI. A rate: they may, up to it. `default`: they may, with no ceiling. AI Site Builder goes with it: an account that may not have AI has no AI Site Builder. |
| `resellerStaffAiRate` | The budget of the AI Assistant in the provider panel, shared by the provider's staff, as a rate in tokens (`fixed:20M/P30D`); `none`: its staff have no assistant. Blank: left to the server, which gives a new provider none. WHMCS has no module setting left for it: give it as the product custom field `override_resellerStaffAiRate` or a configurable option of that name. |
| AI Site Builder allowance | The largest allowance it may give one account (`maxBuilderAllowance`, compared by what it gives in the long run); `unlimited`: no ceiling. `none` is refused: the AI budget's `none` is how a provider's accounts go without. |
| AI Site Builder starting credits (tokens) | The most starting credits it may give one account, in tokens (`maxBuilderStartingCreditTokens`); `unlimited`: no ceiling. |
| IP address group | The one group its accounts go on: its allowed groups and its default. Blank: any of the server's, and the server's default. |
| Credential hand-off, Setup email | For its first staff user, as for an account above. |
| Reseller: accounts | Accounts it may own, whatever their status. |
| Reseller: storage | Such as `500Gi`: the sum of its accounts' storage limits (an account without one is refused), or with overselling the storage they use. |
| Reseller: domains | Domains on all its accounts together. |
| Reseller: mailboxes | Mailboxes on all its accounts together. |
| Reseller: overselling | Count the storage by use rather than by the accounts' limits; an account may then have any storage limit up to the ceiling. |
| Reseller: switched off | What it may not do, comma-separated: `ownPlans`, `offeredPlans`, `signInAsAccounts`, `ownHostnames`, `apiKeys` (its own plans, the plans other providers offer, the server's default provider's among them (`operatorPlans`, the old name, is read as `offeredPlans`), signing in as its accounts, its own panel hostnames and nameservers, API keys). `none`: all on. Blank: left to the server, which has them all on for a new provider. |

The defaults the module gives a new product (1Gi storage and memory, 64
processes, one core) are an account's; for a provider they would be its
ceilings, so set them to what the provider may give.

### What each action does to a provider

| WHMCS | Elpan |
| --- | --- |
| Create | Creates the provider with the product's allowance and its first staff user, and gives the staff user the service's password (or sends a setup link with the setup email, whose `{$elpan_username}` is the staff user's username and whose link opens the provider panel). |
| Change Package | Sends the product's allowance; a blank setting is not sent. |
| Suspend | Suspends the provider with the reason WHMCS gives (such as `Overdue on Payment`): its staff cannot sign in, its API keys are refused, and each of its accounts is held suspended. Nothing is deleted. |
| Unsuspend | Lifts that suspension and the hold it placed on the accounts; an account suspended for another reason, by the operator or by the provider, stays suspended. |
| Terminate | Ends the provider for good: its staff users are removed and its name is never given again. Refused while it owns accounts, below. |
| Change Password | Sets the staff user's password. |
| Send setup link (admin button) | Takes the staff user's credentials away and sends a new setup link with the setup email. |
| Restore terminated account (admin button) | Refused: a terminated provider does not come back. |
| Log in to Elpan | For a WHMCS administrator: signs in to the provider panel as the staff user, which their records show (`POST /api/v1/providers/{name}/users/{username}/impersonations`). A server from before the providers answers 404, and the module says to use **Sign in as** on the provider's Staff users tab in the admin app instead. For the customer: opens the provider panel's sign-in page (the server's `providerUrl`, or `https://provider.<server>/` when it names none), never an impersonation. |
| Usage update (daily cron) | Records the storage the provider's accounts use and its storage allowance, as WHMCS's disk usage and limit, and its accounts' bandwidth of the month together with its monthly bandwidth allowance. Its accounts, domains and mailboxes are on the provider's page in the admin app and on its own home page; WHMCS has no figures to keep them in. |
| Server Sync | Lists accounts, not providers. |

### Terminate while the provider owns accounts

The server refuses to terminate a provider that still owns accounts, and
the module passes the refusal on, adding what to do:

```
Elpan answered 409: The provider still owns 3 accounts. Move them or terminate them first.
Nothing was terminated. In Elpan's admin app, open Hosting Providers › tambora › Accounts
and move its accounts to another owner or terminate them, then run Terminate again.
```

Terminating every account of a provider because of one unpaid invoice
would take its customers down; the operator chooses, in the admin app
(or `elpanctl provider accounts move|terminate`), whether they move to
another provider or are terminated. The service stays
as it was until Terminate runs again.

### The provider's name

The service's username is the provider's name and its first staff
user's username. Elpan takes a provider name of a lowercase letter, then
up to 31 lowercase letters, digits and hyphens, not ending with a hyphen
(`tambora`, `tambora-supply`). Create makes it from the service's
username: lowercased, every run of other characters a hyphen
(`Tambora_Supply` → `tambora-supply`), anything before the first letter
dropped, cut to 32 characters. A username with no letter gives way to the
first label of the service's domain (`palawan-hosting.test` →
`palawan-hosting`), then to `r` and the service id (`r1234`). When the name
is not the username, Create writes it to the service, as WHMCS's
username, so every later action finds the provider by it; do not change
the service's username afterwards. A name, like an account's username,
is never given again: one that is taken is refused, and the service
needs another username.

The username, not the domain, comes first because it is what WHMCS shows
and what the welcome email gives (`{$service_username}`), and the staff
user signs in with it.

## AI Site Builder

AI Site Builder, in the account panel, builds a site from what the holder
describes, with the operator's AI model. What it spends is metered in
[tokens](#tokens). The holder sees tokens, never dollars. An account gets
AI Site Builder from an allowance, credits, or both; with neither it has
none (its menu entry stays and says so).

- **The allowance** is the subscription: one or more windows or token
  buckets, in the rate limit notation the AI budget uses, with amounts
  in tokens. `fixed:1.5M/PT5H,fixed:6M/P7D`
  (`fixed:1500000/PT5H,fixed:6000000/P7D`) is 1.5 MTOK in five hours and
  6 MTOK in seven days: a fixed window opens at the first use and is whole
  again when it ends. `6M/P7D` is a sliding window, 6 MTOK in any seven
  days; `200k/PT1H/4M` a token bucket, 4 MTOK saved up and 200 kTOK more
  each hour. A spend counts in every part, and the allowance is used up
  when any one of them is. A change
  of the setting (Change Package) never resets what the windows have
  used: raised, it gives more room in the same window; lowered, less.
  Only the server resets them (`elpanctl account site-builder reset`).
- **Credits** are a prepaid balance of tokens, spent once the allowance is
  used up or when there is none. They come as grants: the starting credits, a
  [top-up](#ai-site-builder-top-ups), or one given by hand (`elpanctl account
  site-builder grant`). Those that expire first are spent first.
- **The starting credits are given once per account**, a grant of the
  server's: when the account is created, or at the first Change Package
  (or plan change on the server) that sets them above 0. Changing the
  product does not take credits back, and a move to a product with more
  starting credits gives nothing more to an account that had them; sell
  more as a top-up. A product that sets `0` stops a new account having
  them; one that had them keeps what is left.
- On a [plan](#plans), the plan's AI Site Builder allowance and starting
  credits apply, as its other limits do; the product's are not sent.

The module checks the settings' keywords (`none`, an amount of tokens)
and leaves the notation to the server, which refuses one it cannot read
and says why, as it does for the AI budget.

### Tokens

Every AI amount is a whole number of **tokens**: 1 MTOK (1,000,000 tokens)
is $1 of model cost, at the prices the operator gives its model aliases.
The panel shows them as `500 TOK`, `1.5 kTOK`, `2.6 MTOK`. Credits are the
name of the prepaid balance, not a unit: "300 credits" is no amount.

The module's settings take an amount as the panel shows it, or shorter,
and send the whole number: `3000000`, `3,000,000`, `3M` and `3 MTOK` are
the same, `500k` and `500 kTOK` are 500,000, `1.5M` is 1,500,000 (`k`,
`M`, `G`, in any case; a decimal point, never a decimal comma). In the AI
budget and the allowance that goes for each window's amount
(`fixed:1.5M/PT5H` is sent as `fixed:1500000/PT5H`), and for a token
bucket's refill and burst (`200k/PT1H/4M` is sent as
`200000/PT1H/4000000`). An amount that is not
a whole number of tokens (`1.5`) is refused before anything is sent.

### Offers

What an operator sells, as product settings, with the worst case it
costs the operator (estimates, on a Sonnet-class builder model):

| Offer | AI Site Builder allowance | Starting credits (tokens) | What the holder gets | Worst case |
| --- | --- | --- | --- | --- |
| A site with every plan (credits only) | `none` | `3M` | one five-page site and about ten changes; more by top-up | $3, once, only from accounts that use it |
| A subscription, about $5 a month | `fixed:4M/P30D` (4 MTOK in 30 days) | blank or `0` | a site kept current, or a new one each month | $4 in 30 days |
| A subscription with a session window, for agencies | `fixed:1.5M/PT5H,fixed:6M/P7D` (1.5 MTOK in five hours, 6 MTOK in seven days) | blank or `0` | work most days, never a week's worth in one afternoon | about $26 a month |
| Top-ups: 3 MTOK for about $5 | an addon, [below](#ai-site-builder-top-ups), valid 90 days | | what the allowance did not cover | $3 a top-up |

Two rules for sizing an allowance:

- **The longest window is the monthly cost.** The worst case in a month
  is its amount times 30 days over its length: 6 MTOK in seven days
  is 6 × 30 / 7 ≈ 25.7 MTOK, about $26. A shorter window in front
  of it spreads the use; it does not cap the bill.
- **A window smaller than a first version builds nothing.** A first
  version takes 600 kTOK–2 MTOK. A small weekly window needs starting
  credits beside it, or the first site cannot be made.

### AI Site Builder top-ups

A top-up is sold the way WHMCS sells a one-off extra on a service: a
**product addon** with the billing cycle **One Time**, which the holder
orders from the client area (the service's addons, or with the product)
and pays on its invoice. When the addon becomes active, the module's hook
gives the account its tokens as credits, a `top_up` grant that expires after the
product's **AI Site Builder top-up validity** (90 days by default).

To sell one, in **System Settings › Products/Services › Product Addons ›
Create a New Addon**:

| Field | Value |
| --- | --- |
| Name | "AI Site Builder" and an amount in [tokens](#tokens), as the panel shows one: `3 MTOK AI Site Builder credits`, `AI Site Builder credits: 1.5 MTOK`, `AI Site Builder: 500 kTOK` (or `3,000,000 AI Site Builder tokens`). The name is how the module knows the addon and its tokens; a translation of it shown to customers is not read. A name with credits but no unit (`300 AI Site Builder credits`) gives nothing, and the activity log says so. |
| Billing cycle | One Time, with its price (or Free). |
| Activation | Activate it when the order is paid, so the hook runs on payment. |
| Applicable products | The Elpan Account products. |
| Module Settings | None. The hook grants the tokens; an addon given the Elpan module would be provisioned as an account. |

How it is granted:

- On payment (or the order's acceptance) WHMCS runs `AddonActivation`;
  on an administrator's change of an addon to Active, `AddonActivated`.
  Either runs the module's **Grant AI Site Builder top-ups** for the
  service through WHMCS's `ModuleCustom`, which asks the server
  `POST /api/v1/accounts/{username}/site-builder/grants` with
  `{"tokens": 3000000, "source": "top_up", "expiresAt": "<90 days on>"}`
  for each of the service's active top-up addons not granted yet.
- **Each addon once.** Every order of a top-up is an addon line of its
  own (`tblhostingaddons`), and each is granted once: the module records
  it in its table `mod_elpan_builder_topups` (made on first use) before
  it asks the server, so a hook that runs twice, a payment retried, or a
  press of the button grants nothing more. Two orders of the same addon
  are two top-ups.
- **When it fails** (the account does not exist yet, the server cannot be
  reached), nothing is recorded, the activity log says why (`Elpan: the
  AI Site Builder credits of …`), and the service's **Grant AI Site Builder
  top-ups** button grants it once the cause is fixed. An addon added to
  a service by hand and set Active is granted the same way.
- A **recurring** addon is granted once, not at each renewal: a monthly
  amount is what the allowance is for.
- Cancelling or refunding the addon does not take the credits back; the
  server has no taking back. Credits that are not spent expire with the
  grant.

The credits and what is left of them, in tokens, are on the account's AI
Site Builder tab in Elpan's admin app (`elpanctl account site-builder view
<username>`: `creditTokens`, each grant's `tokens` and `leftTokens`).

## Troubleshooting

Every request and the server's answer are in WHMCS's module log
(**System Logs › Module Log**, once enabled), with the key, passwords and
setup links masked. A refusal is shown as the server gave it, such as
`Elpan answered 409: …`; the Billing systems page and the server's API
reference (`https://admin.<hostname>/api/docs`) explain them.

| Message | Cause |
| --- | --- |
| `Elpan answered 401` | The Access Hash is not a valid key, or the key was revoked. |
| `Elpan answered 403` | The key is read-only: create one with `--scope=all:readwrite`. |
| `… could not be reached` | WHMCS cannot connect, or does not trust the server's certificate. |
| `Elpan answered 404: … The server has no providers` | A Reseller product's server is not an Elpan server with providers, or is a provider panel with a provider key: a Reseller product needs the operator's server and server API key. |
| `Elpan answered 409: The provider still owns …` | Terminate on a provider with accounts: [above](#terminate-while-the-provider-owns-accounts). |
| `Elpan: the AI Site Builder credits of … were not granted` (activity log) | A top-up was paid but not granted: fix what it says, then the service's **Grant AI Site Builder top-ups**. |
| `Elpan: "…" (addon #…) of service #… was granted nothing` (activity log) | The top-up addon's name gives no amount in tokens: rename it, such as `3 MTOK AI Site Builder credits`, then the service's **Grant AI Site Builder top-ups**. |

## Development

```
make check      # php -l, PHPStan at level max for PHP 8.1, PHPUnit
make dist       # dist/elpan-whmcs-<version>.zip, modules/ as committed
make sync       # rsync the module to DESTINATION (in Makefile.local)
```

`make check` installs the development tools with Composer the first time.
The module itself has no dependencies: `modules/servers/elpan/` is all of
it.

| Path | What |
| --- | --- |
| `modules/servers/elpan/elpan.php` | the WHMCS functions (`elpan_CreateAccount` …) |
| `modules/servers/elpan/reseller.php` | what they do for a Reseller product (`/api/v1/providers`) |
| `modules/servers/elpan/topup.php`, `hooks.php`, `lib/BuilderTopUp.php` | AI Site Builder top-ups: the admin button, the addon hooks, the addons' names and claims |
| `modules/servers/elpan/whmcs.json`, `logo.png` | the module's description and logo in WHMCS; `make logo` renders the logo from `assets/elpan-lockup.svg`, the brand's lockup that elpan-branding's `scripts/sync.sh` keeps in step |
| `modules/servers/elpan/lib/ApiClient.php` | the server API client |
| `modules/servers/elpan/lib/ProductSettings.php` | the module settings and how they become the API's fields |
| `modules/servers/elpan/lib/Tokens.php` | amounts in tokens as an administrator writes them (`3M`, `1.5 MTOK`) made whole tokens |
| `tests/` | PHPUnit against a fake server (`php -S` on loopback, `tests/fake-api/`) and fake WHMCS functions (`tests/stubs/whmcs.php`) |

There is no WHMCS here to run it in; the tests stand in for it, and a
change of the server's API is checked against the server's OpenAPI
document.

## License

Apache License 2.0: the [LICENSE](LICENSE) and [NOTICE](NOTICE) files. It covers
the code, not the Elpan name and logos, which are trademarks of PT Elpan
Solusi Digital.
