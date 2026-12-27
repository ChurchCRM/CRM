# CI test tiers: pull request, hourly master, full suite

> **BLUF**
> CI runs in three tiers. A pull request runs the smoke suite, the UI specs of the areas it touches, the API and setup wizard tests when its diff reaches them, and the PHP tests. Master runs the whole quick suite on a schedule instead of after every merge. The full suite runs on master a few times a day. A failing pull request then stops early and cheaply. A merge storm no longer floods the 20 shared runners, and every master commit is still covered by the next quick and full run. One workflow runs all three tiers, and one green full run on a commit is its release verdict.

**Status:** Accepted by @dawoudio, 2026-12-23. Tier 1 ships in [#14203](https://github.com/ChurchCRM/CRM/pull/14203); tiers 2 and 3 in [#14204](https://github.com/ChurchCRM/CRM/pull/14204). The combined PHP integration job, narrowed pull request runs and the single CI workflow ship in [#14210](https://github.com/ChurchCRM/CRM/pull/14210) and [#14218](https://github.com/ChurchCRM/CRM/pull/14218).
**Epic:** [#14012](https://github.com/ChurchCRM/CRM/issues/14012)

## Why

Data from 2026-12-09 to 12-23:

- **Runners are the bottleneck.** GitHub Free gives the organization 20 concurrent jobs. A quick run takes up to 14 of them, and a full run 8 for about two hours.
- **Merges land in storms.** Master averaged 78 merges a day, with up to 32 in one hour. Quick CI ran on master 549 times. 372 of those runs were cancelled, and the cancelled runs still burned 36% of master's runner minutes.
- **PRs queue behind master.** PR jobs waited 0 minutes at the median, but 94 minutes at P90.
- **The Staff UI suite is the long pole.** It is 381 specs and about 86 minutes of spec time, split over 4 shards. About one runner in three is 1.5× slower, so the slowest shard decides each run at 31 to 39 minutes.
- **Most PRs touch one area.** In a simulation of the 318 PRs merged Dec 16 to 22, running only the touched areas would have cut 20% of UI spec time.

## The tiers

| Tier | Runs on | Runs | Catches |
|---|---|---|---|
| 1. Pull request | every PR push | smoke suite; the UI specs of the touched areas on shards sized to them (whole UI suite when shared or unmapped code changes); API and setup wizard when the diff reaches them; PHP tests | a broken page, a JavaScript error, or a permission wall in any area, for any persona; regressions in the areas the PR changed |
| 2. Master quick | master, hourly at :07, skipped when master already passed | the whole quick suite | a break between areas that tier 1 narrowed away; a bad interaction between merges |
| 3. Master full | master, 03:17, 12:17, 17:17 and 22:17 Pacific, skipped when nothing testable changed; every `release/**` push; published releases | the whole quick suite, plus the PHP 8.5 suite at the root and under `/churchcrm`, the setup wizard (whole suite at the root, wizard and install path under `/churchcrm`), the locale sweep, upgrades and database tier journeys; the release ZIP | install-path, locale, upgrade, and PHP-version breaks; it is the release verdict |

Any tier can run by hand on any branch through `workflow_dispatch`, for a risky change before merge.

## One workflow, a tier per run

- **`build-test-package.yml` is the only CI entry point.** It carries every trigger but the schedules: `ci-schedule.yml` holds both crons and dispatches it with the tier and `scheduled=true`. Its `changes` job picks the tier (`tierFor()` in `scripts/ci/test-tiers.js`): pull request → `pr`; merge queue and `develop`/`hotfix/**` pushes → `quick`; published releases and `release/**` pushes → `full`; a dispatch, scheduled or manual → its `tier` input. The run title (`CI (<tier>) · <ref>`) and the run concurrency repeat that mapping as expressions, and a tooling test holds all three equal.
- **Tiers are data.** `scripts/ci/test-tiers.js` holds what each tier runs: the stacks (PHP version and install path), the Cypress groups and shard counts, the PHP images, whether the full-only jobs run, and the matrix width. The `changes` job turns it into the run's plan, so a tier change is a data change with a tooling test.
- **One level of reusable workflows.** The entry calls `test-cypress.yml` (the shard matrix, the setup wizard) and `test-full-only.yml`; neither calls another. The Cypress phase is one called job so one concurrency group holds all of its groups; a job-level group on a matrix job would hold each cell instead. Each shard's steps are one composite action, `.github/actions/cypress-shard`.
- **Smoke goes first, outside the lane.** Smoke is its own job of the entry and the `cypress` job needs it, so a smoke failure stops the run before it takes a lane or runners, on fork pull requests too. Behind the lane, smoke waited 53 minutes on one PR and 16 on another.
- **`test-summary` is a job of the entry file.** The master ruleset requires that exact name; every tier reports it.
- **One green full run releases.** The full tier runs everything the quick tier runs and builds the ZIP, so `release-publish.yml` needs one green full-tier run on the exact release commit (`scripts/release/release-ci-gate.js` reads the run title and the job names). Start one with `gh workflow run build-test-package.yml -f tier=full --ref <branch>` on a branch whose head is that commit.

## Tier 1 in #14203

- **Smoke suite** (`cypress/e2e/smoke/`). Each staff persona opens the main area of every app it reaches and is refused one walled area. The portal persona opens its pages. A staff member adds a person. A page fails on a server error, an uncaught JavaScript error, a missing script or stylesheet, a redirect away from the page, or a missing main landmark. The area map in `cypress/support/smoke-areas.js` lists who reaches what. Lint holds the suite to 150 tests, so it stays a few minutes long.
- **Area selection** (`scripts/ci/ui-area-map.json`, `selectUiSpecs()` in `scripts/ci/quick-changes.js`). On `pull_request` events, the Staff UI and Admin UI groups run only the specs of the areas the diff touches. Shared code, unmapped paths and selection errors run the whole UI suite. A shard with no specs passes without starting Cypress. Lint fails when a `cypress/e2e/ui*` folder is not mapped.
- **Why they ship together.** Selection skips areas a PR does not touch. The smoke suite still opens every area on every PR, so a change that breaks another area's page is caught before merge.

## Next

1. **Smoke first.** The lane's queue started smoke after the other cells (run 51438752985: smoke at 22:36, API and Staff at 22:27 to 22:34), so a cancel-on-failure tripwire freed nothing. Smoke is now its own job ahead of the lane and the Cypress job waits for it, which adds its few minutes to every green run and stops a failing one before it takes a lane or runners.
2. **Narrowed runs skip the wait.** A PR that runs some UI areas has its own Cypress group, runs API and the setup wizard only when its diff reaches them, and gets one UI shard per 20 minutes of selected specs. On Dec 23, a kiosk-only PR ran its 3 specs in 1.3 to 2.3 minutes but waited about 25 minutes for a lane; API (about 21 minutes) and the setup wizard (about 16) set the wall time of every narrowed run; three empty Staff shards spent about 1.5 minutes each booting.
3. **Watch the schedules.** Hourly master quick CI costs about the same runner minutes as a run per merge did, but starts at a fixed minute, so pull requests keep their runners during a merge storm. A broken master is noticed within about 60 minutes plus one run. Move to every two hours if master runs still crowd out pull requests; that saves about 16 runner-hours a day.

## Measures

Track P50, P90 and P99 of PR push-to-green and PR job queue wait, and master runner-minutes per day, before and after each step. Smoke runs should stay under 5 minutes of specs. Add shards only when the slowest shard nears 35 minutes.
