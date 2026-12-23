# GitHub Actions

What each workflow in `.github/workflows/` does, what starts it, and what it starts next. The locale loop is explained in [locale-pipeline.md](locale-pipeline.md) and the release in [release-process.md](release-process.md); this page is the map that ties them together.

## Rules every workflow follows

- **Deterministic work only.** Actions logs on a public repo are world-readable, and a model API key handed to a job is reachable from its steps, forked-PR runs and leaked logs. AI agents (translation, reviews, release notes) run outside Actions with their own credentials.
- **Name the stage.** A workflow's display name is `<Area>: <what>` (`Locale: extract terms`). Its file name is `<area>-<what>.yml`.
- **Least privilege.** Every workflow sets a top-level `permissions:` (default `contents: read`) and raises it per job only where needed. A reusable workflow (`on: workflow_call`) is bounded by its caller job's `permissions:`; a called job that asks for more than the caller grants fails the whole run at startup, so `test-pipeline.yml` and `test-cypress.yml` leave the smoke tripwire to inherit the caller's token.
- **One chain, no loops.** A workflow may start the next stage; nothing may start an earlier one. Triggers are scoped by `paths:` to what only the previous stage produces (see [Chains](#chains-and-why-they-do-not-loop)).
- **Settle bursts once, before a chain starts.** A scheduler outside Actions dispatches `Locale: extract terms` once, about 15 minutes after the last merge to `master` that touches `src/**` outside `src/locale/i18n/**`, so several merges become one extraction. Later stages in the same chain do not wait. A manual dispatch runs the extraction immediately. Give each workflow a `run-name:` that says what the run does, so the Actions list does not show the triggering commit's title.
- **Idempotent steps.** A re-run, a manual run and a scheduled run must be safe. A trigger decides *when* a workflow runs, not *what* it does.
- **Events from `GITHUB_TOKEN` do not chain.** A push, PR or merge made with `GITHUB_TOKEN` starts no other workflow (only `workflow_dispatch` / `repository_dispatch` do). One exception: `pull_request` events (`opened`, `synchronize`, `reopened`) on a PR that `GITHUB_TOKEN` opened or updated create runs that wait for approval instead of starting. Stages that must chain are started by a person's merge, a GitHub App, or an explicit `gh workflow run`.
- **Queue what publishes, cancel what is superseded.** Builds and checks cancel an older run when a newer one starts. `Locale: extract terms` queues its extraction (`cancel-in-progress: false`). Release, bookkeeping and Docker publish queue the same way.

## Branches

The prefix says who made the branch and what it is for.

| Branch | Made by | Purpose |
|---|---|---|
| `locale/**` | Locale workflows and the translation agent | See [locale-pipeline.md](locale-pipeline.md#branches) |
| `build/<version>` | `Release: start next version` | The "Start `<version>` release" PR that bumps `package.json` |
| `release/**`, `hotfix/**` | maintainers | Full CI runs on every `release/**` push; quick CI on every `hotfix/**` push |
| `fix/issue-N-short`, `fix/short`, `ci/short`, `feature/short` | contributors | See `.agents/skills/churchcrm/git-workflow.md` |
| `dependabot/**` | Dependabot | Dependency bumps; `Dependabot: PR fact-check` comments on them |

## Workflows

### Build, test and quality

| Workflow (file) | Starts on | Does |
|---|---|---|
| `CI: test pipeline` (`test-pipeline.yml`) | called by the three workflows below, with a tier | The one test pipeline. A `changes` job classifies the diff (`scripts/ci/quick-changes.js`) and writes the tier plan (`scripts/ci/test-tiers.js`). `build` runs lint, the PHP tests on MariaDB 10.11 and packaging, and uploads `ChurchCRM-<version>.zip`. `php-integration` runs the PHP integration suite on MySQL 8.4, then MariaDB 11.8. `cypress` calls `test-cypress.yml`: the PHP 8.4 smoke group, the tier's matrix of duration-balanced shards (`test-cypress-suite.yml`, one shard on one stack) and the setup wizard, under one concurrency lane. `full-only` calls `test-full-only.yml` on the full tier. Semgrep runs beside them. `summary` checks the required groups and links failures and timings; its verdict feeds the caller's summary job. A PHP-test-only change skips the Cypress groups and a change only to files CI neither runs nor ships skips every test group; the summary names the groups the filter skipped. Details and triage: [`ci-test-infrastructure.md`](../../.agents/skills/churchcrm/ci-test-infrastructure.md) |
| `CI: pull request` (`pr-ci.yml`) | PR to `master`/`develop`/`hotfix/**` (opened, synchronize, reopened, ready for review); no path filter | The pr tier: smoke for every persona and area, the Staff UI and Admin UI specs of the areas the diff touches (`scripts/ci/ui-area-map.json`) on shards sized to them, API and the setup wizard when the diff reaches them, and PHP tests, at the root on PHP 8.4. A run of some UI areas skips the two shared Cypress lanes. A draft skips the Cypress groups. A smoke failure cancels the run (not on fork PRs, whose token is read-only). Reports `test-summary`, the required check |
| `CI: build, test and package (quick)` (`build-test-package.yml`) | push to `develop` and `hotfix/**`; merge queue; `master` hourly at :07 (a run ends green without testing when `master` already passed, `scripts/ci/full-suite-needed.js`); manual. A push skips docs, agent files, Playwright artifacts, tooling config and workflow files outside the test pipeline | The quick tier: the whole quick suite at the root on PHP 8.4. Reports `test-summary` for the merge queue. Master runs refresh the Cypress shard timings |
| `CI: build, test and package (full suite)` (`build-test-full.yml`) | 3:17 AM, 12:17 PM, 5:17 PM and 10:17 PM Pacific, manual, release published, push to `release/**`. A scheduled run with no testable change since the last green run ends green without testing (`scripts/ci/full-suite-needed.js`) | The full tier: the quick tier's content, PHP 8.5 under `/churchcrm`, setup locales, the full locale sweep, upgrade tests and database tier journeys. Builds the release ZIP; one green full run on a commit is what a release needs. Reports `full-summary` ([concurrency budget](../../.agents/skills/churchcrm/ci-test-infrastructure.md#concurrency-budget)) |
| `CI — Typecheck, Lint & Format` (`code-quality.yml`) | push to `master`/`develop`/`hotfix/**`; PRs | `npm run lint` (`scripts/lint/lint.js`): `tsc`, Biome format and lint, UI, icon and Cypress checks, seed data only, install-path URLs, shard timings, MySQL upgrade syntax, locale script tests |
| `Documentation` (`docs.yml`) | push or PR touching API routes or `docs/openapi/**` | Generates and validates the OpenAPI specs; on `master` it commits the regenerated specs back (its own output paths are excluded from the trigger) |
| `CI: newcomer path` (`newcomer-path.yml`) | 06:37 UTC daily, manual | Walks the first-PR path on a runner with only Docker on `PATH`: `bash scripts/dev/setup-dev.sh --docker`, then `bash scripts/dev/pr-check.sh` with one spec and one page. Writes the validation block to the run summary and uploads the screenshots (7 days). A red run means a newcomer's setup is broken |

### Security and Docker

| Workflow (file) | Starts on | Does |
|---|---|---|
| `Security: Semgrep` (`security-analysis.yml`) | push to `master`/`develop`, PR to `master`, Mondays 06:00 UTC, manual | Semgrep (PHP/JS/config). CodeQL (JS/TS, `security-extended`) runs through the repository's code scanning default setup, not a workflow file |
| `Dependabot: PR fact-check` (`dependabot-review.yml`) | Dependabot PRs opened, updated or reopened; manual | One facts-only comment: packages bumped, major or minor, backing alert, transitive changes. Comments only; approval, merge and labels stay with maintainers |
| `Validate Docker development boundaries` (`docker-security-check.yml`) | PR touching the compose files | Checks the development compose files keep their security boundaries |
| `CI: validate Docker images` (`docker-release-check.yml`) | PR touching `docker/**` except the dev, test and CI compose files, or the docker release workflows | Archive validation and non-root startup of the production image, and the upgrade from the previous release image |
| `CI: validate compose security` (`docker-compose-check.yml`) | PR touching `docker/docker-compose*.yaml` or `docker/production/**` | Port binds and secrets of every compose file (`tests/docker/test-compose-security.test.js`) |
| `Build & Push Docker Images` (`docker-release.yml`) | release published, manual | Downloads and verifies the published release, builds and pushes the image to DockerHub (`DOCKERHUB_USERNAME`, `DOCKERHUB_TOKEN`) |

### Locale

`Locale: extract terms`, `Locale: check translations` and `Locale: terms guard`: see [locale-pipeline.md](locale-pipeline.md#workflows). The POEditor workflows are removed ([#11416](https://github.com/ChurchCRM/CRM/issues/11416)); translations live in the repo and are reviewed in repository PRs.

### Release

| Workflow (file) | Starts on | Does |
|---|---|---|
| `Release & Start Next` (`release-publish.yml`) | manual | Requires one passing full CI run on the supplied release SHA with its ZIP, creates a **draft** release from that ZIP, writes the release-notes context artifact, then calls `Release: start next version` |
| `Release: start next version` (`release-prepare.yml`) | manual, or called by `Release & Start Next` | Bumps the version, pushes `build/<version>` and opens the "Start `<version>` release" PR |
| `Release: bookkeeping` (`release-bookkeeping.yml`) | release published, manual | Stops on a placeholder tag, syncs the changelog file and `CHANGELOG.md` table, advances the CRM release milestone, then sends `crm-released` to the docs repo (`DOCS_RELEASE_TOKEN`), which owns its own milestones and merge |

Publishing the draft is a person's click. That `release: published` event then starts `Build & Push Docker Images`, `Release: bookkeeping` and the full CI upgrade tests.

### Repository upkeep

| Workflow (file) | Starts on | Does |
|---|---|---|
| `Issues: weekly metrics` (`weekly-issue-metrics.yml`) | Mondays 00:00 UTC, manual | Attaches responsiveness for issues created in the past 30 days (open and closed), full open-backlog metrics, age buckets, and the ten oldest issues to the run summary and a downloadable `weekly-issue-metrics.md` artifact (90 days). Scheduled runs cover all milestones, including unassigned issues. Manual runs accept an optional exact milestone title, including closed milestones, applied to both queries and the age table. Excludes `automated-report` issues and uses read-only repository permissions. |
| `Issues: hygiene` (`issue-management.yml`) | issue opened, Mondays 02:00 UTC, manual | Security guard on new issues, stale marking, review of closed stale issues. After 45 quiet days it asks the reporter to reply (that keeps it open). No reply closes it 14 days later. Exempt: `Security`, `security-delete-required`, `Epic`, `good first issue`. At most 30 items per Monday. |
| `Issues: merge close-out` (`merge-close-out.yml`) | PR merged, manual | Puts the merged PR and every issue it `Fixes` on the PR milestone, or on the `package.json` version when the PR has none, and closes those issues if they are still open. Only `Fixes` counts; a mention does not |
| `Marketing: capture screenshots & videos` (`marketing-capture-assets.yml`) | manual, release published | Captures English first, then 7 more locales (3 devices each), merges them, uploads the artifact `marketing-visuals-<run id>` (30 days) and, on release tags, starts `Publish visuals` in `ChurchCRM/visuals`, which serves it at https://cdn.churchcrm.io/. Starts independently when the maintainer publishes the release. Opens no PR |
| `Marketing: check English captures` (`marketing-capture-check.yml`) | 05:17 UTC daily, manual | English only: setup videos and English screenshots. Uploads `marketing-locale-en-<run id>` for the run. Does not capture other locales and does not publish. |

### Shared building blocks

Composite actions in `.github/actions/`: `checkout-node-npm` (Node from `.nvmrc`, cached `npm ci`), `composer-install` (PHP 8.4, cached Composer), `wait-for-server` (poll a URL), `run-cypress-tests` (Cypress with JUnit and debug artifacts).

## Chains and why they do not loop

The locale chains and their merge table are in [locale-pipeline.md](locale-pipeline.md#why-it-does-not-loop).

```
Release   Release & Start Next ─► draft release + build/<next> PR
          person publishes ─► Build & Push Docker Images · Release: bookkeeping · full CI upgrade tests
```

| Merge or event | Starts | Does not start | Why |
|---|---|---|---|
| `Documentation` commits specs | nothing | itself | commit made with `GITHUB_TOKEN`, and `docs/openapi/generated/**` is excluded |
| draft release created | nothing | docker, bookkeeping | `published` fires only when a person publishes |

## Planned

- Locale items: see [locale-pipeline.md](locale-pipeline.md#planned).
- One READY / BLOCKED report before releasing.
- Rename workflows whose display names lack the `<Area>: <what>` form (`CI: build, test and package (full suite)`, `CI — Typecheck, Lint & Format`, `Documentation`, `Release & Start Next`, `Validate …`, `Build & Push Docker Images`) when you next touch them.
