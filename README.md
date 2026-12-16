# Energy cost management

### 👉 [**Use the app: energy-cost.eu**](https://energy-cost.eu) 👈

Financial support: [energy-cost.eu/support](https://energy-cost.eu/support).

> **[energy-cost.eu](https://energy-cost.eu) is the official production
> instance — free, hosted and ready to use.**
> Sign in with OpenID Connect and start tracking your electricity, gas and water
> costs in minutes: nothing to install, no server to maintain.
>
> The rest of this README is for people who want to **self-host** or **contribute**.

[![Live app](https://img.shields.io/badge/Live%20app-energy--cost.eu-2ea44f?style=for-the-badge)](https://energy-cost.eu)

[![CI](https://github.com/Rayman223/energy-cost-management/actions/workflows/ci.yml/badge.svg)](https://github.com/Rayman223/energy-cost-management/actions/workflows/ci.yml)
[![License: AGPL v3](https://img.shields.io/badge/License-AGPL%20v3-blue.svg)](LICENSE)
[![PHP 8.4+](https://img.shields.io/badge/PHP-8.4%2B-777bb4.svg)](https://www.php.net/)

A self-hostable **multi-tenant European platform** to track and estimate energy
costs (electricity, gas, water). Members sign in with OpenID Connect, push their
own meter readings (manually or via an API), and get full tariff-based cost
estimates — including day-ahead dynamic prices.

No framework — vanilla PHP with a small in-house autoloader; Composer is used for
dev tooling and the OIDC library only.

---

## Table of contents

- [Features](#features)
- [Architecture](#architecture)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Database](#database)
- [Tariff catalog](#tariff-catalog)
- [Bulk import](#bulk-import)
- [Cron jobs](#cron-jobs)
- [Pages & API](#pages--api)
- [Internationalization](#internationalization)
- [Tests & quality](#tests--quality)
- [Security](#security)
- [Documentation](#documentation)
- [Contributing](#contributing)
- [License](#license)

---

## Features

- **OpenID Connect authentication** (generic, PKCE/state/nonce) — no password and
  no e-mail stored; identity is `issuer` + `subject` + display name.
- **Multi-tenant data isolation** — every reading is scoped to a user. Electricity
  uses a **register model** (`meters` / `meter_registers` / `meter_readings`,
  EU-ready); gas and water share `utility_readings`.
- **European tariff catalog** — a shared community catalog (`user_id NULL`, managed
  by admins) plus per-user overrides; multi-currency (ISO 4217) and **ENTSO-E**
  bidding zones for dynamic day-ahead prices.
- **Ingestion API** — per-user **Bearer tokens** (hashed, scoped to `ingest`,
  rate-limited, revocable) for automated push; unit and batch, idempotent.
- **Bulk import** (CSV/JSON) — idempotent, with a per-row report; self-service for
  your own data.
- **Full internationalization** — `fr / en / nl / de` (extensible), language
  switcher, localized dates/numbers/currencies. (Help needed for translations)
- **Self-service & GDPR** — account page, JSON export and cascading account
  deletion.
- **Administration** (`admin.php`, admins only) — manage members (role, status) and the shared tariff catalog.
- **Dashboard** — live consumption, monthly deltas, cost estimates, 30/60/90-day
  history, dynamic vs. regulated price comparison.
- **Home batteries** (`/batteries`) — declare your batteries, record their charge
  and discharge indexes (web, API or CSV import), and see what they saved you:
  gross savings valued at the avoided import price, round-trip efficiency, and a
  projected payback time. The opportunity cost of charging (lost export revenue or
  grid electricity) is shown alongside, for comparison. Contracts indexed on the
  market are left unpriced rather than estimated.
- **Community statistics** (`/stats`, public) — average price per kWh and average
  monthly consumption per country, plus a personal comparison when signed in.
  Published figures require at least five households and a cohort-change check.
  Members can opt out from their account page. [Publication policy](app/docs/publication-statistiques.md)

---

## Architecture

Layered vanilla PHP: thin entry points (`app/public/*.php`) → **Service** (domain
logic) → **Repository** (data access, type-hinted on `Repository/Contract/`
interfaces) → **Infrastructure** (PDO, HTTP). Pages render through the in-house
`View` engine (templates in `app/templates/`, centralized escaping); `api.php`
routes JSON through `Router` → controllers → `JsonResponse`.

```
app/
├── autoload.php / bootstrap.php   ← App\ autoloader + config loading
├── config/                        ← config.example.php · config.local.example.php · configs privées ignorées
├── docs/                          ← installation.md · architecture.md · import.md · api-contract.md · security-review.md · …
├── public/                        ← index · tariffs · account · admin · login · privacy · terms · api · auth/
│   └── assets/                    ← versioned CSS/JS (cache-busting)
├── scripts/                       ← migrate · import_* · cron_* · gas_cost_audit
├── sql/                           ← schema.sql · migrations/
├── templates/ · translations/     ← HTML views · i18n catalogs (fr/en/nl/de)
└── src/                           ← Domain · Http · I18n · Infrastructure · Repository · Security · Service · Support · View

tests/  ← Unit · Integration (auto-skips without a DB) · Fake
```

Full design notes: [`app/docs/architecture.md`](app/docs/architecture.md).

---

## Requirements

| Component | Minimum |
|-----------|---------|
| PHP       | 8.4 |
| MySQL / MariaDB | 8.0 / 10.11 |
| Extensions | `pdo_mysql`, `curl` (required); `intl` (optional — localized formatting, falls back gracefully) |
| Composer  | runtime dep: the OIDC client (`jumbojett/openid-connect-php`); dev: PHPUnit |

---

## Installation

Quick local setup:

```bash
git clone https://github.com/Rayman223/energy-cost-management.git
cd energy-cost-management

cp app/config/config.example.php app/config/config.php    # then edit credentials
composer install --no-dev                                 # OIDC runtime lib

mysql -u <user> -p <database> < app/sql/schema.sql        # create tables
php app/scripts/migrate.php                               # apply versioned migrations
```

For a full production install on **Unraid (dedicated PRD container)** — including creating the owner
account, promoting it to admin and seeding the first Belgian tariff templates —
see the step-by-step guide:
**[`app/docs/installation.md`](app/docs/installation.md)**.

---

## Configuration

Copy `app/config/config.example.php` to `app/config/config.php` (gitignored) and
fill in the keys. For deployment-specific private values, copy
`app/config/config.local.example.php` to `app/config/config.local.php` (also
gitignored). It deep-merges overrides over the main config; use it for Stripe
URLs and secrets instead of putting them in the main config. Highlights:

```php
return [
    'database'     => [ 'host' => '127.0.0.1', 'port' => 3306, 'name' => 'energy',
                        'user' => 'energy_user', 'password' => 'change_me', 'charset' => 'utf8mb4' ],

    // Authentication. enabled=false keeps the legacy single-tenant Basic Auth.
    // Multi-provider: one entry per IdP under 'providers' (key = button icon +
    // stored users.provider). The legacy flat form (issuer/client_id under
    // 'oidc' directly) still works as a single implicit provider.
    'oidc'         => [ 'enabled' => false, 'providers' => [
                        'google' => [ 'issuer' => 'https://accounts.google.com',
                            'client_id' => 'change_me', 'client_secret' => 'change_me',
                            'redirect_uri' => '', 'scopes' => ['openid', 'profile'] ],
                        // 'microsoft' => [ 'issuer' => 'https://login.microsoftonline.com/<tenant-id>/v2.0', … ],
                    ] ],

    'web_security' => [ 'enabled' => true, 'allowed_ips' => [],   // [] = no IP restriction
                        'basic_auth' => [ 'enabled' => true, 'username' => 'admin', 'password' => 'change_me_now' ] ],

    'i18n'         => [ 'default_locale' => 'fr', 'available' => ['fr', 'en', 'nl', 'de'] ],
    'api'          => [ 'rate_limit_per_hour' => 600 ],          // per Bearer token

    // Discord link shown in the page header. Empty = link hidden.
    'discord'      => [ 'invite_url' => '', 'release_webhook_en' => '' ], // empty webhook = announcements disabled

    // Voluntary support page; disabled by default on self-hosted installs.
    'support'      => [ 'enabled' => false ],                     // optional support page; disabled on self-hosted installs

    // Optional: day-ahead spot prices (ENTSO-E), local meter agent.
    // VAT and supplier markup are NOT configured here (see the dynamic-price notes below).
    'dynamic_prices' => [ 'enabled' => true, 'provider' => 'entsoe', 'security_token' => 'change_me',
                          'bidding_zone' => '10YBE----------2' ],

    // Storage timezone: keep this at UTC. Per-user display timezones live in
    // `user_profiles.timezone`; `config_check.php` warns on any other value.
    'timezone'     => 'UTC',
];
```

Never commit `config.php` or `config.local.php`. Both are preserved across
deployments (`git clean` runs without `-x`); local values override matching
settings from `config.php`.

English release announcements use `VERSION`, versioned JSON notes under
`releases/`, and an optional `discord.release_webhook_en` secret in `config.php`.
Notes cover all changes, including refactoring, tests, dependencies, CI and
documentation. Long notes are split across Discord messages without truncation.
The Unraid deployment publishes pending notes after migrations and its PHP/DB
check; receipts prevent resending completed releases. See
[`app/docs/release-announcements.md`](app/docs/release-announcements.md) for
preparation, validation and retries.

---

## Database

The full schema is in `app/sql/schema.sql`; incremental changes live in
`app/sql/migrations/` and are applied idempotently by `php app/scripts/migrate.php`
(tracked in `schema_migrations`). Main tables:

| Table | Purpose |
|-------|---------|
| `users` / `user_profiles` | accounts (OIDC identity, role, status) + country/timezone/currency/locale/bidding zone |
| `meters` / `meter_registers` / `meter_readings` | electricity register model (import T1/T2, export T1/T2, production) |
| `utility_readings` | gas & water meter indexes (m³) |
| `tariff_grids` / `tariff_grid_lines` | tariff catalog (`user_id NULL` = shared community grid, set = personal override) |
| `dynamic_prices` | day-ahead spot prices per bidding zone |
| `api_tokens` | per-user ingestion tokens (hashed, rate-limited, revocable) |
| `batteries` / `battery_readings` | home batteries: hardware, investment, calculation assumptions, and cumulative charge/discharge indexes |
| `schema_migrations` | applied migration versions |
| `release_announcements` | confirmed Discord release deliveries (version/language, UTC) |

---

## Tariff catalog

Tariff grids are made of flexible `line_key => amount` rows, so any national tariff
structure fits. The Belgian line keys (source of truth:
`app/src/Domain/TariffLineCatalog.php`):

**Electricity** — `energy_simple` · `energy_t1` · `energy_t2` · `subscription` ·
`distribution_t1` · `distribution_t2` · `transport` · `management_annual` ·
`prosumer_annual` · `excise_duty` · `energy_contribution` · `green_contribution` ·
`public_service_annual` · `injection_t1` · `injection_t2`.

**Gas** — `energy` · `subscription` · `energy_contribution` · `federal_excise` ·
`distribution` · `distribution_fixed` · `transport` · `meter_reading_annual` ·
`connection_fee_kwh` · `public_service_annual`.

Admins create **shared** grids (visible to the whole community) from `tariffs.php`
by ticking *shared* and setting the country. See
[`app/docs/installation.md`](app/docs/installation.md#7-seed-the-first-belgian-tariff-templates).

---

## Bulk import

Idempotent CSV/JSON import of meter indexes with a per-row report
(imported / duplicates / errors), via three routes: the **account page**
(your own data), the **admin page** (on behalf of another user), and the CLI
(`app/scripts/import_readings.php`, plus the `import_gaz.php` / `import_eau.php`
wrappers). The batch **ingestion API** covers programmatic loads. Details and
column mapping: [`app/docs/import.md`](app/docs/import.md).

---

## Cost audit

The dashboard bills **calendar months** while the advances page bills a **free
date range** whose `to` bound is *exclusive*. When both disagree on the same
window, `app/scripts/gas_cost_audit.php` puts them side by side — active tariff
grids in resolution order, readings with their implied m³/day, both paths line
by line, and the resulting gap with its probable cause. Read-only.

```bash
php app/scripts/gas_cost_audit.php --from=2026-01-01 --to=2026-07-01
php app/scripts/gas_cost_audit.php --from=2026-01-01 --to=2026-07-01 --user=2 --energy=water --json
```

---

## Cron jobs

```cron
# Day-ahead dynamic prices (13:30 after market publication, 18:30 catch-up).
# Full setup — token, 15-min prices, Unraid script: app/docs/entsoe-dynamic-prices.md
30 13,18 * * * /usr/bin/php /path/app/scripts/cron_dynamic_prices.php >> /var/log/energy-dynamic.log 2>&1
# Missing RLP load-profile months for monthly indexed tariffs (exit 2 = to import).
# On Unraid, cron_load_profile_unraid.sh sends a notification instead.
0 9 * * *  /usr/bin/php /path/app/scripts/cron_load_profile_check.php    >> /var/log/energy-load-profile.log 2>&1
# Daily full SQL backup (03:00) — pure-PHP dump | gzip into backups/, 30-day rotation
0 3 * * *  /usr/bin/php /path/app/scripts/backup_db.php            >> /var/log/energy-backup.log 2>&1
```

On Unraid, use the [dedicated PRD container guide](app/docs/unraid-containers.md):
prices and profile checks run internally. Keep the existing `database-backup` job
and use only a host notification relay; do not duplicate these schedules or SQL
backups with User Scripts. The PHP backup below remains available manually.

The backup script (`app/scripts/backup_db.php`) produces a complete logical dump
**in pure PHP via PDO** — no `mysqldump` binary required — so it runs as-is inside
the web container. It reads DB credentials from
`app/config/config.php`, dumps tables (structure + data), views, triggers,
routines and events under a consistent snapshot, and writes timestamped
`backups/<db>_*.sql.gz` archives (git-ignored) atomically (`.part` → rename) with
a `flock` lock and automatic 30-day rotation. Containerized example:
`docker exec energy-cost-prd php /app/app/scripts/backup_db.php`.

New archives and partial files are created with owner-only permissions. Check
older copies and the permissions of any off-host storage separately. The MariaDB
CI job restores an archive from a migrated fixture database using an account
restricted to the restore target. It checks the table list, migration history,
a sample household, archive permissions and 30-day rotation. The deployment
guide covers restoring an operator snapshot on an isolated instance.
[Unraid restore procedure](app/docs/unraid-containers.md#5-sauvegarde-retour-arrière-et-restauration)

Dynamic prices use the `dynamic_prices` config (ENTSO-E by default; free token at
[transparency.entsoe.eu](https://transparency.entsoe.eu/)). The dashboard then
shows a regulated-vs-dynamic comparison.

ENTSO-E only provides the raw day-ahead index — no supplier bills it as is. The
contract formula lives in the electricity tariff grid, as two line kinds:
`spot_coefficient` (multiplier, e.g. `1.08`, covering grid losses and
balancing/profile costs) and `spot_offset` (€/kWh incl. VAT: supplier margin and
per-kWh fees). Read both off your tariff sheet and enter them under `/tariffs`;
the applied rate is then `spot × coefficient × (1 + VAT) + offset`. Because they
are grid lines, they follow `valid_from`/`valid_to`, so a contract renewal does
not rewrite past months. Each term falls back independently: with no
`spot_offset` line the legacy `user_profiles.supplier_markup_per_kwh` still
applies (even alongside a grid coefficient), and with no `spot_coefficient` line
the coefficient is simply neutral.

> **Watch the unit.** Belgian tariff sheets usually state the `Y` term in
> **€/MWh** (e.g. `+ 1.5 €/MWh`), while `spot_offset` is in **€/kWh incl. VAT** —
> divide by 1000 before entering it.

**Variable tariff vs dynamic tariff** (`tariff_grids.pricing_mode`). A Belgian
*variable* contract is not a dynamic one: it bills `X × Belpex_RLP_M + Y`, with a
**single unit price for the whole month**, where `Belpex_RLP_M` is the month's
day-ahead quotations averaged **weighted by a consumption profile** — not a plain
arithmetic mean. That is `indexed_monthly`, next to `dynamic_hourly` and
`dynamic_quarter` which bill every slot at its own price. The `indexed_*` prefix
marks the family: a market average, flat over the indexing period.

The weighting is part of the price, so it is computed in a three-step cascade and
reported in the response (`load_weighting`) and on the dashboard:

1. `actual_load` — your own load curve, when at least 80 % of the consumption
   is metered at a cadence no coarser than the selected prices (15 or 60 minutes).
   Hourly readings qualify for hourly prices, but not for 15-minute prices;
   daily readings remain estimated. The formula being affine, this gives the
   same total as slot-by-slot billing at the matching resolution.
2. `standard_profile` — a standard load profile (Synergrid RLP and equivalents),
   which is what the supplier actually applies. Pick it per grid under `/tariffs`
   once a profile has been imported (see below); without a profile code on the
   grid, this rung is skipped entirely — a profile is contractual, never a default.
3. `baseload` — plain arithmetic mean, last resort. It structurally understates a
   residential profile, whose consumption concentrates on the priciest hours.

A month whose quotations cover less than 80 % of the calendar is left out and
billed at the supplier tariff, as any uncovered slot already is. A month that is
not closed yet is flagged provisional (`monthly_partial`), since `Belpex_RLP_M` is
only published once the month ends — and `/reconciliation` refuses to derive a
contract formula from such a month, which would otherwise absorb the weighting
error into the coefficient it proposes.

### Importing a load profile

Synergrid offers no API: profiles are published as files by the DSOs. Convert the
sheet to a two-column CSV and import it — the delimiter, the BOM and the decimal
comma are auto-detected, as for meter readings:

```csv
timestamp;fraction
2026-01-01 00:00;0.000021
2026-01-01 00:15;0.000020
```

Admins can upload it from **`/admin/load-profiles`** (dry run ticked by default),
which also lists the months the indexed grids require — complete, partial or
missing. The same parser is available from the CLI:

```bash
php app/scripts/import_load_profile.php --file=rlp0n-2026.csv            # dry-run
php app/scripts/import_load_profile.php --file=rlp0n-2026.csv --execute  # writes
```

Since the RLP is published month by month, a forgotten month silently falls back to
the baseload. `app/scripts/cron_load_profile_check.php` exits with code `2` when a
required month is missing, and `app/scripts/cron_load_profile_unraid.sh` turns that
into an **Unraid notification** linking to the upload page — once per missing month.
Setup: [`app/docs/entsoe-dynamic-prices.md`](app/docs/entsoe-dynamic-prices.md) § 6 ter.

Options: `--code` (default `RLP0N`), `--country` (`BE`), `--resolution` (`15` or
`60`), `--timezone` (`Europe/Brussels` — Synergrid stamps local time, values are
converted to UTC), `--ts-col`, `--value-col`, `--source`. Re-importing the same
file corrects the values instead of duplicating them.

**The weight scale is irrelevant**: the calculation takes a weighted mean, which
divides by the sum of the weights. Normalised fractions, percentages or raw kWh all
yield the same price, so nothing is renormalised on import. Rows landing in the same
slot are **summed**, which is what lets a quarter-hourly file be imported at
`--resolution=60`.

Note that the RLP is a *measured* profile — that is what distinguishes it from the
synthetic SLP, defined ahead of time. A month's coefficients are therefore only
known **after** that month, which is precisely why `Belpex_RLP_M` is published once
the month closes. The table fills up over time, like `dynamic_prices`; loading a
whole year upfront is impossible by construction.

> Do not confuse the profile with Synergrid's **monthly RLP weights** (12
> percentages per year and per DSO). Those spread an *annual* consumption across
> months; they do not weight intra-month quotations, and importing them here would
> produce a wrong — and plausible-looking — price.

The VAT rate comes from the grid too (`tariff_grids.vat_rate`) — a single source
for both the spot price and the VAT breakdown of the TTC amounts, versioned by
validity period so a rate change (Belgium's 21 % → 6 % on residential
electricity) applies from its date onwards instead of rewriting the past.

---

## Pages & API

| URL | Description |
|-----|-------------|
| `/` | Dashboard: live, monthly deltas, cost estimates, history |
| `/meter-readings` | Manual index entry (electricity registers, gas, water) |
| `/tariffs` | Tariff grids (personal + shared catalog for admins) |
| `/reconciliation` | Bill reconciliation: invoiced amounts vs. computed cost |
| `/advances` | Advance payment schedules and their balance |
| `/batteries` | Home battery fleet: hardware, investment and calculation assumptions |
| `/stats` | Monthly community statistics with an all-country summary and a per-country view (`?country=BE`). **Public**; adds a personal comparison when signed in |
| `/guides`, `/guides/*` | Localized editorial guides, including a public Belgian electricity-bill calculator |
| `/account` | Profile, API tokens, statistics opt-out, GDPR export/delete, self-service import |
| `/admin` | Admin: members (role/status) + import on behalf of a user |
| `/api-guide` | Ingestion API guide (tokens, examples), with a [French Home Assistant tutorial](app/docs/home-assistant-electricity.md) |
| `/login`, `/auth/login`, `/auth/logout` | Authentication (Basic / OIDC) |
| `/privacy`, `/terms`, `/cookies`, `/legal-notice` | Legal pages (localized): GDPR notice, terms, cookie policy, publisher identity |
| `/api` | JSON API — ingestion (`ingest_*`) and read/cost endpoints. See [`app/docs/api-contract.md`](app/docs/api-contract.md) |
| `/robots.txt`, `/sitemap.xml` | Generated for search engines. **Public deployments only**: with OIDC disabled the instance is private, so robots answers `Disallow: /` and the sitemap returns 404. See [`app/docs/installation.md`](app/docs/installation.md) § 8 |

Legacy `/xxx.php` URLs redirect (308) to their clean equivalent. Unknown URLs
return a 404 HTML page.

---

## Internationalization

UI, validation messages and legal pages are fully translatable via catalogs in
`app/translations/{fr,en,nl,de}.php`. Locale resolution order is
`?lang` > profile > cookie > `Accept-Language` > default; the choice is persisted
per user. Adding a language = adding a catalog — see
[`CONTRIBUTING.md`](CONTRIBUTING.md#adding-a-language). Translation help is
welcome.

---

## Tests & quality

```bash
composer install                                    # dev tooling (PHPUnit)
vendor/bin/phpunit                                  # integration tests auto-skip without a test DB
phpstan analyse --configuration=phpstan.dist.neon   # static analysis (level 6)
find app -name '*.php' -print0 | xargs -0 -n1 php -l # syntax lint
```

The integration suite runs against a **derived** database — `database.name` plus
`_test` (`energy` → `energy_test`) — never against your working one, so no config
change is needed to run it. Creating it:
[`app/docs/installation.md`](app/docs/installation.md#the-test-database-databasename_test).

CI ([.github/workflows/ci.yml](.github/workflows/ci.yml)) runs on every push/PR:
PHP lint (8.4), **PHPStan level 6**, **PHPUnit** (unit + integration
against MariaDB), and **JavaScript syntax and interaction tests** (`node --check` and `node --test`).

### Exercising `/stats` locally

A fresh development database starts without a published snapshot. To exercise
the publication immediately, run `StatisticsPublicationDbTest` against the
disposable integration database. To populate a development database with
fictional households eligible for future scheduled publications:

```bash
php app/scripts/seed_dev_stats.php                    # dry-run, writes nothing
php app/scripts/seed_dev_stats.php --execute          # 5 households in BE and FR
php app/scripts/seed_dev_stats.php --purge --execute  # remove the test set
```

The accounts it creates are marked `oidc_iss = 'dev-seed'` and can contribute
to future scheduled publications. Writing asks you to retype the database name unless
its name already says it is disposable. Options: `--countries=BE:0.34,FR:0.24`,
`--households=5`, `--force` (skip the prompt, for non-interactive use).

---

## Security

Access control is handled by `AuthGuard` / `WebAccessGuard` and configured in
`config.php`:

- **IP allowlist** (CIDR) — leave `allowed_ips` empty to disable.
- **Authentication** — OpenID Connect when `oidc.enabled = true` (hardened
  sessions, multi-user), otherwise the legacy HTTP Basic Auth (single tenant). The
  IP allowlist applies in both modes.
- **Blocked accounts** — API tokens are rejected on the next authentication
  attempt. A browser session is revoked when a protected request confirms the
  account is blocked after the 60-second cache expires. If the status check
  fails, the guard keeps the existing session and retries on the next protected
  request.
- CLI scripts (`cron_*`, `import_*`, `migrate`, `backfill_*`) are exempt from web
  protection.

Full posture and follow-ups (CSP, tokens, GDPR): [`app/docs/security-review.md`](app/docs/security-review.md).

Found a vulnerability? Please **do not open a public issue** — report it privately,
see [`SECURITY.md`](SECURITY.md).

---

## Documentation

- [`app/docs/installation.md`](app/docs/installation.md) — production install on Unraid, owner account, tariff templates.
- [`app/docs/oidc-google.md`](app/docs/oidc-google.md) — sign in with Google, step by step.
- [`app/docs/oidc-microsoft.md`](app/docs/oidc-microsoft.md) — sign in with Microsoft / Entra ID.
- [`app/docs/oidc-discord.md`](app/docs/oidc-discord.md) — sign in with Discord, step by step.
- [`app/docs/oidc-github.md`](app/docs/oidc-github.md) — sign in with GitHub (OAuth 2.0, not OIDC).
- [`app/docs/oidc-authentik.md`](app/docs/oidc-authentik.md) — sign in with authentik *(written in French)*.
- [`app/docs/oidc-generic.md`](app/docs/oidc-generic.md) — any other self-hosted OIDC provider (Keycloak, Zitadel).
- [`app/docs/architecture.md`](app/docs/architecture.md) — layered architecture and the #47 community-platform design.
- [`app/docs/date-bounds.md`](app/docs/date-bounds.md) — date bounds convention: every end date is exclusive *(written in French)*.
- [`app/docs/import.md`](app/docs/import.md) — bulk import formats, mapping, idempotence.
- [`app/docs/entsoe-dynamic-prices.md`](app/docs/entsoe-dynamic-prices.md) — ENTSO-E setup, 15-min prices, cron & Unraid script *(written in French)*.
- [`app/docs/security-review.md`](app/docs/security-review.md) — security checklist.
- [`app/docs/api-contract.md`](app/docs/api-contract.md) — JSON API contract (ingestion, read/cost endpoints).

---

## Contributing

Contributions are welcome — bug reports, translations, tariff templates for a new
country, or code. Start with [`CONTRIBUTING.md`](CONTRIBUTING.md): local setup,
project conventions (vanilla PHP, layered architecture, PHPStan level 6) and the
issue → branch → PR workflow. By participating you agree to the
[Code of Conduct](CODE_OF_CONDUCT.md).

---

## License

Copyright (C) 2026 Rayman223.

Released under the [GNU Affero General Public License v3.0 or later](LICENSE)
(`AGPL-3.0-or-later`). You are free to use, study, modify and redistribute this
software; in exchange, any modified version you run as a network service must
offer its complete source code to the users of that service (AGPL section 13).

Versions published before this relicensing commit remain available under the
MIT License, under which they were originally released.
