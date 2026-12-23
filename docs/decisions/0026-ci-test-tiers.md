# CI test tiers: pull request, hourly master, full suite

> **BLUF**
> CI runs in three tiers. A pull request runs the smoke suite, the UI specs of the areas it touches, the API and setup wizard tests when its diff reaches them, and the PHP tests. Master runs the whole quick suite on a schedule instead of after every merge. The full suite runs on master a few times a day. A failing pull request then stops early and cheaply. A merge storm no longer floods the 20 shared runners, and every master commit is still covered by the next quick and full run. One pipeline runs all three tiers, and one green full run on a commit is its release verdict.

**Status:** Accepted by @dawoudio, 2026-12-23. Tier 1 ships in [#14203](https://github.com/ChurchCRM/CRM/pull/14203); tiers 2 and 3 in [#14204](https://github.com/ChurchCRM/CRM/pull/14204). The smoke tripwire, the combined PHP integration job and the single tiered pipeline ship in follow-up pull requests.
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
| 3. Master full | master, 03:17, 12:17, 17:17 and 22:17 Pacific, skipped when nothing testable changed; every `release/**` push; published releases | the whole quick suite, plus PHP 8.5 under `/churchcrm`, setup locales, the locale sweep, upgrades and database tier journeys; the release ZIP | install-path, locale, upgrade, and PHP-version breaks; it is the release verdict |

Any tier can run by hand on any branch through `workflow_dispatch`, for a risky change before merge.

## One pipeline, three triggers

- **`test-pipeline.yml` is the only test pipeline.** It takes one input, `tier`. `scripts/ci/test-tiers.js` holds what each tier runs as data: the stacks (PHP version and install path), the Cypress groups and their shard counts, the PHP images, whether the full-only jobs run, and the matrix width. The `changes` job turns it into the run's plan, so a tier change is a data change with a tooling test, not a set of per-job conditions.
- **Thin trigger workflows own when and how a run starts.** `pr-ci.yml` is the pr tier: pull request events, one concurrency group per PR, and the `actions: write` grant the smoke tripwire needs. `build-test-package.yml` is the quick tier: master hourly, pushes to `develop` and `hotfix/**`, the merge queue and dispatches. `build-test-full.yml` is the full tier: its schedule, `release/**` pushes, published releases and dispatches. Each keeps its own concurrency and token ceiling.
- **`test-summary` stays a job of the caller.** A job in a called workflow reports as `pipeline / <job>`, and the master ruleset requires the exact name `test-summary`. The pull request and quick callers each run a small `test-summary` job that passes when `pipeline / summary` found every required group green; the full caller runs `full-summary` the same way.
- **One green full run releases.** The full tier runs everything the quick tier runs and builds the ZIP, so `release-publish.yml` needs one green full run on the exact release commit (`scripts/release/release-ci-gate.js`). A commit without one gets it from a push to `release/<version>` or a dispatch of `build-test-full.yml` on a branch whose head is that commit.

## Tier 1 in #14203

- **Smoke suite** (`cypress/e2e/smoke/`). Each staff persona opens the main area of every app it reaches and is refused one walled area. The portal persona opens its pages. A staff member adds a person. A page fails on a server error, an uncaught JavaScript error, a missing script or stylesheet, a redirect away from the page, or a missing main landmark. The area map in `cypress/support/smoke-areas.js` lists who reaches what. Lint holds the suite to 150 tests, so it stays a few minutes long.
- **Area selection** (`scripts/ci/ui-area-map.json`, `selectUiSpecs()` in `scripts/ci/quick-changes.js`). On `pull_request` events, the Staff UI and Admin UI groups run only the specs of the areas the diff touches. Shared code, unmapped paths and selection errors run the whole UI suite. A shard with no specs passes without starting Cypress. Lint fails when a `cypress/e2e/ui*` folder is not mapped.
- **Why they ship together.** Selection skips areas a PR does not touch. The smoke suite still opens every area on every PR, so a change that breaks another area's page is caught before merge.

## Next

1. **Smoke tripwire.** Smoke runs beside the other groups, and on a pull request a smoke failure cancels the run, so a failing PR frees its runners after a few minutes. A gate that held the other groups until smoke passed would add those minutes to every green run. A fork PR gets a read-only token, so its run finishes as before.
2. **Narrowed runs skip the wait.** A PR that runs some UI areas has its own Cypress group, runs API and the setup wizard only when its diff reaches them, and gets one UI shard per 20 minutes of selected specs. On Dec 23, a kiosk-only PR ran its 3 specs in 1.3 to 2.3 minutes but waited about 25 minutes for a lane; API (about 21 minutes) and the setup wizard (about 16) set the wall time of every narrowed run; three empty Staff shards spent about 1.5 minutes each booting.
3. **Watch the schedules.** Hourly master quick CI costs about the same runner minutes as a run per merge did, but starts at a fixed minute, so pull requests keep their runners during a merge storm. A broken master is noticed within about 60 minutes plus one run. Move to every two hours if master runs still crowd out pull requests; that saves about 16 runner-hours a day.

## Measures

Track P50, P90 and P99 of PR push-to-green and PR job queue wait, and master runner-minutes per day, before and after each step. Smoke runs should stay under 5 minutes of specs. Add shards only when the slowest shard nears 35 minutes.
