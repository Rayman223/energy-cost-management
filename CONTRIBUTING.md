# Contributing

Thanks for taking the time to contribute. Bug reports, translations, tariff
templates for a new country and code are all welcome.

By participating you agree to the [Code of Conduct](CODE_OF_CONDUCT.md).
Security vulnerabilities go through [`SECURITY.md`](SECURITY.md), **not** through
a public issue.

---

## Local setup

```bash
git clone https://github.com/Rayman223/energy-cost-management.git
cd energy-cost-management

composer install                                          # dev tooling included
cp app/config/config.example.php app/config/config.php    # then fill in credentials

mysql -u <user> -p <database> < app/sql/schema.sql        # create tables
php app/scripts/migrate.php                               # apply versioned migrations
```

Requirements: PHP **8.4+** with `pdo_mysql` and `curl` (`intl` optional),
MySQL 8.0 / MariaDB 10.11+, Composer.

`app/config/config.php` is gitignored and is the single source of truth for
secrets — never commit it, and never put a real credential in
`config.example.php`.

Serve `app/public/` as the document root; see
[`app/docs/installation.md`](app/docs/installation.md) for a production setup.

---

## Project conventions

The project is **vanilla PHP** — no framework. Composer is used for PHPUnit and
the OIDC client only.

- **Autoloading**: an in-house autoloader maps the `App\` namespace onto
  `app/src/`. A class namespace **must** mirror its path under `app/src/`, or the
  autoloader will not find it.
- **Strict types**: every PHP file starts with `declare(strict_types=1);`.
- **Layering**: `app/public/*.php` (thin entry point) → `app/routes/*.php`
  (wiring + rendering only) → `Service` (domain logic) → `Repository` (data
  access, type-hinted on the `Repository/Contract/` interfaces) →
  `Infrastructure` (PDO, HTTP). Value objects live in `app/src/Domain`, access
  control in `app/src/Security`.
- **Never put domain logic in a route script** — it belongs in a Service.
- **Reuse before adding**: check `app/src/Service` and `app/src/Support` first
  (e.g. `TariffCalculatorService`, the existing repositories) rather than
  duplicating logic.
- **Views**: templates live in `app/templates/`, rendered through the in-house
  `View` engine with centralized escaping (`$this->e()`, `$this->te()`). Never
  interpolate raw user input into HTML.
- **Dates are stored in UTC** and rendered in the user's timezone.
- **End dates are exclusive**: any end date — in the database, in the API, on
  screen — is an instant at midnight, so every interval is `[start, end[`. June
  2026 is `2026-06-01 → 2026-07-01`. See
  [`app/docs/date-bounds.md`](app/docs/date-bounds.md).
- Comments and commit messages: French or English, both are fine. Match the
  surrounding file.

Design notes: [`app/docs/architecture.md`](app/docs/architecture.md).

---

## Checks before opening a PR

The three checks the CI runs, in the order it is worth running them locally:

```bash
find app -name '*.php' -print0 | xargs -0 -n1 php -l   # syntax lint
vendor/bin/phpunit                                     # integration tests auto-skip without a test DB
phpstan analyse --configuration=phpstan.dist.neon      # static analysis, level 6
```

- **PHPStan runs at level 6.** `phpstan-baseline.neon` freezes pre-existing
  findings only — **do not add new code to the baseline**. Type your new
  parameters and return values instead.
- Add or extend PHPUnit tests whenever you touch domain code. Unit tests live in
  `tests/Unit`, DB-backed ones in `tests/Integration`. The latter extend
  `Tests\Integration\DatabaseTestCase`, which connects to a **derived** database
  — `database.name` plus `_test` (`energy` → `energy_test`) — so a destructive
  seed can never reach your working one, and running them needs no config change.
  They skip themselves, naming the database they expected, when it is missing;
  see [`app/docs/installation.md`](app/docs/installation.md#the-test-database-databasename_test)
  to create it.
- The CI additionally runs a JS syntax check (`node --check`) on the assets under
  `app/public/assets/js/` and runs the interaction tests with Node 20 and PHP 8.4. Run
  `node --test tests/JavaScript/*.test.cjs` locally before changing the dashboard
  or kWh calculator.

---

## Measuring PHPUnit coverage

With PHP 8.4, PCOV enabled for CLI and the integration test database configured,
run the following commands from the repository root:

```bash
vendor/bin/phpunit --testsuite integration --fail-on-skipped
php -d pcov.directory=app/src vendor/bin/phpunit --display-skipped --coverage-clover var/coverage.xml
```

On 7 December 2026 the combined suite exercised **7,632 of 8,786 executable
lines (86.87%)** under `app/src`, using PHP 8.4.28, PHPUnit 13.4.8, PCOV 1.0.12
and MariaDB 11.8.9. Of 1,659 tests, only the formatter fallback for systems
without `ext-intl` was skipped. HTTP entry points, templates, JavaScript and
subprocesses are outside this line count.

| Area | Executed / executable lines | Scenario to check when changing this area |
| --- | ---: | --- |
| Authentication | 12 / 45 in `AuthGuard` | Follow session creation, expiry and logout through an HTTP client. |
| Account isolation | 74 / 75 in `MeterRepository` | Exercise read and write operations under separate account identities. Validate the Bearer ingestion boundary separately at the HTTP entry point. |
| Bulk imports | 97 / 108 in `BulkImportService` | Simulate a write failure halfway through an import and check the reported line and the rows persisted. |
| Cost calculations | 823 / 849 in `CostCalculationService` | Cover a monthly indexed contract with no matching hourly readings and compare historical bills against agreed rounding rules. |
| Batteries | 155 / 160 in `BatteryReadingRepository` | Paginate a reading series and check the delta at the page boundary. |
| Personal data exports | 70 / 70 in `AccountDataExporter` | Compare a household’s full export before and after a second household writes data and erases its account. The MariaDB suite now checks this invariant. |

---

## Workflow

1. **Open an issue first** for anything beyond a typo — it is where the scope
   gets agreed.
2. Branch off `main`: `fix/<issue>-<slug>` for a bugfix, `feat/<issue>-<slug>`
   for a feature, `chore/<issue>-<slug>` for cleanup.
3. Commit with the project format, referencing the issue:
   ```
   fix(#123): reject blank dates in the tariff form
   feat(#124): add the Dutch tariff line catalog
   chore(#125): drop the unused legacy webhook merger
   ```
   Several commits are fine when they cover distinct phases. Commit **only** the
   files related to the change — no local configuration, no editor dotfiles.
4. Open a PR against `main` whose body contains `Closes #<issue>`, a summary of
   the change, and the result of the local checks above.
5. CI checks include PHP lint, JavaScript syntax and interaction tests, PHPStan
   level 6, PHPUnit, and PHPUnit integration against MariaDB. A PR is reviewed once they pass.

---

## Adding a language

The UI, validation messages and legal pages are fully translated. Adding a
language means adding one catalog:

1. Copy `app/translations/en.php` to `app/translations/<locale>.php` and
   translate the values (keep the keys **identical** — the parity test enforces
   it).
2. Register the locale in `app/src/I18n/Locale.php` and in the `i18n.available`
   list of `app/config/config.example.php`.
3. Run `vendor/bin/phpunit tests/Unit/I18n` — `TranslationParityTest` compares
   the catalogs against each other, and `TemplateCatalogTest` checks that every
   key referenced from a template exists.

Partial translations are still useful: `Translator::t()` falls back to the raw
key, so a missing entry is visible rather than fatal — but the parity test will
ask for the full set before merge.

---

## Adding tariffs for a new country

Tariff grids are flexible `line_key => amount` rows, so most national structures
fit without a schema change. The line keys are declared in
`app/src/Domain/TariffLineCatalog.php`; the shared community catalog is managed
from `/tariffs.php` by admins. Open an issue describing the structure of your
country's bill before adding keys — the goal is a catalog that stays readable
across Europe.

---

## License of contributions

The project is distributed under the
[GNU Affero General Public License v3.0 or later](LICENSE) (`AGPL-3.0-or-later`).
By opening a pull request you agree that your contribution is licensed under
those same terms — there is no CLA and no separate copyright assignment to sign.

Practical consequence for anyone deploying a modified copy: the AGPL section 13
requires the users of that network service to be offered its complete source
code. The link to the repository is shown in the application header and in the
legal notice page, which is what satisfies that obligation for the official
instance.
