# GitHub Actions

What each workflow in `.github/workflows/` does, what starts it, and what depends on it. The locale loop is explained in [locale-pipeline.md](locale-pipeline.md) and the release in [release-process.md](release-process.md); this page is the map that ties them together. Times are Pacific unless marked UTC. Cron rows give the UTC clock and, in brackets, the Pacific clock in winter.

## Rules every workflow follows

- **Deterministic work only.** Actions logs on a public repo are world-readable, and a model API key handed to a job is reachable from its steps, forked-PR runs and leaked logs. AI agents (translation, reviews, release notes) run outside Actions with their own credentials.
- **Name the stage.** A workflow's display name is `<Area>: <what>` (`Locale: extract terms`). Its file name is `<area>-<what>.yml`.
- **Least privilege.** Every workflow sets a top-level `permissions:` (default `contents: read`) and raises it per job only where needed. A reusable workflow (`on: workflow_call`) is bounded by its caller job's `permissions:`; a called job that asks for more than the caller grants fails the whole run at startup. CI nests one level only: `build-test-package.yml` calls `test-cypress.yml` and `test-full-only.yml`, which call no reusable workflow (`tests/tooling/ci-workflow.test.js`).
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
| `release/**` | maintainers | Push runs the full CI tier |
| `hotfix/**` | maintainers | Push runs the quick CI tier |
| `fix/issue-N-short`, `fix/short`, `ci/short`, `feature/short` | contributors | See `.agents/skills/churchcrm/git-workflow.md` |
| `dependabot/**` | Dependabot | Dependency bumps. `Dependabot: PR fact-check` is dispatched by hand for one PR |

## Workflows

Every row lists what starts the workflow, what it runs, and what depends on it. "Needed by" names the required check, a release gate or a test that reads the file; `—` means nothing in the repo depends on it.

### Build, test and quality

| Workflow (file) | Starts on | Does | Needed by |
|---|---|---|---|
| `CI: build, test and package` (`build-test-package.yml`) | Pull request to `master`, `develop` or `hotfix/**` (opened, synchronize, reopened, ready_for_review; no path filter): tier `pr`. Merge queue, push to `develop` or `hotfix/**`: tier `quick`. Push to `release/**` and release published: tier `full`. Dispatch: `tier` (`quick` or `full`) and `scheduled`. Pushes to `master` do not start it; `CI: schedule` does. A push skips docs, agent files, Playwright artifacts, tooling config and workflow files other than its own and the two reusable ones | The one CI workflow; the run title is `CI (<tier>) · <ref>`. `changes` picks the tier (`scripts/ci/test-tiers.js`) and plans the run (`scripts/ci/quick-changes.js`). `build` runs lint, the PHP tests on MariaDB 10.11 and packaging, and uploads `ChurchCRM-<version>.zip`. `php-integration` runs the PHP integration suite on MySQL 8.4 and MariaDB 11.8. `smoke` runs the smoke suite as soon as `build` is green, outside any lane, so a broken run fails in minutes whatever the queue. `cypress` needs it and calls `test-cypress.yml` under one concurrency lane. `full-only` calls `test-full-only.yml` on the full tier. `semgrep` (`Security scan (Semgrep, CodeQL)`) runs Semgrep and uploads SARIF, then CodeQL (JavaScript/TypeScript, `.github/codeql-config.yml`). `phpstan` runs static analysis (`phpstan.neon`, locally `npm run test:phpstan`). `test-summary` links failures and timings and fails when a required group did not pass. On a pull request the diff picks the Cypress shards; a draft skips Cypress. The bot terms PR (`locale/terms/**` head) skips `changes` and `test-summary`, and so every job that needs `changes`. One green full run on a commit is what a release needs ([concurrency budget](../../.agents/skills/churchcrm/ci-test-infrastructure.md#concurrency-budget)) | Required check `test-summary` (master ruleset). `scripts/release/release-ci-gate.js` reads the run title and the `test-summary` and `E2E testing / …` check names for the release SHA |
| `CI: schedule` (`ci-schedule.yml`) | `master` cron `7 * * * *` (hourly at :07, quick) and `17 3,12,17,22 * * *` with `timezone: America/Los_Angeles` (full at 3:17, 12:17, 17:17, 22:17 Pacific) | Dispatches `build-test-package.yml` on `master` with `tier` and `scheduled=true`. The schedules live here because the cron in `build-test-package.yml` never fired. A scheduled run ends green without testing when its tier already passed the same code (`scripts/ci/full-suite-needed.js`) | The only source of `master` CI runs |
| `CI: Cypress groups` (`test-cypress.yml`) | Reusable: `workflow_call` from `build-test-package.yml` | The shard matrix from `scripts/ci/test-tiers.js` (each shard is `.github/actions/cypress-shard`), and the setup wizard group | `build-test-package.yml` (`cypress` job) |
| `CI: full-tier jobs` (`test-full-only.yml`) | Reusable: `workflow_call` from `build-test-package.yml` when the diff needs the full-only jobs | Windows lint (`lint-windows`, `node scripts/lint/lint.js --node-only`), the allowed-to-fail PHP 8.6 unit and integration job (`php-8-6`), setup wizard (root and subdirectory, PHP 8.5), locale sweeps, MySQL and MariaDB upgrades, tier journeys, and MariaDB 12.3 smoke (`smoke-mariadb-12`). Up to 120 minute timeouts | `build-test-package.yml` (`full-only` job) |
| `CI: validate Docker images` (`docker-release-check.yml`) | PR touching `docker/**` or `tests/docker/**` or the docker release workflows, except the dev, test and CI compose files and Markdown; dispatch | `production` job: archive validation and non-root start of the production image. `upgrade` job: upgrade from the previous release image | — |
| `CI: validate compose security` (`docker-compose-check.yml`) | PR touching `docker/docker-compose*.yaml`, `docker/production/**`, `tests/docker/test-compose-security.test.js` or itself; dispatch | `compose` job: port binds and secrets of every compose file | — |
| `CI: publish prebuilt test image` (`ci-image-publish.yml`) | Push to `master` touching the test image Dockerfile, `docker/apache/default.conf`, `scripts/ci/ci-test-image.sh` or itself; dispatch | `publish` job (one per PHP version): builds and pushes the prebuilt test image through `scripts/ci/ci-test-image.sh` | `scripts/ci/ci-test-image.sh`, used by `build-test-package.yml` |
| `Docker: publish dev image` (`dev-image-publish.yml`) | Push to `master` touching `docker/Dockerfile.churchcrm-apache-php8`, `docker/apache/default.conf` or itself; dispatch | `publish` (ChurchCRM/CRM `master` only) builds and pushes `ghcr.io/churchcrm/crm-dev:latest` for linux/amd64 and linux/arm64 (`dev` target). `verify` pulls it anonymously on native amd64 and arm64 runners and checks the bundled Docker CLI and Compose plugin. GHCR creates the package private; after the first publication set [package visibility](https://github.com/orgs/ChurchCRM/packages/container/crm-dev/settings) to Public and rerun the failed verification jobs | `scripts/dev/setup-dev.sh` (`--docker-prebuilt`) |
| `CI: newcomer path` (`newcomer-path.yml`) | cron `37 6 * * *` UTC [22:37 Pacific]; dispatch | Walks the first-PR path on a runner with only Docker on `PATH`: `bash scripts/dev/setup-dev.sh --docker`, then `bash scripts/dev/pr-check.sh` with one spec and one page. Writes the validation block to the run summary and uploads the screenshots (7 days). A red run means a newcomer's setup is broken | — |
| `Docs: OpenAPI specs` (`docs.yml`) | PR touching `src/api/routes/**`, `src/admin/routes/api/**`, `src/kiosk/routes/api/**`, `src/plugins/routes/api/**` or `docs/openapi/**` (not `docs/openapi/generated/**`); dispatch | `validate` (pull requests): generates the public and private OpenAPI specs and validates them. `specs-pr` (dispatch on `master`): regenerates them, opens or updates the `docs/openapi-specs` PR and reports `test-summary` on it | [release-process.md](release-process.md) (Phase 1, 1.7) |

### Security and Docker

| Workflow (file) | Starts on | Does | Needed by |
|---|---|---|---|
| `Security: Semgrep and CodeQL` (`security-analysis.yml`) | cron `0 6 * * 1` UTC [Sunday 10 PM Pacific]; dispatch | Weekly full Semgrep scan with `security-events: write`, so `master` keeps a fresh result in the Security tab. PR and push scans run in `build-test-package.yml`. The workflow is disabled in the Actions UI; the file is unchanged | `tests/tooling/ci-workflow.test.js` (compares its scan config with `build-test-package.yml`) |
| `Dependabot: PR fact-check` (`dependabot-review.yml`) | Dispatch only, with the PR number in `pr`. No automatic trigger | `pull_request_target` job that runs `scripts/maintainer/dependabot-review.js` on the base checkout and posts one facts-only comment (packages, major or minor, backing alert, transitive changes). It never checks out the PR head, calls no model, and never approves, merges or labels | — (the written review is the `/dependabot-review` skill) |

### Locale

`Locale: extract terms`, `Locale: check translations` and `Locale: terms guard`: see [locale-pipeline.md](locale-pipeline.md#workflows). The POEditor workflows are removed ([#11416](https://github.com/ChurchCRM/CRM/issues/11416)); translations live in the repo and are reviewed in repository PRs.

| Workflow (file) | Starts on | Does | Needed by |
|---|---|---|---|
| `Locale: extract terms` (`locale-generate-terms.yml`) | Dispatch only (`force` input); fired by the external scheduler | Extracts strings and opens or updates the rolling terms PR | — |
| `Locale: check translations` (`locale-check.yml`) | PR touching `src/locale/i18n/**`, `locale/terms/**`, `locale/scripts/**`, `locale/messages.po` | `check` job: locale script tests, queue in sync, compile pass. Skipped on a `locale/terms/**` head | Merge gate for locale PRs ([locale-pipeline.md](locale-pipeline.md)) |
| `Locale: terms guard` (`locale-terms-guard.yml`) | PR touching `src/**`, `webpack/**`, `locale/messages.po` or the locale scripts | Reads the PR diff for new gettext strings and posts one comment. Never fails the check. Skipped on a `locale/terms/**` head | — |

### Release

| Workflow (file) | Starts on | Does | Needed by |
|---|---|---|---|
| `Release: publish & start next` (`release-publish.yml`) | Dispatch: `release_sha` (40 characters) and `next_version` | `publish` job requires a passing full CI run on the SHA (`scripts/release/release-ci-gate.js`), creates a **draft** release from that run's ZIP, writes the release-notes context artifact, then calls `Release: start next version` | Release gate `scripts/release/release-ci-gate.js`; [release-process.md](release-process.md) |
| `Release: start next version` (`release-prepare.yml`) | Dispatch with `version`; `workflow_call` from `Release: publish & start next` | Bumps the version, pushes `build/<version>` and opens the "Start `<version>` release" PR | `release-publish.yml` |
| `Release: build & push Docker images` (`docker-release.yml`) | Release published (the `gate` job skips prereleases); dispatch with `release_tag` | `resolve` waits for the real tag when the event carries an `untagged-` placeholder, `gate` verifies the published release, `build-and-push` builds and pushes the image to DockerHub (`DOCKERHUB_USERNAME`, `DOCKERHUB_TOKEN`), `publish-readme` updates the DockerHub description | [release-process.md](release-process.md) (Docker images step) |
| `Release: bookkeeping` (`release-bookkeeping.yml`) | Release published (jobs skip prereleases); dispatch with `tag` | `resolve` waits for the real tag when the event carries an `untagged-` placeholder, `publish-summary` publishes the hosted release summary, `manage-milestones` advances the CRM release milestone, `docs-release` sends the release to the docs repo (`DOCS_RELEASE_TOKEN`). The changelog sync is agent-run, not a job here | — |

A published release also starts the full tier of `build-test-package.yml`, `Release: build & push Docker images`, `Release: bookkeeping` and `Marketing: capture screenshots & videos`.

### Repository upkeep

| Workflow (file) | Starts on | Does | Needed by |
|---|---|---|---|
| `Issues: hygiene` (`issue-management.yml`) | Issue opened | `security-guard` job: security guard on new issues | — |
| `Issues: merge close-out` (`merge-close-out.yml`) | PR closed, on `pull_request_target` so fork PRs get a write token (acts when merged); dispatch with `pr_number` | Puts the merged PR and every issue it `Fixes` on the PR milestone, or on the `package.json` version when the PR has none, and closes those issues if they are still open. Strips the AI factory `agent:*` labels from both, and `safe-to-merge` / `not-safe` from the PR. Only `Fixes` counts; a mention does not | — |
| `PR close: cancel leftover runs` (`pr-close-cancel.yml`) | PR closed | Cancels queued and running runs for the closed PR | — |
| `Issues: weekly metrics` (`weekly-issue-metrics.yml`) | cron `0 0 * * 1` UTC [Sunday 4 PM Pacific]; dispatch with an optional `milestone` | Responsiveness for issues created in the past 30 days, open-backlog metrics, age buckets and the ten oldest issues, written to the run summary and a `weekly-issue-metrics.md` artifact (90 days). Excludes `automated-report` issues; read-only permissions | — |
| `Branches: delete branches without open PRs` (`branch-cleanup.yml`) | cron `17 2 * * *` UTC [6:17 PM Pacific]; dispatch | `delete-branches` job deletes branches without open PRs (`contents: write`) | — |
| `CI: marketing capture check` (`marketing-capture-check.yml`) | cron `17 5 * * *` UTC [9:17 PM Pacific]; ready (non-draft) PR touching `playwright/**`, `.github/actions/marketing-capture/**` or itself; dispatch | `capture_en` job: English-only capture of setup videos and screenshots. Uploads `marketing-locale-en-<run id>`. Does not publish | `tests/tooling/marketing-workflows.test.js` |
| `Marketing: capture screenshots & videos` (`marketing-capture-assets.yml`) | Release published; dispatch | Captures English first, then the other locales (3 devices each), merges them and checks every file. On a release tag, `publish` starts `Publish visuals` in `ChurchCRM/visuals`, which serves the set at https://cdn.churchcrm.io/. Uploads the artifact `marketing-visuals-<run id>` (30 days). Opens no PR | — |

### Shared building blocks

Composite actions in `.github/actions/`:
- Setup: `checkout-with-retry`, `checkout-node-npm` (Node from `.nvmrc`, cached `npm ci`), `setup-node`, `composer-install` (PHP and Composer, cached), `cache`.
- Artifacts: `upload-artifact`, `download-artifact` (single SHA pins).
- Tests: `cypress-shard`, `run-cypress-tests`, `test-reporter`, `test-run-summary`, `wait-for-server`.
- Marketing: `marketing-capture`.

## Chains and why they do not loop

The locale chains and their merge table are in [locale-pipeline.md](locale-pipeline.md#why-it-does-not-loop).

```
Release   Release: publish & start next ─► draft release + build/<next> PR
          person publishes ─► Release: build & push Docker images · Release: bookkeeping · CI (full tier)
```

| Merge or event | Starts | Does not start | Why |
|---|---|---|---|
| `Docs: OpenAPI specs` opens the `docs/openapi-specs` PR | nothing | itself | PR opened with `GITHUB_TOKEN`; the job reports `test-summary` on it |
| draft release created | nothing | Docker, bookkeeping | `published` fires only when a person publishes |

## Planned

- Locale items: see [locale-pipeline.md](locale-pipeline.md#planned).
- One READY / BLOCKED report before releasing.
