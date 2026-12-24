# GitHub Actions

What each workflow in `.github/workflows/` does, what starts it, and what it starts next. The locale loop is explained in [locale-pipeline.md](locale-pipeline.md) and the release in [release-process.md](release-process.md); this page is the map that ties them together.

## Rules every workflow follows

- **Deterministic work only.** Actions logs on a public repo are world-readable, and a model API key handed to a job is reachable from its steps, forked-PR runs and leaked logs. AI agents (translation, reviews, release notes) run outside Actions with their own credentials.
- **Name the stage.** A workflow's display name is `<Area>: <what>` (`Locale: extract terms`). Its file name is `<area>-<what>.yml`.
- **Least privilege.** Every workflow sets a top-level `permissions:` (default `contents: read`) and raises it per job only where needed. A reusable workflow (`on: workflow_call`) is bounded by its caller job's `permissions:`; a called job that asks for more than the caller grants fails the whole run at startup. CI nests one level only: `build-test-package.yml` calls `test-cypress.yml` and `test-full-only.yml`, which call no reusable workflow (`tests/tooling/ci-workflow.test.js`). Only `semgrep` (a plain job) holds a write scope; the reusable-workflow callers and their called workflows request read scopes only, so a fork or bot token (read-only) can start the run (`tests/tooling/ci-workflow.test.js`).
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
| `CI: build, test and package` (`build-test-package.yml`) | Pull request to `master`/`develop`/`hotfix/**` (opened, synchronize, reopened, ready for review; no path filter): tier `pr`. Merge queue, push to `develop`/`hotfix/**`: tier `quick`. Release published, push to `release/**`: tier `full`. Dispatch: choose `quick` or `full`; `CI: schedule` dispatches `master` hourly at :07 (`quick`) and at 3:17, 12:17, 17:17 and 22:17 Pacific (`full`) with `scheduled=true`. A scheduled run ends green without testing when nothing tested changed since the last green run of its tier (`scripts/ci/full-suite-needed.js`). A push skips docs, agent files, Playwright artifacts, tooling config and other workflow files | The one CI workflow; the run title is `CI (<tier>) · <ref>`. `changes` picks the tier (`scripts/ci/test-tiers.js`) and plans the run (`scripts/ci/quick-changes.js`). `build` runs lint, the PHP tests on MariaDB 10.11 and packaging, and uploads `ChurchCRM-<version>.zip`. `php-integration` runs the PHP integration suite on MySQL 8.4, then MariaDB 11.8. `cypress` calls `test-cypress.yml` under one concurrency lane: smoke first, then the tier's shard matrix and the setup wizard (each shard is `.github/actions/cypress-shard`). `full-only` calls `test-full-only.yml` on the full tier, which also runs the node-only lint checks on Windows. Semgrep runs beside them. `test-summary`, the required check, links failures and timings and fails when a required group did not pass. On a pull request: the UI areas the diff touches on shards sized to them, API and setup wizard only when the diff reaches them; a draft skips Cypress. One green full run on a commit is what a release needs ([concurrency budget](../../.agents/skills/churchcrm/ci-test-infrastructure.md#concurrency-budget)) |
| `CI: schedule` (`ci-schedule.yml`) | `master` hourly at :07 and at 3:17, 12:17, 17:17 and 22:17 Pacific | Dispatches `build-test-package.yml` on `master` with tier `quick` (hourly) or `full`, and `scheduled=true`. The schedules live here because the hourly cron in `build-test-package.yml` never fired |
| `CI — Typecheck, Lint & Format` (`code-quality.yml`) | push to `master`/`develop`/`hotfix/**`; PRs | `npm run lint` (`scripts/lint/lint.js`): `tsc`, Biome format and lint, UI, icon and Cypress checks, seed data only, install-path URLs, shard timings, MySQL upgrade syntax, locale script tests |
| `Documentation` (`docs.yml`) | PR touching API routes or `docs/openapi/**`; manual dispatch | A PR generates and validates the OpenAPI specs. A dispatch on `master` regenerates them and opens or updates the `docs/openapi-specs` PR (release Phase 1, 1.7) |
| `CI: newcomer path` (`newcomer-path.yml`) | 06:37 UTC daily, manual | Walks the first-PR path on a runner with only Docker on `PATH`: `bash scripts/dev/setup-dev.sh --docker`, then `bash scripts/dev/pr-check.sh` with one spec and one page. Writes the validation block to the run summary and uploads the screenshots (7 days). A red run means a newcomer's setup is broken |

### Security and Docker

| Workflow (file) | Starts on | Does |
|---|---|---|
| `Security: Semgrep and CodeQL` (`security-analysis.yml`) | Mondays 06:00 UTC, manual | The weekly full scan of `master` for the Security tab: Semgrep (PHP/JS/config) and CodeQL (JS/TS, `security-extended`, `.github/codeql-config.yml`). Pull requests and CI runs scan in the `Security scan (Semgrep, CodeQL)` job of `build-test-package.yml`, with the same steps; its CodeQL steps run on the quick and full tiers and on a pull request only when the diff touches JavaScript or TypeScript (`run_codeql` from `quick-changes.js`), never on a draft, and skip generated and data paths (`paths-ignore`). The repository's CodeQL default setup is off |
| `Dependabot: PR fact-check` (`dependabot-review.yml`) | Dependabot PRs opened, updated or reopened; manual | One facts-only comment: packages bumped, major or minor, backing alert, transitive changes. Comments only; approval, merge and labels stay with maintainers |
| `Validate Docker development boundaries` (`docker-security-check.yml`) | PR touching the compose files | Checks the development compose files keep their security boundaries |
| `CI: validate Docker images` (`docker-release-check.yml`) | PR touching `docker/**` except the dev, test and CI compose files, or the docker release workflows | Archive validation and non-root startup of the production image, and the upgrade from the previous release image |
| `CI: validate compose security` (`docker-compose-check.yml`) | PR touching `docker/docker-compose*.yaml` or `docker/production/**` | Port binds and secrets of every compose file (`tests/docker/test-compose-security.test.js`) |
| `Docker: publish dev image` (`dev-image-publish.yml`) | `master` changes to the dev Dockerfile, Apache configuration or workflow; manual on `master` | Publishes `ghcr.io/churchcrm/crm-dev:latest` for Linux amd64 and arm64, then verifies anonymous pulls and the Docker CLI and Compose plugin on native runners. After the first publication, set the [package visibility](https://github.com/orgs/ChurchCRM/packages/container/crm-dev/settings) to Public and rerun the failed verification jobs. GHCR creates new packages as private by default. |
| `Build & Push Docker Images` (`docker-release.yml`) | release published, manual | Waits up to 5 minutes for the real tag when the event still carries a placeholder `untagged-` tag. Downloads and verifies the published release, builds and pushes the image to DockerHub (`DOCKERHUB_USERNAME`, `DOCKERHUB_TOKEN`) |

### Locale

`Locale: extract terms`, `Locale: check translations` and `Locale: terms guard`: see [locale-pipeline.md](locale-pipeline.md#workflows). The POEditor workflows are removed ([#11416](https://github.com/ChurchCRM/CRM/issues/11416)); translations live in the repo and are reviewed in repository PRs.

### Release

| Workflow (file) | Starts on | Does |
|---|---|---|
| `Release & Start Next` (`release-publish.yml`) | manual | Requires one passing full CI run on the supplied release SHA with its ZIP, creates a **draft** release from that ZIP, writes the release-notes context artifact, then calls `Release: start next version` |
| `Release: start next version` (`release-prepare.yml`) | manual, or called by `Release & Start Next` | Bumps the version, pushes `build/<version>` and opens the "Start `<version>` release" PR |
| `Release: bookkeeping` (`release-bookkeeping.yml`) | release published, manual | Waits up to 5 minutes for the real tag when the event still carries a placeholder `untagged-` tag, syncs the changelog file and `CHANGELOG.md` table, advances the CRM release milestone, then sends `crm-released` to the docs repo (`DOCS_RELEASE_TOKEN`), which owns its own milestones and merge |

Publishing the draft is a person's click. That `release: published` event then starts `Build & Push Docker Images`, `Release: bookkeeping` and the full CI upgrade tests.

### Repository upkeep

| Workflow (file) | Starts on | Does |
|---|---|---|
| `Issues: weekly metrics` (`weekly-issue-metrics.yml`) | Mondays 00:00 UTC, manual | Attaches responsiveness for issues created in the past 30 days (open and closed), full open-backlog metrics, age buckets, and the ten oldest issues to the run summary and a downloadable `weekly-issue-metrics.md` artifact (90 days). Scheduled runs cover all milestones, including unassigned issues. Manual runs accept an optional exact milestone title, including closed milestones, applied to both queries and the age table. Excludes `automated-report` issues and uses read-only repository permissions. |
| `Issues: hygiene` (`issue-management.yml`) | issue opened, Mondays 02:00 UTC, manual | Security guard on new issues, stale marking, review of closed stale issues. After 45 quiet days it asks the reporter to reply (that keeps it open). No reply closes it 14 days later. Exempt: `Security`, `security-delete-required`, `Epic`, `good first issue`. At most 30 items per Monday. |
| `Issues: merge close-out` (`merge-close-out.yml`) | PR merged, manual | Puts the merged PR and every issue it `Fixes` on the PR milestone, or on the `package.json` version when the PR has none, and closes those issues if they are still open. Only `Fixes` counts; a mention does not |
| `Marketing: capture screenshots & videos` (`marketing-capture-assets.yml`) | manual, release published | Captures English first, then 7 more locales (3 devices each), merges them, uploads the artifact `marketing-visuals-<run id>` (30 days) and, on release tags, starts `Publish visuals` in `ChurchCRM/visuals`, which serves it at https://cdn.churchcrm.io/. Starts independently when the maintainer publishes the release. Opens no PR |
| `Marketing: check English captures` (`marketing-capture-check.yml`) | 05:17 UTC daily, manual, ready (non-draft) pull requests that change `playwright/**` or the capture action | English only: setup videos and English screenshots. Uploads `marketing-locale-en-<run id>` for the run. Does not capture other locales and does not publish. |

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
| `Documentation` opens the `docs/openapi-specs` PR | nothing | itself | PR opened with `GITHUB_TOKEN`; the job reports `test-summary` on it |
| draft release created | nothing | docker, bookkeeping | `published` fires only when a person publishes |

## Planned

- Locale items: see [locale-pipeline.md](locale-pipeline.md#planned).
- One READY / BLOCKED report before releasing.
- Rename workflows whose display names lack the `<Area>: <what>` form (`CI — Typecheck, Lint & Format`, `Documentation`, `Release & Start Next`, `Validate …`, `Build & Push Docker Images`) when you next touch them.
