---
title: CI and test infrastructure
intent: How PHP and Cypress tests run locally and in CI. Load this when adding tests, changing test infrastructure, or investigating a red run.
---

# CI and test infrastructure

Writing a Cypress spec or a permission test: `cypress-testing.md`. Workflow map: `docs/maintainers/github-actions.md`.

## PHP tests

Commands, setup and package layout: [`tests/php/README.md`](../../../tests/php/README.md).

- Add a PHP test only for an assertion a Cypress spec cannot make: a pure function or decision table, a security property that is not an HTTP status, upgrade mechanics, a failure mode with no route, or a stand-in the browser must not need. A route, a page or a job a person performs is a Cypress spec; `tests/php/README.md` states the rule.
- Use Nette assertions and the shared bootstrap in automatically discovered `*Test.php` files. Let the framework own discovery, failures and reports.
- Mirror the code's layer and feature inside the appropriate suite. Test services and models directly; test rendered HTML in View packages; exercise HTTP behavior through Controller integration tests.
- Keep unit tests independent of database, network and application configuration. Inject controlled collaborators and clocks. Use exact assertions for values and expected exceptions for failure paths.
- Run database/HTTP tests through the integration command, which isolates application files. Give each test its own database and restore resources in `finally`.
- Use small generated schemas and scripts for upgrade mechanics. Runtime defaults and report HTML checks do not prove PDF layout or browser workflows; retain focused Cypress and visual verification.
- Run the affected package before the full local lint checkpoint. Each PHP test file runs in its own process, preserving static-state isolation; the unit runner executes up to four files at once and the integration suite one at a time.

## Pipeline

One workflow, `build-test-package.yml`, runs every tier; [ADR 0026](../../../docs/decisions/0026-ci-test-tiers.md) has the tiers and why. The `changes` job picks the tier (`tierFor()` in `scripts/ci/test-tiers.js`: pull request → `pr`; merge queue, `develop`/`hotfix/**` push → `quick`; release, `release/**` push → `full`; dispatch → its `tier` input. `ci-schedule.yml` holds the hourly and full crons and dispatches each tier with `scheduled=true`) and `scripts/ci/quick-changes.js` turns the tier into the run's plan: the Cypress matrix, the PHP images, the required groups and the lane. The run title is `CI (<tier>) · <ref>`. `build` runs first: `npm run lint`, the PHP integration tests, then packaging, so a failure stops the run before the app is built. It uploads `ChurchCRM-<version>.zip`; `release-publish.yml` takes that zip from the green full-tier run on the release commit. The `smoke` job (PHP 8.4, outside the lane) runs once `build` is green; the `cypress` job needs it and calls `test-cypress.yml`: the matrix of shard cells and the setup wizard (each shard runs `.github/actions/cypress-shard`). On the full tier, `full-only` calls `test-full-only.yml`. Neither called workflow calls another. `test-summary`, the required check, links results and timings and fails when a required group does not pass. The `changes` job classifies the diff: a PHP-test-only change skips the Cypress groups and Semgrep (`php-integration`, MySQL 8.4 then MariaDB 11.8 on one runner, runs only when an integration test changed), a change only to files the suite neither runs nor ships skips the build and every test group, and anything unclassified runs full. The full tier never classifies; only its schedule skip applies.

Every pull request starts the workflow, so `test-summary` always reports; the merge queue gets it from the quick tier. A bot-opened terms PR starts no workflows, so `locale-generate-terms.yml` reports `test-summary` on it. On push, `paths:` skips files the suite neither runs nor ships, so a push that changes only those starts no run. A release needs one green full-tier run on its exact commit, with its ZIP (`scripts/release/release-ci-gate.js`); without one, `gh workflow run build-test-package.yml -f tier=full --ref <branch>` on a branch whose head is that commit. A new path that is neither tested nor shipped goes in that `paths:` list and in `NO_APP`.

Pull requests and the quick tier run the suite at the site root on PHP 8.4. The full tier adds the PHP 8.5 suite at the root and under `/churchcrm`, the setup wizard (the whole suite at the root; only the wizard and install-path specs under `/churchcrm`), the locale sweep, the upgrade scenarios (one job per database engine), the database tier journeys, and the MariaDB 12.3 smoke job (`smoke-mariadb-12`) four times a day (3:17, 12:17, 17:17, 22:17 Pacific, outside the merge peaks). The quick tier runs on `master` hourly, not per merge, so a merge storm cannot flood the shared runners. A scheduled run ends green without testing when every file changed since the last successful run of its tier (a full run counts for quick) is one `build-test-package.yml` ignores on push; a failed run is never the baseline, and manual and release runs always test. Shard counts and stacks live in `scripts/ci/test-tiers.js`; read them there.

## CI databases

CI databases are throwaway: they run without the features a test never uses and that cost time (`--skip-log-bin`, `--innodb-flush-log-at-trx-commit=0`, `--innodb-doublewrite=0` in `scripts/ci/start-service-database.js` and the CI services in `docker/docker-compose.parallel.yaml`, plus `ALTER INSTANCE DISABLE INNODB REDO_LOG` on MySQL in `scripts/ci/start-service-database.js`). Profiling and performance-collection flags (`performance_schema`, the slow query log, `EXPLAIN` capture) are for a local run, never CI.

## Smoke suite and area selection

- `cypress/e2e/smoke/` runs on every pull request, whatever changed: each persona opens the main area of every app it reaches (`cypress/support/smoke-areas.js`) and is refused one walled area. A new app area gets a row there; a persona's reach comes from probing it on the seeded stack. Lint (`cypress smoke budget`) holds the suite to 150 tests. The `cypress` job needs the `smoke` job, so a smoke failure stops the run before it takes a lane, in every tier. A deeper check belongs in the area's own suite.
- On `pull_request` events, `selectUiSpecs()` in `scripts/ci/quick-changes.js` narrows the Staff UI and Admin UI groups to the areas in `scripts/ci/ui-area-map.json`. Shared and unmapped paths run the whole UI suite. A new `cypress/e2e/ui*` folder goes in an area or `fullSuiteOnly`, or lint (`ui area map`) fails. A new `src/` folder is unmapped, so it runs everything until it gets an area.
- When a pull request runs some UI areas, the API group runs only if a changed file matches `apiPaths` in the map, and the setup wizard only if one matches `setupPaths`; `test-summary` names the group it did not run. Its Staff UI and Admin UI groups get one shard per 20 minutes of selected spec time in `cypress/split-timings.json` (1 to 4 Staff, 1 to 2 Admin). A whole-UI-suite run starts every group at full width.
- The quick and full tiers keep the whole UI suite.
- A spec that calls a live external service goes in `cypress/e2e/full/` (full tier only). The seed leaves `sGeocoderProviders` blank, so no other spec geocodes.

## Concurrency budget

The organization runs 20 Actions jobs at once. Under that cap, total job-minutes set the queue.

| Workflow | Peak jobs | Superseded runs |
|---|---|---|
| Pull request (tier `pr`) | 10 | A new PR head (or marking a draft ready) cancels the older run. A PR that runs the whole UI suite holds one of two lanes (`quick-cypress-lane-0/1`) for its `cypress` job, so two of them run Cypress at a time and the rest wait in arrival order. A PR that runs some UI areas takes its own group (`pr-cypress-<PR>`) and never waits for a lane; `changes`, `build`, integration and Semgrep run unqueued |
| Quick (tier `quick`) | 10 | `master` (hourly schedule) finishes the running build and keeps only the newest pending one, and has its own lane (`quick-cypress-master`). Other branch pushes cancel their older run and share the two pull request lanes |
| Full (tier `full`) | 10 | Smoke, six matrix cells, the setup wizard and the two `test-full-only.yml` chains. A full run never waits for a lane. A newer dispatch on a branch or push to `release/**` cancels the older run. `master` and release runs finish |

- A shard runs about 25 minutes of specs on about 2 minutes of setup. Add a shard when the slowest one nears 35 minutes; its timeout is 45.
- A new Cypress group or stack is a row in `scripts/ci/test-tiers.js`, not a job. A new full-only job joins one of the two chains in `test-full-only.yml`: the setup and locale chain, or the upgrade chain. The upgrade chain ends with `smoke-mariadb-12`, which reuses the `ci-new-system` profile with a smoke-only seeded database override.

## Stacked pull requests

GitHub runs `pull_request` workflows for every PR in a [stack](https://docs.github.com/en/pull-requests/how-tos/stacked-pull-requests) as if it targets the stack's base, so each slice gets the full quick gate. Push a stack once per finished slice, since a push to a lower layer rebuilds the layers rebased onto it.

`github.event.pull_request.stack` is set only on stacked PRs: `number`, `size`, `position` (1 is the bottom), `base.ref`, `base.sha`. [GitHub's CI guidance](https://docs.github.com/en/pull-requests/how-tos/merge-and-close-pull-requests/optimizing-ci-for-stacked-pull-requests) limits expensive jobs to the lowest unmerged PR (`stack.base.ref == pull_request.base.ref`) or the top (`stack.position == stack.size`). Applying that to Cypress changes what gates a slice, so it needs a maintainer decision.

## Test stack

```bash
npm run docker:test:start       # start test containers
npm run docker:test:setup       # start as a new install: empty database, no Config.php
npm run docker:test:stop        # stop, keep volumes
npm run docker:test:rebuild     # rebuild images
npm run docker:test:down        # remove containers and volumes
npm run docker:test:reset:db    # rebuild the test database: Install.sql, then cypress/data/seed.sql
npm run docker:test:reset:db:clear # empty database, no Config.php: setup wizard
npm run test                    # all Cypress specs, headless
npm run test:open               # interactive
npm run test:php                # fast PHP regression suite
```

Dev stack: `npm run docker:dev:start`, `docker:dev:stop`, `docker:dev:logs`. Compose profiles: `test` and `ci` in `docker/docker-compose.yaml`; `ci-root`, `ci-subdir` and `ci-new-system` in `docker/docker-compose.parallel.yaml`; the dev stack in `docker/docker-compose.dev.yaml`. CI runs the `docker:ci:*` scripts from `package.json`.

Public image pulls in CI use an empty Docker client config (`scripts/ci/docker-pull.js`, and the CI test image build). The hosted runner's preconfigured Docker Hub login stays out of the request. A Docker Hub name is pulled from `mirror.gcr.io` and tagged back to the name Compose expects, so the pull does not spend the shared anonymous quota. A miss falls back to Docker Hub. A pull Docker Hub rejects as unauthorized fails once. Database regressions start MySQL or MariaDB from a job step (`scripts/ci/start-service-database.js`) on port 3306, because a service container is pulled before any step runs.

Artifacts: `cypress-artifacts-{run_id}` (logs, screenshots, videos) and `cypress-reports-{branch}`, under Actions, workflow run, Artifacts. `cypress-terminal-report` writes browser console output to `cypress/logs/`.

A check that runs locally belongs in the commit and pre-push checkpoint first (`git-workflow.md`). Exhaustive suites too expensive for every push, such as the full locale matrix, run on the full tier (`test-full-only.yml`).

## Shards

`api`, `admin-ui` and `ui` split across shards by recorded duration. Sharding reads `cypress/split-timings.json`, packs the longest specs first onto the lightest shard, and logs `shard N of M: …`.

- Each shard has its own Docker stack and database. Specs in a shard run one after another in path order.
- A spec's neighbours change when specs are added, removed or re-timed. A spec that depends on data another spec leaves behind passes in one split and fails in another. Fix the coupling in the spec; do not pin the split.
- A spec missing from the timings file gets the average duration. `npm run lint` fails on an entry for a spec that does not exist, a duplicate or an unsorted list.
- The quick tier keeps the timings current: each passing master quick run records its spec durations in the Actions cache (steps of `test-summary`), and the build ships the newest copy to every shard of a run.
- Cypress shards target 30 minutes; the 60-minute timeout only catches hangs. Each run's summary lists every shard's minutes, slowest first. Do not raise the timeout: rebalance, or add a shard when the average shard nears 30 minutes.
- To correct the timings by hand, run `node scripts/ci/split-timings.js update-run <quick-run-id>` (needs `GH_TOKEN`, `GITHUB_REPOSITORY`) and commit the file. The cache key carries the committed file's hash, so the commit replaces the cached timings.

## Install path

A site can live under `/churchcrm`. `npm run lint` (`subdir-safe urls`) fails on a root-relative or `./` literal handed to `fetch`, `$.ajax`, `url:`, `location`, `href`, `src`, `action` or `header('Location')` in `src/` and `webpack/`. It also scans `cypress/`, but only for constructions that bypass Cypress and discard the install path: a literal root-relative first argument to `new URL()`, a zero-arg `url()` call passed to `new URL()`, a raw `fetch('/…')`, or a `location.href` assignment. Cypress resolves root-relative paths in `cy.request` / `cy.visit` / `cy.intercept` against `baseUrl`, so those stay allowed. A line that is deliberately root-relative ends with `// subdir-ok: <reason>`. Build production URLs from `SystemURLs::getRootPath()` or `window.CRM.root`. Build test URLs that leave Cypress with `absoluteUrl()` from `cypress/support/urls.js`.

`cypress/e2e/ui/navigation/install-path-requests.spec.js` loads every page and fails on a same-origin request outside the install path. Bugs in server-built URLs, `.htaccess` or cookie paths show up in the full CI subdirectory run.

A form `action` that already includes `SystemURLs::getRootPath()` and is then passed to `cy.request` doubles the install path on subdirectory runs (see `cypress-testing.md` → Install path). The lint does not catch that dynamic construction; the full CI subdirectory suite does.

## Test database

The test database is built from two files, mounted in order by `docker/docker-compose*.yaml`: `src/mysql/install/Install.sql` (`00-install.sql`), then `cypress/data/seed.sql` (`10-seed.sql`). `npm run docker:test:reset:db` drops the database and loads both again. The `new-system` job starts empty and installs through the wizard.

`seed.sql` is test data only. `npm run lint` (`seed data only`) fails on a `CREATE TABLE` for an installed table or an `INSERT` without a column list.

- A schema change edits `Install.sql` and the upgrade script, never the seed. `db-schema-migration.md` covers dropped columns.
- The seed builds on the rows `Install.sql` ships: it adds fixture rows, updates the few defaults specs need changed, and keeps a `DELETE FROM` only for a pre-filled table whose contents the fixtures replace outright. It also keeps the custom-field and `groupprop_N` tables the app creates at run time, and an `ALTER TABLE … AUTO_INCREMENT` per table that needs it. `family_custom` and `person_custom` hold rows past the last family and person; a counter left at max+1 hands a new family an id those tables already hold, and every spec that creates a family then fails.
- `startNewRelease.js` appends the new version to the seed's `version_ver` insert at release start.
- Specs read seeded records by their documented ids and names. A spec that needs a record it changes creates its own.

## Cleanup guard

`cypress/support/e2e.js` counts rows per table before and after every spec file and fails the file when rows grew or shrank. `note_nte` growth is reported, not failed. A spec that cannot restore a table calls `cy.allowRowDrift(table, maxDelta, reason)`.

- Delete what the spec creates, in `after`, through the API. A failing cleanup assertion is a finding.
- A closed deposit refuses to delete its payments. Reopen it first: `POST /api/deposits/{id}` with `depositClosed: false`, then `DELETE`.
- Payments left on a seeded family cause the family delete API to return 403, which fails any later spec that deletes that family.
- A "row counts changed" failure follows another failure in the same spec file. Find the first failure.

## Triage a red run

1. Open the run summary for job links, results, durations, failed steps and Cypress artifacts. Each Cypress job's own summary lists its failed tests; `cypress-junit-*` holds the XML and assertions. A task or raw-fetch failure should include the URL, status and a short body snippet; if it does not, that is the first thing to add.
2. A cloud agent reading logs through an API gets one very long line. Save it to a file, split on `\n`, strip ANSI codes, and grep `❌`, `AssertionError` and `CypressError`.
3. `Expected '/people/family/new' to match /\/people\/family\/\d+$/` means the save failed, not the navigation. The PHP log is in the `cypress-artifacts-…` artifact (kept one day, with screenshots, videos and Docker logs) under `cypress/logs/php/`.
4. A red `test-new-system` that restores a database has a restore file problem: the restore page needs a full backup, so the spec restores one the app made.
5. A job that fails before any test body ran (checkout, install, runner loss) is the only case for a re-run. A failing test is never a flake until its cause is found.
6. `unauthorized: incorrect username or password` or `too many failed login attempts` on a public image pull is the runner's Docker Hub login. That response fails the job once; another attempt counts as another failed login.

## Verify without Docker

A cloud agent has no Docker, and Composer cannot download GitHub archives. For schema or seed changes:

1. `apt-get install mariadb-server` (the test image is `mariadb:10.11`), start `mariadbd`, and create scratch databases.
2. Load `Install.sql`, then `seed.sql`, into one. Load the previous seed into another.
3. Compare `information_schema.columns`, `statistics` and `tables.auto_increment` between them, and diff `mariadb-dump --no-create-info --complete-insert --order-by-primary` output.

Then say in the PR that CI is the first run of the specs.

## Pushing during CI

A push restarts every job. Batch fixes into one push. Hold optional review nits until the run settles, unless the run is still in its build step.
