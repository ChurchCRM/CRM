# ChurchCRM Release Process

The maintainer runbook from localization to the marketing push. Follow the automation: workflows run what they own, and manual steps are approvals and judgment calls.

Legend: 🤖 automated · 🧑‍💻 agent-assisted · ✋ manual

## Checklist

1. **Locales clean:** `npm run locale:release` on `master` exits 0: nothing untranslated in the repo and no terms PR open (Phase 1). New strings follow the count-neutral rule in `i18n-localization.md`. The post-translation rebuild is landed too: no `locale: rebuild generated .po/.mo files` PR open, and the `locale files in sync` check passes on the release head (1.5). The release's docs are trued up on `release-docs/<version>` against the final merged behavior (1.6).
2. **Built and tested:** full CI is green on `master` HEAD, and the milestone for the `package.json` version is reviewed (Phase 2), with the pre-notes milestone audit done (2.5).
3. **Release & Start Next** with `release_sha` and `next_version` (3.1). It requires one completed, passing full CI run on that exact SHA, and refuses to replace an existing release. It starts the notes context, the docs staging and the `Start <next> release` PR as separate jobs.
4. **Notes:** ask an agent to "write the `<version>` release notes". It reads the `release-notes-context-<version>` artifact and applies the approved text with `gh release edit <version> --tag <version> --notes-file …` (3.2).
5. **Check the tag, then Publish** (3.4): `gh release view <version> -R ChurchCRM/CRM --json tagName,isDraft` shows `"tagName":"<version>"`. Publish starts the marketing capture on the release tag independently of the `Start <next> release` PR.
6. **After Publish:** let the marketing capture finish, then merge the `Start <next> release` PR (3.3).
7. **After Publish** (Phase 4): verify `manage-milestones` automatically dates and closes the milestone, then confirm `docs-release` and the release full CI run are green, and run bookkeeping (4.4): the agent-run changelog sync lands as a `bookkeeping/<version>` PR, which the agent merges when its checks are green.
8. **After Publish:** move every still-open issue or PR on the shipped milestone to the next milestone — the next patch, or where the maintainer directed during the milestone review (2.3) — so the shipped milestone can close. Bookkeeping dates and closes it but never moves items (4.5).
9. **After Publish:** publish every draft advisory whose patched version is this release, in the same session as the reporter notifications: request a CVE first for any advisory that lacks one, and report any that stay unpublished, with the reason (4.8). An advisory never publishes before a release containing its fix exists; it reaches draft when its fix merges, not at release time (see the lifecycle in [Security Advisory Review](../../.agents/skills/churchcrm/security-advisory-review.md)).
10. **Marketing** (Phase 6).

To repair a release stuck on a placeholder `untagged-<hash>` tag: create the real tag on the release commit, move the release with `gh release edit untagged-… --tag <version>`, verify with `gh release view <version> --json tagName,isDraft`, then delete the stray tag. A `published` event that still carries the placeholder tag makes `docker-release.yml` and `release-bookkeeping.yml` wait up to 5 minutes for the real tag (`scripts/release/resolve-release-tag.js`); if it never appears they fail, so dispatch them with the real tag afterwards.

When rolling back to a version that predates match-specific finance import duplicate review, cancel any active finance import drafts before the rollback and restart them from their CSV files afterward. Review the duplicate choices and totals again before committing.

---

## Hard gates and non-blocking automation

A **hard gate** stops the release until it is met or the maintainer overrides it. **Automation** runs beside the release and never holds up the draft or the Publish click; a failure is fixed and re-run afterwards.

| Step | Kind | Why |
|---|---|---|
| Full CI green on the release SHA (2.1) | Hard gate, enforced by `release-publish.yml` | Every tier's suite, the upgrade matrix and the tier journeys on the exact commit |
| That run's ZIP present (2.2) | Hard gate, enforced by `release-publish.yml` | The ZIP is the released file |
| Version and tag sanity: `package.json` is `X.Y.Z`, `next_version` differs, no existing release or tag (3.1) | Hard gate, enforced by `release-publish.yml` | A wrong tag cannot be undone cleanly |
| Unfixed High-severity advisory (2.4) | Hard gate, maintainer override by GHSA ID | Do not ship a known High unannounced |
| Milestone review (2.3) | Maintainer judgment | Moves items that will not ship; not a workflow check |
| Release notes reviewed, tag checked, Publish click (3.2 to 3.4) | Hard gate, maintainer approval | The Publish click is the release approval |
| `Start <next> release` PR merged (3.3) | After Publish, never gates it | Bookkeeping reads the next version from `master`, or from the PR's `build/<next>` branch until it merges |
| Locales clean (Phase 1) | Checklist, not enforced | Missing translations fall back to English; the maintainer decides |
| Marketing capture | Automation, starts with the release | Visuals are not part of the shipped ZIP |
| Notes context, docs staging, `Start <next> release` PR creation (3.1) | Automation, separate jobs | The draft exists before they run; a failure is re-run |
| Changelog sync, milestones, docs release (4.4 to 4.6) | Automation after Publish, re-runnable | `release-bookkeeping.yml` with `tag=<version>` |
| Post-release full CI, advisory publish, Docker image check, docs PR review, marketing push (4.7 to 4.10, Phase 6) | After release | Verification and follow-up |

## Phase 1: Localization

Goal: every feature added this cycle is localized before release. Translations live in the repo, so the loop is **extract terms → merge the terms PR → translate what is missing → merge the translate PR**. The operator doc is [locale-pipeline.md](locale-pipeline.md); the design and what changed for releases: [locale-design.md](locale-design.md).

Done when `npm run locale:release` on an up-to-date `master` exits 0: nothing untranslated, no terms PR (`locale: new terms from code …`) open, no extraction running. A locale PR that opens after the maintainer closes this phase waits for the next release. Finish this phase before any build or full CI check: each locale merge moves `master` and voids earlier results. Write and approve the release notes (`changelog/<version>.md`) right after it, and merge any PR that carries them before Phase 2 for the same reason.

| # | Step | How | Status |
|---|------|-----|--------|
| 1.0 | Start the phase once every code PR for the release is merged: `npm run locale:release -- --go` dispatches `Locale: extract terms` now, then either stops at the terms PR for review or reports what is left to translate. Re-run it after each ✋ step until it exits 0 | `npm run locale:release` (status only without `--go`) | ✋ trigger / 🤖 run |
| 1.1 | `Locale: extract terms` extracts new strings after a burst of merges to `master` that touch `src/**` outside `src/locale/i18n/**`. A scheduler outside Actions dispatches the workflow about 15 minutes after the last such merge, and a newer relevant merge restarts that window. The workflow then opens or updates one terms PR. The same `npm run locale:build` drops translations of removed strings from the locale files and rewrites the missing-term queue. A manual dispatch runs the extraction immediately | [`locale-generate-terms.yml`](../../.github/workflows/locale-generate-terms.yml), about 6 min | 🤖 |
| 1.2 | Review and merge the terms PR, `locale: new terms from code (+N / -M) - <date>` (branch `locale/terms/<version>`, label `Localization`). Its body lists every new and removed string with where it is in the code, and a **Needs a look** list: strings that look like code or bugs, near-duplicates, and rewordings that lose translations unless their PR re-translated them. Fix odd strings in the code, not in the PR. No PR means no new strings | Review and merge | ✋ |
| 1.3 | Translate every missing term with an agent, using church vocabulary. The merged terms PR already holds the queue in `locale/terms/missing/`; `npm run locale:missing` refreshes it, then `/locale-translate --all`, which writes each locale into the repo (`npm run locale:apply`) with one commit and push per locale | [Locale Translation skill](../../.agents/skills/churchcrm/locale-translation-workflow.md) and [`/locale-translate --all`](../../.claude/commands/locale-translate.md) on a fresh `locale/translate/<version>-<date>-<time>` branch. Runtime scales with terms per locale: about 25 min for ~10 terms, about 3 h for ~155 | 🧑‍💻 |
| 1.4 | Review and merge the translate PR (`src/locale/i18n` and the queue only) | Review and merge, then pull and re-run 1.0 | ✋ |
| 1.5 | Confirm the catalogs compile before the release moves on. The `.po`/`.mo` are generated files — they are not committed, and the packaging build compiles them from `src/locale/i18n/*.json` (`npm run locale:compile`, part of `npm run build`), so there is no rebuild PR to land. Confirm the `locale files in sync` lint check passes on `master` HEAD (it compiles and verifies every locale). A release once stopped at this phase: 7.8.7's first dispatch did, when translate PR #11897 landed JSON-only while rebuild PR #11898 sat unmerged and the regeneration had to be landed by hand mid-release — that failure mode is why the catalogs moved to build-time compilation | `npm run locale:compile` in the build + the lint check | 🤖 |
| 1.6 | True up the release docs before the release-docs PR opens. Docs for an unreleased version live on `release-docs/<version>` in `ChurchCRM/docs.churchcrm.io`, created when the release's first docs work starts, not at the end, and docs PRs for that version merge into it, never into `main`. List the release's behavior-changing CRM PRs, map each to the docs pages that describe its area, re-read those pages against the final merged behavior, and fix any drift on the release branch. Docs are often written against in-flight behavior: in 7.8.8 the database policy reversed after its docs were written (CRM #11913/#11916 against docs PR #255), and only the true-up on Nov 25, 2026 caught the stranded text | `ChurchCRM/docs.churchcrm.io`, branch `release-docs/<version>` | 🧑‍💻 |
| 1.7 | Refresh the OpenAPI specs so the tag carries them: docs.churchcrm.io reads `docs/openapi/generated/` from the release tag. The bot PR is the landing path: the `Start <next> release` PR (3.1) merges after the tag and carries no specs. Dispatch `Docs: OpenAPI specs PR` (`gh workflow run docs.yml --ref master`), then review and merge the `docs: update OpenAPI specifications` PR (branch `docs/openapi-specs`). No PR means the specs are current. Merge it before 2.1 selects the SHA | [`docs.yml`](../../.github/workflows/docs.yml), job `Docs: OpenAPI specs PR`, about 3 min | ✋ trigger and merge / 🤖 run |

Notes:

- A PR merged with `GITHUB_TOKEN` fires no `push`; that no longer matters for locales, since nothing starts after a terms or translate merge.
- Plural handling: [locale-pipeline.md](locale-pipeline.md#plurals).

## Phase 2: Built and tested

Goal: the exact commit being released is built, fully tested, and its scope is clean.

**Exit checkpoint:**
- [ ] Phase 1 done, so HEAD does not move for locale PRs
- [ ] `npm run release:preflight` has no FAIL, and each WARN is understood (2.0)
- [ ] Latest green full CI SHA = `master` HEAD (2.1)
- [ ] That full CI run's ZIP artifact present (2.2)
- [ ] Milestone `<version>` has no open issue or PR that should ship (2.3)
- [ ] Milestone audit done: no merged PR in the release is missing its milestone (2.5)
- [ ] Every draft High-severity GHSA is fixed on the release commit, or the maintainer has overridden it by ID (2.4)

| # | Step | How | Status |
|---|------|-----|--------|
| 2.0 | Run the pre-flight before starting the release: `npm run release:preflight` prints one PASS / FAIL / WARN / SKIP line per check in this phase and Phase 1 (SHA, checkout sync, locales, full CI and ZIP, version and tag, milestone counts, draft High advisories, OpenAPI freshness, release-notes file, merged PRs without a milestone, open `pri:p0` PRs) and changes nothing; it exits 1 only on a FAIL. `node scripts/release/release-preflight.js --go` first regenerates what is automated (`locale:release --go` extraction; `docs/openapi/generated` rewritten uncommitted when PHP and the dev dependencies exist), says what to do next, then reports. It never commits, pushes, merges or labels. The full tier runs the report on every full run as the `Release preflight` job, which annotates findings and never fails the run | [`scripts/release/release-preflight.js`](../../scripts/release/release-preflight.js) | 🤖 / 🧑‍💻 |
| 2.1 | Select the release SHA and confirm that one full CI run ran every required group and passed on it; that run's `ChurchCRM-<version>.zip` artifact is the released file. If no green full run exists on the SHA, start one with `gh workflow run build-test-package.yml -f tier=full --ref <branch>` on a branch whose head is that SHA, and wait for green. A push to `release/**` runs the full tier too when it changes a tested file | The full tier of [`build-test-package.yml`](../../.github/workflows/build-test-package.yml) (run title `CI (full) · <ref>`): lint, PHP tests, the release ZIP, the PHP 8.4 root suite, PHP 8.5 subdir suite, setup wizard and locales, locale sweep, upgrade matrix and tier journeys. `scripts/release/release-ci-gate.js` checks it | ✋ check and trigger / 🤖 run |
| 2.2 | Confirm the green full run from 2.1 still has its `ChurchCRM-<version>.zip` artifact (kept 90 days) | The pipeline's `build` job uploads it | ✋ check |
| 2.3 | Review the GitHub milestone matching the `package.json` version on `master`; remove any open issue or PR that will not ship | Milestones → `<version>`. [`merge-close-out.yml`](../../.github/workflows/merge-close-out.yml) stamps merged PRs and `release-bookkeeping.yml` stamps new merges, and a milestone with open items stays open after release, so the review looks for blockers. Go through the open items one at a time and ask the maintainer for the target of each. The next releases are the next patch and the next minor (for example 7.8.3 and 7.9.0). A docs tracking issue stays in the release milestone that matches its feature's commit: check `ChurchCRM/docs.churchcrm.io` for an open or merged PR for it. A merged docs PR means the issue is finished, so ask to close it. An open docs PR keeps the issue where it is, because it can still finish before the `Start <next> release` PR merges. The same holds for any item whose remaining half is a PR in another repo (`ChurchCRM/visuals`, the website): it stays while that PR is open and can finish before then. Marketing capture issues (label `Marketing`) and their epics never gate a release and stay too; bookkeeping rolls them to the next milestone at Publish (4.5), so nothing is moved by hand. An item with no PR that is not docs or marketing, including a design decision that needs an audit, goes to the next patch milestone unless the maintainer names the next minor. The first question of every release is "What is the next version?", which is also the target milestone. Check that it exists (`gh api repos/ChurchCRM/CRM/milestones`). If it does not, ask the maintainer to create it, and apply the moves once it exists | ✋ |
| 2.4 | List draft advisories (`gh api 'repos/ChurchCRM/CRM/security-advisories?state=draft'`). For each High, read the description and check the code on the release commit and on `master` for a fix that was merged without updating the advisory: a High that is still exploitable blocks. Medium and Low never block. Fix it, defer the release, or have the maintainer override it by GHSA ID. Set `patched_versions` only on a fixed advisory and clear it on any other | [Security Advisory Review](../../.agents/skills/churchcrm/security-advisory-review.md) | ✋ |
| 2.5 | Pre-notes milestone audit: before the release notes are drafted, sweep merged PRs with no milestone and stamp each with the milestone of the first release published after its merge; PRs merged after the latest release take the upcoming release's milestone. Stamp the issues a PR closes the same way when they carry no milestone | Search `is:pr is:merged no:milestone -label:Localization`, oldest first, milestone-only updates, never comment. `merge-close-out.yml` (2.3) is the first line; this audit proves it caught everything, because the notes and the contributor thanks are built from the milestone — a leaked PR silently drops out of both. The Nov 2026 backfill cleared 999 PRs and 86 linked issues that had leaked before this audit existed | ✋ |

Notes:

- Full CI is the complete set: the full tier runs everything the quick tier runs, plus the rest (`scripts/ci/test-tiers.js`), and builds the ZIP. A green full CI run on the release commit is the whole release verdict; a gap where quick proves something full does not is a defect in the tier plan.
- Run 2.1 after Phase 1, because every locale PR merge moves HEAD and invalidates the full CI SHA.
- The full CI cron is `17 3,12,17,22 * * *` in `America/Los_Angeles`; GitHub can start a scheduled run hours late, so check the run's start time, not the slot. A slot with no testable change since the last green run ends green without testing, Such a skipped run does not qualify for release publishing. A manual or release-published run always tests.
- A red full CI run blocks the release until its cause is fixed.
- One red cell is triaged before it blocks: download the `cypress-junit-<cell>-<run id>` artifact and read the failure message. A harness error (for example `Cannot read properties of undefined (reading 'KeyboardEvent')`) that passes in the sibling cell is a flake: `gh run rerun <run id> --failed` re-runs only the failed jobs on the same SHA. A failure that repeats is real.
- `release-publish.yml` checks for one successful, completed full run that executed every required job on the supplied release SHA (`scripts/release/release-ci-gate.js`). It downloads that run's release ZIP.
- Master pushes use per-commit concurrency, so several builds run in parallel after a burst of merges; wait for the HEAD build. Pushes touching only ignored paths (`locale/terms/**`, `locale/messages.po`, docs, `.agents/**`, `playwright/**`, other workflow files) do not build, so the latest build can lag HEAD and its ZIP is still correct. A push that changes translations (`src/locale/**`) always builds, so the ZIP carries the newest ones.

## Phase 3: Cut the release

| # | Step | How | Status |
|---|------|-----|--------|
| 3.1 | Run **Release & Start Next** with `release_sha` and `next_version`. It creates the draft from the tested build's ZIP, uploads the `release-notes-context-<version>` artifact, bumps `master` to `next_version` and opens the `Start <next> release` PR. It requires a passing full CI run on the supplied SHA and refuses to replace an existing release. | [`release-publish.yml`](../../.github/workflows/release-publish.yml) → [`release-prepare.yml`](../../.github/workflows/release-prepare.yml), about 2 to 3 min | ✋ trigger / 🤖 run |
| 3.2 | Release notes: an agent reads the context artifact, writes user-facing notes following [`release-notes.md`](../../.agents/skills/churchcrm/release-notes.md) (grouped by user impact, verified language count), and after approval applies them with `gh release edit <tag> --tag <tag> --notes-file …` | Agent and skill | 🧑‍💻 |
| 3.3 | After Publish, wait for the release's marketing capture run (`Marketing: capture screenshots & videos`, started by Publish) to finish, then merge the `Start <next> release` PR. Neither blocks Publish, and bookkeeping needs no re-run (`scripts/release/next-version.js` falls back to the PR's `build/<next>` branch). `merge-close-out.yml` stamps new merges into the next milestone once it is merged, and strips the AI-factory workflow labels (`agent:codex`, `agent:claude`, `agent:running`, `agent:blocked`, `agent:review`) from the merged PR and the issues it closes, plus the review verdict labels (`safe-to-merge`, `not-safe`) from the merged PR | PR from `build/<next>` | ✋ |
| 3.4 | Check the tag, then Publish: `gh release view <tag> --json tagName,isDraft` shows the version | GitHub release page | ✋ (approval) |

**Picking `next_version`:**
- After an `X.Y.0` release → `X.Y.1`; a minor always gets a patch cycle for feedback and bugs.
- After `X.Y.1` or later → another patch, or `X.(Y+1).0` when features are queued.

Notes:

- The workflow prints suggested patch, minor and major versions in its summary.
- Label PRs on merge so `.github/release.yml` sorts them (user-facing versus `development`/`build`/`ignore-for-release`); unlabelled PRs land under "Other Changes".
- The review and the Publish click are the release approval. Publishing starts `release-bookkeeping.yml` and the release full CI run.

Include an `Upgrade Summary` section in the approved notes for each stable release. Write two to four short, plain-text bullets about what changes for church staff. Set `Security fixes` to `yes` when the release contains a security fix, including a fix whose advisory is still private. Keep the bullets and the security flag together so bookkeeping can publish them with the release date from GitHub.

```markdown
## Upgrade Summary

**Security fixes:** yes

- Finance staff can preview giving statements before sending them.
- Staff can safely regain access after forgetting a password.
```

## Phase 4: Release goes out (automatic on Publish)

| # | What happens | Mechanism | Status |
|---|------|-----|--------|
| 4.1 | GitHub notifies everyone watching releases on `ChurchCRM/CRM` | GitHub release notifications | 🤖 |
| 4.2 | Every admin is told an upgrade is available on their next login | `ChurchCRMReleaseManager::checkSystemUpdateAvailable()` at login, `getCachedUpdate()` on each page (stable releases only, cached install-wide for an hour) | 🤖 |
| 4.3 | The upgrade wizard ("What you'll gain") shows the release body from GitHub and links `changelog/<version>.md` on `master` | `ChurchCRMReleaseManager::getUpgradePreviewData()` | 🤖 |
| 4.4 | Changelog: the agent writes `changelog/<version>.md` from the release body and adds a row to `CHANGELOG.md`, running the sync itself at Publish — there is no bookkeeping sync job in `release-bookkeeping.yml`. The agent commits the result to `bookkeeping/<version>`, opens a PR titled `chore(changelog): sync <version> release notes` with its own credential so the PR's checks run, and merges it when they are green. A workflow token cannot carry this step: a PR it opens starts no checks, and the Protect master ruleset requires `test-summary`, so that PR could never merge without an admin bypass | `scripts/release/release-changelog.js`, run by the agent | 🧑‍💻 |
| 4.5 | On stable Publish, `manage-milestones` runs automatically. It creates the next milestone if missing, sets `<version>`'s due date to the release's publish date, and closes it only when it has 0 open items. A milestone with open items keeps its date and stays open. It never moves items. Manually dispatch `release-bookkeeping.yml` with `tag=<version>` only to retry or backfill | job `manage-milestones`, `release: published` or `workflow_dispatch` | 🤖 (manual retry/backfill) |
| 4.6 | Docs release: sends `crm-released` to `ChurchCRM/docs.churchcrm.io`, whose workflow merges the release docs and moves the released version's open docs items to `Current` and keeps a milestone per upcoming version. Creating `release-docs/<next>` is manual (step 6.2) | job `docs-release`; needs the `DOCS_RELEASE_TOKEN` secret to send the dispatch | 🤖 |
| 4.7 | Post-release full CI: the full suite, including the upgrade matrix, runs against the published release | `build-test-package.yml` (full tier) on `release: published` | 🤖 |
| 4.8 | Advisories: list every draft or triage advisory whose `patched_versions` is the released version or older, and every published advisory with no CVE. For each, request a CVE if it has none (`POST /repos/ChurchCRM/CRM/security-advisories/{ghsa}/cve`), then publish the draft. Report any that stay unpublished, with the reason | https://github.com/ChurchCRM/CRM/security/advisories; [Security Advisory Review](../../.agents/skills/churchcrm/security-advisory-review.md) | ✋ (same day) |
| 4.9 | Docker images (pri:p0: the release is not done until this passes): `Build & Push Docker Images` (on `release: published`) is green, the `<version>-php8-apache` and `<version>-php8-fpm` tags exist on Docker Hub, and the `latest`, `latest-php8-apache` and `latest-php8-fpm` tags carry the same digests as the version tags. Check: `curl -s https://hub.docker.com/v2/repositories/churchcrm/crm/tags/<tag>` and compare `digest` and `last_updated`. Only the release marked latest on GitHub moves the `latest*` tags. `docker/production/compose.yaml` takes its version from `CHURCHCRM_VERSION`; set the `.env.example` default to the new release (#13468) | job `Build & Push Docker Images` | ✋ check |
| 4.10 | Review the open PRs on the docs site: `gh pr list -R ChurchCRM/docs.churchcrm.io --state open`. The `docs: ChurchCRM <version>` PR and any held docs PR for this release (for example a docs tracking issue's PR) may still need a manual merge after the 4.6 dispatch. Merge the ones that are approved, and leave a reason on the rest. The tracking issue of each merged docs PR closes then | `docs.churchcrm.io` PR list | ✋ |

Notes:

- The release's post-publish runs (bookkeeping, the Docker build, the post-release full CI) are watched from Publish, and a failure in any of them escalates in the same session instead of surfacing days later.
- The in-app release notes (4.2, 4.3) are the widest-reaching copy in the release; keep them user-facing.
- Verify that the `Publish hosted release summary` job added the release to `release-summary.json` on `External` in the same session as the hosted upgrade message in `notifications.json`. If the job fails, correct the release notes or resolve the branch update and rerun bookkeeping with `tag=<version>`. A version already in the summary is kept as published.
- `changelog/<version>.md` appears on `master` when the agent's bookkeeping PR merges; the wizard link resolves after that.
- Publishing with `prerelease=true` ships a release candidate without notifying admins.
- Re-run a failed bookkeeping job or backfill a release with `workflow_dispatch` (`tag`). The changelog sync is not re-run from here — it is agent-run (4.4).
- The 4.4 bookkeeping PR touches only `.md` files, which CI ignores on push, so merging it starts no build.
- Merging the `Start <next> release` PR starts a normal `master` build; it creates no draft release.

## Phase 5: Open the next cycle

Step 3.3 covers it: after Publish, merge the `Start <next> release` PR once the release's marketing capture has finished. `merge-close-out.yml` then stamps new merges into the next milestone.

## Phase 6: Marketing push

Starts after Publish (3.4) and runs about a week.

| # | Step | How | Status |
|---|------|-----|--------|
| 6.1 | Check the marketing visuals are published at https://cdn.churchcrm.io | [`marketing-capture-assets.yml`](../../.github/workflows/marketing-capture-assets.yml) starts on the release tag when the maintainer publishes. Capture and publish are one run: English first, the other locales after it, then a last job starts `Publish visuals` in `ChurchCRM/visuals` with that run (`DOCS_RELEASE_TOKEN` needs Actions: write there). The publish step runs on release tags. To retry a failed capture, run the workflow again on the release tag | 🤖 / ✋ fix and re-run |
| 6.2 | Release the docs. In `ChurchCRM/docs.churchcrm.io`: (1) set `crm-release.json` on `release-docs/<version>` to the released version and push, (2) merge the `docs: ChurchCRM <version>` pull request into `main`, (3) create `release-docs/<next version>` from `main` (command in the docs repo `DOCS_GUIDE.md`), (4) check the docs milestones: only `Current` merges into `main`; each upcoming version keeps its own version milestone, whose PRs merge only into `release-docs/<version>`. Publishing rotates the released version's open items to `Current` and closes its milestone; if one is still open, ask the maintainer where its items go | Docs PRs for the release were merged into `release-docs/<version>` as approved, and their CRM tracking issues closed then | ✋ |
| 6.3 | Launch-day announcements: Discord, "shipped, please retest" comments on fixed issues, social posts. The "shipped" comments to outside reporters on issues fixed in the release are posted in the publish session, right after Publish, as part of the release run — no later job posts them | [Release Announcement skill](../../.agents/skills/churchcrm/release-announcement.md) steps 1 and 2; [`social-media-release.md`](../../.agents/skills/churchcrm/social-media-release.md) | 🧑‍💻 |
| 6.4 | For a release with new features, write a blog post | Blog PR in `ChurchCRM.io` | ✋ |
| 6.5 | A few days later, share the blog post on social media | | ✋ |
| 6.6 | Week-long marketing push | | ✋ |
| 6.7 | Evaluate the campaign | Signals: GA4 on churchcrm.io (`utm_campaign=release-<tag>` on Discord links, `github_content` on README/CONTRIBUTING links), GitHub release ZIP download counts, PostHog `crm_version` across non-test installs (`default` lifecycle tier + `full` tier), social platform analytics | ✋ |
| 6.8 | Softaculous: send nothing | Softaculous (Script 621) pulls new releases on its own next-day cycle — it checks daily, rebuilds, tests, and launches within about 24h — so a release-notification email changes nothing and is not sent. Contact Punit (punit@softaculous.com) only for substantive issues, such as the demo | ✋ |
| 6.9 | Hosting providers, about five days after Publish: check that Softaculous, Installatron, PikaPods, Elestio and Weeny list or run the new version, and contact any provider that is still behind. For Softaculous, a miss at day five is a substantive issue under 6.8, since its own cycle takes about a day | Provider catalogues and app pages | ✋ check |

Marketing judgment calls stay with the maintainer: which feature leads, whether a blog is warranted, and the week's cadence. An agent can draft the week's plan (launch posts, blog draft, blog share, follow-ups) from the final release notes.

> **Telemetry tiers (`sTelemetryLevel`):** Every non-test install sends lifecycle telemetry under the `default` tier (there is no off switch in product settings; upgrades migrate previously disabled installs to `default`). Opting into the `full` tier adds feature-usage and diagnostics telemetry.

## Phase 7: Release done

The release is done when every box is true. The agent reports them one by one.

- [ ] Published, and `gh release view <version> --json tagName,isDraft` shows `"tagName":"<version>"`.
- [ ] `changelog/<version>.md` and the `CHANGELOG.md` row are on `master` (4.4).
- [ ] The post-release full CI run is green (4.7).
- [ ] Docker `latest*` digests match the version's tags (4.9).
- [ ] Advisories fixed in this version or older are handled (4.8).
- [ ] The docs PR is merged and `release-docs/<next>` exists (4.10, 6.2).
- [ ] The marketing capture is green and the visuals are published (6.1).
- [ ] The `Start <next> release` PR is merged (3.3).
- [ ] The milestone has the release's publish date as its due date. It is closed when it has 0 open items, and open with its date when it has more (4.5).
- [ ] Announcements are sent (6.3).

## Recovery paths

A fix to a release workflow cannot run end to end before it merges. Track it as an issue in the next milestone (labels `Integration Testing` and `build`, with a done-when checklist) and confirm it in that release.

These are what to do when a step above does not run as written. Each one was needed in the 7.8.1 release.

### The release workflow stops before it creates the draft

`release-publish.yml` stops when full CI has no qualifying passing run on the supplied SHA. Start one on that exact commit (2.1) and retry. If the gates pass but drafting fails, recover with these steps:

1. Draft: download the ZIP from the green full CI run on the release commit (`gh run download <run id> --pattern 'ChurchCRM-*'`), download the demo import pack CSVs from that same commit (`mkdir -p import-pack && for f in people giving-detail pledges; do gh api "repos/ChurchCRM/CRM/contents/src/admin/demo/import-pack/$f.csv?ref=<commit sha>" -H "Accept: application/vnd.github.raw" > "import-pack/$f.csv"; done`), then run `gh release create <version> ChurchCRM-<version>.zip import-pack/people.csv import-pack/giving-detail.csv import-pack/pledges.csv --target <commit sha> --generate-notes --notes-start-tag <previous version> --draft`. A draft shows `untagged-<hash>` in its URL; `gh release view <version> --json tagName` still shows the version, and the git tag appears at Publish.
2. Verify assets before publishing: run `gh release view <version> --json assets --jq '.assets[].name'` and confirm `ChurchCRM-<version>.zip`, `people.csv`, `giving-detail.csv`, and `pledges.csv` are all listed on the draft.
3. Next-version PR: `gh workflow run release-prepare.yml --ref master -f version=<next version>`.

Publish first. Merge the `Start <next> release` PR after the release's marketing capture run has finished (3.3). Bookkeeping reads the next version from `master`, or from the PR's `build/<next>` branch until it merges, so no re-run is needed. Merge that PR once the capture is done.

### Bookkeeping failed

`gh run view <run id> --log-failed` names the job. A `403 Resource not accessible by personal access token` from `docs-release` means `DOCS_RELEASE_TOKEN` lacks Contents: write on `ChurchCRM/docs.churchcrm.io` (repository dispatch); fix the token, then re-run.

### The visuals did not reach the CDN

The capture workflow publishes on its own when it finishes green on the release tag. If the capture failed, or the `Publish visuals` job failed (a missing `DOCS_RELEASE_TOKEN` fails it), publish by hand:

1. Run the capture on the release tag and wait for it to be green. Its artifact is `marketing-visuals-<run id>`, kept 30 days.
2. `gh workflow run publish.yml -R ChurchCRM/visuals -f run_id=<capture run id> -f release=<version>`. It replaces the whole published set with that run's.
3. Wait for the `pages build and deployment` run in `ChurchCRM/visuals`; the CDN lags the publish by a minute or two. Then check that the new images return 200 at `cdn.churchcrm.io/screenshots/en/desktop/<name>.png` and that `manifest.json` lists `usedIn`.
4. Re-run "Validate Docusaurus site" on the `docs: ChurchCRM <version>` pull request. It fails on every `cdn.churchcrm.io` image that returns 404, so the visuals come before the docs merge.

A capture that fails is diagnosed in `.agents/skills/churchcrm/marketing-visuals-pipeline.md` ("Fixing a failed capture").
