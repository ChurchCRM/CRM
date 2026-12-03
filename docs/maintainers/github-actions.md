# GitHub Actions

What each workflow in `.github/workflows/` does, what starts it, and what it starts next. The locale loop is explained in [locale-pipeline.md](locale-pipeline.md) and the release in [release-process.md](release-process.md); this page is the map that ties them together.

## Rules every workflow follows

- **Deterministic work only.** Actions logs on a public repo are world-readable, and a model API key handed to a job is reachable from its steps, forked-PR runs and leaked logs. AI agents (translation, reviews, release notes) run outside Actions with their own credentials.
- **Name the stage.** A workflow's display name is `<Area>: <what>` (`Locale: extract terms`). Its file name is `<area>-<what>.yml`.
- **Least privilege.** Every workflow sets a top-level `permissions:` (default `contents: read`) and raises it per job only where needed.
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
| `release/**`, `hotfix/**` | maintainers | Quick and full CI run on every push |
| `fix/issue-N-short`, `fix/short`, `ci/short`, `feature/short` | contributors | See `.agents/skills/churchcrm/git-workflow.md` |
| `dependabot/**` | Dependabot | Dependency bumps; `Dependabot: PR fact-check` comments on them |

## Workflows

### Build, test and quality

| Workflow (file) | Starts on | Does |
|---|---|---|
| `CI: build, test and package` (`build-test-package.yml`) | PR to `master`/`develop`/`hotfix/**`; push to those and `release/**`. Skips docs, agent files, Playwright artifacts, tooling config and workflow files outside the test pipeline. A pull request also skips translation JSON (`src/locale/i18n`); the build compiles the gettext catalogs (`npm run locale:compile`, inside `npm run build`) and the test jobs reuse them from the build artifact | Runs `lint` and `build` first, then separate API, Admin UI and Staff UI root jobs with duration-balanced shards through `test-root-suite.yml`, plus the setup wizard, at most 7 jobs at once. `test-summary` checks required groups and links failures and timings. `build` uploads `ChurchCRM-<version>.zip`, which the release flow reuses. The subdirectory suite runs in full CI. Details and triage: [`ci-test-infrastructure.md`](../../.agents/skills/churchcrm/ci-test-infrastructure.md) |
| `CI: build, test and package (full suite)` (`build-test-full.yml`) | 3:17 AM and 2:17 PM Pacific, manual, release published, push to `release/**`. A scheduled run with no testable change since the last green run ends green without testing (`scripts/ci/full-suite-needed.js`) | The heavy sweeps: PHP 8.4 and 8.5, the full suite at the root and under `/churchcrm`, full locale sweep (root and subdirectory), upgrade tests. At most 8 jobs at once after the build ([concurrency budget](../../.agents/skills/churchcrm/ci-test-infrastructure.md#concurrency-budget)) |
| `CI — Typecheck, Lint & Format` (`code-quality.yml`) | push to `master`/`develop`/`hotfix/**`; PRs | `npm run lint` (`scripts/lint/lint.js`): `tsc`, Biome format and lint, UI, icon and Cypress checks, seed data only, install-path URLs, shard timings, MySQL upgrade syntax, locale script tests |
| `Documentation` (`docs.yml`) | push or PR touching API routes or `docs/openapi/**` | Generates and validates the OpenAPI specs; on `master` it commits the regenerated specs back (its own output paths are excluded from the trigger) |

### Security and Docker

| Workflow (file) | Starts on | Does |
|---|---|---|
| `Security: Semgrep` (`security-analysis.yml`) | push to `master`/`develop`, PR to `master`, Mondays 06:00 UTC, manual | Semgrep (PHP/JS/config). CodeQL (JS/TS, `security-extended`) runs through the repository's code scanning default setup, not a workflow file |
| `Dependabot: PR fact-check` (`dependabot-review.yml`) | Dependabot PRs opened, updated or reopened; manual | One facts-only comment: packages bumped, major or minor, backing alert, transitive changes. Comments only; approval, merge and labels stay with maintainers |
| `Validate Docker development boundaries` (`docker-security-check.yml`) | PR touching the compose files | Checks the development compose files keep their security boundaries |
| `Validate production Docker images` (`docker-release-check.yml`) | PR touching `docker/**` or the docker release workflows | Archive validation and non-root startup of the production image |
| `Build & Push Docker Images` (`docker-release.yml`) | release published, manual | Downloads and verifies the published release, builds and pushes the image to DockerHub (`DOCKERHUB_USERNAME`, `DOCKERHUB_TOKEN`) |

### Locale

`Locale: extract terms`, `Locale: check translations` and `Locale: terms guard`: see [locale-pipeline.md](locale-pipeline.md#workflows). The POEditor workflows are removed ([#11416](https://github.com/ChurchCRM/CRM/issues/11416)); translations live in the repo and are reviewed in repository PRs.

### Release

| Workflow (file) | Starts on | Does |
|---|---|---|
| `Release & Start Next` (`release-publish.yml`) | manual | Finds the latest green `master` build for the expected version, creates a **draft** release from its zip, writes the release-notes context artifact, then calls `Release: start next version` |
| `Release: start next version` (`release-prepare.yml`) | manual, or called by `Release & Start Next` | Bumps the version, pushes `build/<version>` and opens the "Start `<version>` release" PR |
| `Release: bookkeeping` (`release-bookkeeping.yml`) | release published, manual | Stops on a placeholder tag, syncs the changelog file and `CHANGELOG.md` table, advances the CRM release milestone, then sends `crm-released` to the docs repo (`DOCS_RELEASE_TOKEN`), which owns its own milestones and merge |

Publishing the draft is a person's click. That `release: published` event then starts `Build & Push Docker Images`, `Release: bookkeeping` and the full CI upgrade tests.

### Repository upkeep

| Workflow (file) | Starts on | Does |
|---|---|---|
| `Issues: weekly metrics` (`weekly-issue-metrics.yml`) | Mondays 00:00 UTC, manual | Attaches responsiveness for issues created in the past 30 days (open and closed), full open-backlog metrics, age buckets, and the ten oldest issues to the run summary and a downloadable `weekly-issue-metrics.md` artifact (90 days). Scheduled runs cover all milestones, including unassigned issues. Manual runs accept an optional exact milestone title, including closed milestones, applied to both queries and the age table. Excludes `automated-report` issues and uses read-only repository permissions. |
| `Issues: hygiene` (`issue-management.yml`) | issue opened, Mondays 02:00 UTC, manual | Security guard on new issues, stale marking, review of closed stale issues. After 45 quiet days it asks the reporter to reply (that keeps it open). No reply closes it 14 days later. Exempt: `Security`, `security-delete-required`, `Epic`, `good first issue`. At most 30 items per Monday. |
| `Issues: merge close-out` (`merge-close-out.yml`) | PR merged, manual | Puts the merged PR and every issue it `Fixes` on the PR milestone, or on the `package.json` version when the PR has none, and closes those issues if they are still open. Only `Fixes` counts; a mention does not |
| `Marketing: capture screenshots & videos` (`marketing-capture-assets.yml`) | manual, release start | Captures English first, then 7 more locales (3 devices each), merges them, uploads the artifact `marketing-visuals-<run id>` (30 days) and, on `master` only, starts `Publish visuals` in `ChurchCRM/visuals`, which serves it at https://cdn.churchcrm.io/. Started by `Release & Start Next` as a non-blocking job. Opens no PR |
| `Marketing: check English captures` (`marketing-capture-check.yml`) | 05:17 UTC daily, manual | English only: setup videos and English screenshots. Uploads `marketing-locale-en-<run id>` for the run. Does not capture other locales and does not publish. |

### Shared building blocks

Composite actions in `.github/actions/`: `checkout-node-npm` (Node from `.nvmrc`, cached `npm ci`), `composer-install` (PHP 8.4, cached Composer), `wait-for-server` (poll a URL), `run-cypress-tests` (Cypress with JUnit and debug artifacts).

## i7 self-hosted runner pilot

[The pilot](https://github.com/ChurchCRM/CRM/issues/12481) is blocked on runner access policy. GitHub warns that a repository-level runner on a public repository can receive jobs from fork pull requests. A condition in a trusted workflow governs that workflow's jobs. The runner label and the repository's first-time-contributor approval policy cannot enforce a repository-wide ban on PR jobs. Keep the runner unregistered until GitHub enforces access to specific trusted workflow refs and the maintainer approves a registration scope that supports that policy. GitHub documents workflow allowlists for organization and enterprise runner groups. [GitHub runner access policy](https://docs.github.com/en/actions/how-tos/manage-runners/self-hosted-runners/manage-access)

Once runner access can be restricted, apply a positive event allowlist before any local job is assigned. The full suite, now `build-test-full.yml`, covers schedules, release-branch pushes, release publication and manual dispatch. Quick CI covers pushes to `refs/heads/master` and manual dispatch. A dispatch can select a branch or tag, and a release run uses its tag, so local routing also needs to validate the checked-out ref against the trusted refs. Apply the same policy inside `test-root-suite.yml` for the jobs it runs on behalf of quick CI. Select the eventual runner by `self-hosted` and `crm-local` so another approved host can join by adding the custom label.

### Runner portability

| Jobs | Native macOS finding |
|---|---|
| Quick `lint` and full `php-integration-mariadb` | GitHub Actions service containers require a Linux runner. A macOS Docker VM does not meet the runner OS check. These jobs stay hosted unless moved to a Linux runner or the database bootstrap is rewritten and verified. [GitHub runner requirements](https://docs.github.com/en/actions/reference/runners/self-hosted-runners#requirements-for-self-hosted-runner-machines) |
| Both `build` jobs | The image builds and saves need Docker. The pinned PHP setup action lists macOS 14 and newer for self-hosted runners. Native Ventura needs a preinstalled PHP and Composer toolchain, including the extensions in `composer-install`. Install Node from `.nvmrc`. [Pinned PHP setup requirements](https://github.com/shivammathur/setup-php/tree/f3e473d116dcccaddc5834248c87452386958240#self-hosted-runners) |
| Cypress root, subdirectory, setup wizard, locale and upgrade jobs | Each starts Compose and runs Cypress Electron on the runner. Verify headless Electron under the service account and writable bind mounts for the container user `1001:121`. The `/var/www/html` paths in Compose are inside Linux containers. Keep the web and database ports inside the runner VM to avoid lane port conflicts. |
| Full `changes` and both summaries | Provision `gh` and Node on the service PATH. Their scripts use the job token for the Actions API. |

The repository's job steps have no native `apt` installs. Package installation inside a Dockerfile still runs in Linux. The shell steps use Bash and basic utilities. The main differences to verify under launchd are the service PATH, PHP and browser dependencies, and Docker bind mounts.

Lima 2.3 was tested on the Intel host with an Ubuntu 24.04 guest configured for two vCPUs, 4 GiB RAM, and no host mounts or automatic port forwarding. The image download was too slow to finish during the test. Lima also warned that Linux 6.12 and newer require macOS 15.5 or newer for VZ on Intel. Test VZ with a supported guest kernel, or test QEMU with hardware acceleration. Boot time, idle cost and workload overhead remain unmeasured. [Lima Intel VZ compatibility](https://github.com/lima-vm/lima/issues/3334)

### Isolation and coexistence

The i7 currently has no dedicated runner account. A macOS administrator must provision a non-admin account and a launchd service under that identity. Verify the account cannot read operator credentials or lane workspaces. Give it an independent Docker daemon with a starting VM budget of two vCPUs and 4 GiB, then measure contention before tuning. For an Ubuntu guest, use a private guest filesystem with host mounts and forwarding disabled.

Configure a host-managed post-job hook using `ACTIONS_RUNNER_HOOK_JOB_COMPLETED` to remove the job workspace and Compose state on the runner's dedicated daemon. Verify cleanup after a failed or cancelled job and check for leftovers on service startup. [GitHub job hooks](https://docs.github.com/en/actions/how-tos/manage-runners/self-hosted-runners/run-scripts)

An ephemeral runner deregisters after one job. The two workflows need a fresh registration for each job and shard, so a single persistent launchd service alone cannot sustain ephemeral mode. Use ephemeral runners when an external supervisor can register fresh instances without putting the registration credential in the job account. Forward diagnostics before destroying the instance. [GitHub ephemeral runners](https://docs.github.com/en/actions/reference/runners/self-hosted-runners#ephemeral-runners-for-autoscaling)

### Hosted timing baseline

| Metric | Sample | Median | Range |
|---|---|---|---|
| Scheduled full-suite elapsed time | Eight successful first attempts, November 27 to December 3, 2026, under the former `build-test-nightly.yml` name | 39m 42s | 31m 38s to 70m 27s |
| Master quick time in queue for the first job to start | Eight successful first attempts, December 3, 2026 | 3s | 2s to 4s |

Measure elapsed time from `run_started_at` to the last successful job's `completed_at` and exclude scheduled runs that skip the suite. Measure queue time from the first job's `created_at` to its `started_at`. Both samples predate the workflow changes in [#12469](https://github.com/ChurchCRM/CRM/pull/12469). Refresh the hosted baseline before switching. [Newest sampled full run](https://github.com/ChurchCRM/CRM/actions/runs/47116629856), [newest sampled quick run](https://github.com/ChurchCRM/CRM/actions/runs/47187452260)

After seven days on the pilot, report both measures on the issue with the sample size and run links. Record lane contention, runner downtime, skipped or cancelled runs, and outstanding portability work. Measure the guest's idle cost and elapsed time for the same workload and commit before switching to a VM.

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
