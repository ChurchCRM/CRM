# CI test tiers: pull request, hourly master, full suite

> **BLUF**
> CI runs in three tiers. A pull request runs the smoke suite, the UI specs of the areas it touches, and the API, setup wizard and PHP tests. Master runs the whole quick suite on a schedule instead of after every merge. The full suite runs on master a few times a day. A failing pull request then stops early and cheaply. A merge storm no longer floods the 20 shared runners, and every master commit is still covered by the next quick and full run.

**Status:** Accepted by @dawoudio, 2026-12-23. Tier 1 ships in [#14203](https://github.com/ChurchCRM/CRM/pull/14203); tiers 2 and 3 in [#14204](https://github.com/ChurchCRM/CRM/pull/14204). The smoke tripwire and the combined PHP integration job ship in a follow-up pull request.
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
| 1. Pull request | every PR push | smoke suite; the UI specs of the touched areas (whole UI suite when shared or unmapped code changes); API; setup wizard; PHP tests | a broken page, a JavaScript error, or a permission wall in any area, for any persona; regressions in the areas the PR changed |
| 2. Master quick | master, hourly at :07, skipped when master already passed | the whole quick suite | a break between areas that tier 1 narrowed away; a bad interaction between merges |
| 3. Master full | master, 03:17, 12:17, 17:17 and 22:17 Pacific, skipped when nothing testable changed | everything, at the root and under `/churchcrm`; PHP 8.4 and 8.5; locales; upgrades | install-path, locale, upgrade, and PHP-version breaks |

Any tier can run by hand on any branch through `workflow_dispatch`, for a risky change before merge.

## Tier 1 in #14203

- **Smoke suite** (`cypress/e2e/smoke/`). Each staff persona opens the main area of every app it reaches and is refused one walled area. The portal persona opens its pages. A staff member adds a person. A page fails on a server error, an uncaught JavaScript error, a missing script or stylesheet, a redirect away from the page, or a missing main landmark. The area map in `cypress/support/smoke-areas.js` lists who reaches what. Lint holds the suite to 150 tests, so it stays a few minutes long.
- **Area selection** (`scripts/ci/ui-area-map.json`, `selectUiSpecs()` in `scripts/ci/quick-changes.js`). On `pull_request` events, the Staff UI and Admin UI groups run only the specs of the areas the diff touches. Shared code, unmapped paths and selection errors run the whole UI suite. A shard with no specs passes without starting Cypress. Lint fails when a `cypress/e2e/ui*` folder is not mapped.
- **Why they ship together.** Selection skips areas a PR does not touch. The smoke suite still opens every area on every PR, so a change that breaks another area's page is caught before merge.

## Next

1. **Smoke tripwire.** Smoke runs beside the other groups, and on a pull request a smoke failure cancels the run, so a failing PR frees its runners after a few minutes. A gate that held the other groups until smoke passed would add those minutes to every green run. A fork PR gets a read-only token, so its run finishes as before.
2. **Watch the schedules.** Hourly master quick CI costs about the same runner minutes as a run per merge did, but starts at a fixed minute, so pull requests keep their runners during a merge storm. A broken master is noticed within about 60 minutes plus one run. Move to every two hours if master runs still crowd out pull requests; that saves about 16 runner-hours a day.

## Measures

Track P50, P90 and P99 of PR push-to-green and PR job queue wait, and master runner-minutes per day, before and after each step. Smoke runs should stay under 5 minutes of specs. Add shards only when the slowest shard nears 35 minutes.
