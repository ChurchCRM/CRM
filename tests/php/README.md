# PHP tests

Nette Tester runs focused PHP regressions against the application classes. Each
`*Test.php` file runs in its own process. Assertions, discovery, failures and JUnit
reports come from the framework.

## When a PHP test is allowed

Behavior a staff member or member performs through a route, a page or a job is
covered by a Cypress spec in the same pull request; a PHP test does not stand in
for it. Add a PHP test only when a Cypress spec cannot make the assertion
honestly:

- a pure function or a decision table
- a security property that is not an HTTP status
- upgrade and migration mechanics, including a second run and a partial failure
- a failure mode with no route
- a stand-in the browser must not need (no network, no database, a memory ceiling)

A new PHP test is a Nette `*Test.php` in the suite it belongs to. It injects
time, does not bound wall-clock duration, and does not skip because of the
host's locales or fonts. It stays under a second unless the slowness is the
property under test, and then a busy machine must not be able to fail it.

## Setup and commands

Use the shared setup in [DEVELOPING.md](../../DEVELOPING.md). To prepare PHP tests
without the frontend or browsers:

```sh
npm run build:php
npm run test:php:install
npm run env:check -- php
npm run test:php
```

Both Composer projects use committed lockfiles. The application dependencies live
in `src/vendor`; the development-only test tooling lives in `tests/php/vendor`.
Install both while network access is available. Test commands never install
dependencies. Release packaging reads `src` and excludes the test project.

```sh
npm run test:php -- Service/Geocoding
npm run test:php -- View/Reports/ReportEscapingTest.php
npm run test:php -- --junit
npm run lint
```

Targets are relative to the selected suite. JUnit files are written to
`temp/php-tests`. Local lint includes the fast suite; the pre-push checkpoint and
PR CI run that same lint command, then the integration suite on PHP 8.4 and
MySQL. Full CI runs the integration suite on PHP 8.4 and MariaDB.

## Packages and boundaries

Organize by suite, then layer and feature. Mirror the owning application package
where possible; use View for rendered templates and Controller for HTTP flows.

| Package | Responsibility |
|---------|----------------|
| `unit/Service/<feature>` | Business rules with controlled collaborators |
| `unit/Model` | Model behavior independent of persistence |
| `unit/View/<feature>` | Rendered HTML, escaping and template data |
| `unit/Data`, `unit/Dto`, `unit/Slim`, `unit/Utils` | Existing application utility packages |
| `unit/Authorization` | Permission predicates and decision tables |
| `unit/Backup` | Archive and restore file handling |
| `unit/Bootstrapper` | Startup checks and failure pages |
| `unit/Emails` | Message content and recipient selection |
| `unit/OpenApi` | Generated API document checks |
| `unit/Plugin`, `unit/Plugins` | Plugin registry and bundled plugin behavior |
| `unit/Portal` | Member portal session and sign-in behavior |
| `unit/Volunteer` | Volunteer service rules |
| `integration/Bootstrapper` | Bootstrap against a disposable database |
| `integration/Service/<feature>` | Database behavior and upgrades |
| `integration/Controller/<feature>` | Requests through bootstrap and routes |

Create a package when it has a test. Place a new `*Test.php` beside the behavior it
tests and require `tests/php/bootstrap.php` using `__DIR__`; discovery is automatic.
Use `Tester\Assert::same()` for exact values, specific exception assertions for
failure paths, and small local stand-ins for dependencies. Helpers shared by
several tests belong under `Support`.

Unit tests use the production autoloader without loading `Include/Config.php`.
They need no database, HTTP server or network. Control time explicitly where
possible. The unit runner executes up to four files at once and the integration
suite one at a time; the contention that can disturb the password timing checks
is tracked in #13042.
Each file must perform assertions; let unexpected warnings and exceptions fail.

HTML escaping tests verify template output. PDF layout, fonts, page breaks and
browser workflows still require their own visual or end-to-end checks.

## Integration tests

Use a disposable MySQL or MariaDB server whose account can create and drop
databases. The runner makes a temporary application copy, omitting local
configuration and person/family uploads. Tests create randomly named databases,
start HTTP servers on available ports, and clean up resources in `finally`.
The runner removes its application copy even when a test fails.

```sh
PHP_TEST_DISPOSABLE_DB=1 \
UPGRADE_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
UPGRADE_TEST_USER=root UPGRADE_TEST_PASSWORD=test-password \
npm run test:php:integration
```

Use `-- Service` or `-- Controller/System/UpgradeContinuationTest.php` to focus
the integration suite. Tests require `integration/bootstrap.php`, which checks
isolation and database settings before connecting. Missing prerequisites fail
the requested suite. Upgrade tests create small schemas and SQL/PHP scripts to
exercise checkpointing, interruption, concurrency and request continuation.
A data migration test starts from a released schema: `integration/fixtures/Install-X.Y.Z.sql`
is that release's `src/mysql/install/Install.sql`, unchanged
(`git show X.Y.Z:src/mysql/install/Install.sql`).

## Benchmarks

`benchmark/` holds the large-upgrade timing run (`npm run benchmark:upgrade:large`). It starts a throwaway database and is not part of either suite.
