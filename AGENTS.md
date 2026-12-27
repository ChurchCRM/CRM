# ChurchCRM Development Guide

Every coding agent follows this file. Claude Code loads it through `CLAUDE.md`; Codex and others read it directly. Edit the rules here, never in a copy.

## Community feedback

Feature Proposals and RFC Reviews Discussions: [`docs/decisions/0003-rfc-community-prioritization.md`](docs/decisions/0003-rfc-community-prioritization.md).

## Task ownership

Read [the AI operating model](docs/contributing/ai-operating-model.md) for task owners, handoffs and approval boundaries.

Before touching an issue or PR with an `agent:*` label, read [the AI factory protocol](.agents/ai-factory.md).

## Token economics

Follow [Token economics](docs/contributing/ai-operating-model.md): lowest model tier that clears the bar, one task per session with a fresh session (`/clear`) between PR reviews and between issues, subagents only for isolation or real parallelism on the cheapest tier.

## Skills

Index: [`.agents/skills/churchcrm/SKILL.md`](.agents/skills/churchcrm/SKILL.md).
How to edit a skill: [`.agents/skills/churchcrm/skill-architecture.md`](.agents/skills/churchcrm/skill-architecture.md).
Load the card for the task. Do not load every skill.

| Task | Start |
|------|-------|
| Review a PR | `maintainer-review-gates.md` → `pr-review.md` |
| Address review comments | `.agents/skills/pr-review-fix.md` → `git-workflow.md` |
| Get a PR to green | `/pr-merge-status <PR>` → `.agents/skills/pr-review-fix.md` |
| Commit / PR | `git-workflow.md` |
| UI | `frontend-development.md` |
| i18n | `i18n-localization.md` |
| Security | `security-best-practices.md` → `authorization-security.md` |
| Plugin | `plugin-system.md` → `plugin-registry.md` |
| Tests, permission tests | `cypress-testing.md` |
| CI failure, seed or schema change | `ci-test-infrastructure.md` |
| API | `api-development.md` → `service-layer.md` |
| Telemetry, log messages | `telemetry.md` |

Always-on:

@.agents/skills/churchcrm/code-standards.md

@.agents/skills/churchcrm/git-workflow.md

Keep these heading names (this file links them):
[Task approval covers commit and push](.agents/skills/churchcrm/git-workflow.md),
[Mandatory Pre-Push Biome Check](.agents/skills/churchcrm/git-workflow.md),
[Strict vs Loose Comparisons](.agents/skills/churchcrm/code-standards.md).

## Environment

Canonical setup and verification: [DEVELOPING.md](DEVELOPING.md#shared-environment-setup).
Run `npm run env:check -- php` before PHP work, or
`npm run env:check -- integration --services` before integration tests.
Prepare dependencies, browsers, and service images while network access is
available. The readiness check uses installed tools and never installs packages.
Before opening a PR, `node scripts/dev/pr-check.js` (or `bash scripts/dev/pr-check.sh` with only Docker) runs lint, the changed Cypress specs and the PR screenshots, and prints the validation block for the PR body.
Run one stack at a time and default to the main one (`git-workflow.md`, "Local Docker
stack"). Playwright captures use the worktree/project in
`marketing-visuals-pipeline.md`, with the main stack stopped.

## Updating a skill

If a durable rule is missing or wrong, edit the existing card. Replace the sentence.
Do not append `<!-- learned: -->` essays. Do not paste catalogs from `src/`.

Plugin registry URL: `CentralServices::PLUGIN_REGISTRY_URL` (External branch today).

## Issue and PR readiness

Before triaging or implementing an issue, read [`docs/contributing/issue-readiness.md`](docs/contributing/issue-readiness.md). Check existing issues/PRs first, size work by review burden and risk, use epics for independently meaningful outcomes or cross-subsystem work, and treat `good first issue` as a maintainer certification. Keep issue intake friendly and PRs focused. Human maintainers remain accountable for decisions and approvals.

## Review bar and issue hygiene

- **High ROI (George's definition).** When George says "high ROI" for the project he means work that does one of three things: (1) makes our process much faster or better, (2) makes the end-user experience better for the church personas who use ChurchCRM (admins, finance staff, pastors, office staff, group leaders, members), or (3) prevents real harm, like private data leaking or money going wrong. Edge cases and craft or polish rank low. Tech debt counts only when it makes the process faster or better; persona-facing value outranks it. Use this definition whenever work is ranked: review queues, triage, dispatch order, and release selection.
- The definition governs the whole lifecycle:
  - **Open an issue:** real work only — a genuine defect at any severity, missing work a change depends on, or persona/process value under the definition. Preferences and speculative cleanup are never filed.
  - **Evaluate an issue:** rank by the definition — `pri:p0`/`pri:p1` for process-much-better, persona-experience, or harm-preventing value; the `low ROI` label for edge cases, polish, and tech debt that does not improve the process; a low-ROI unassigned item loses its `good first issue` offer.
  - **Evaluate a finding:** harm blocks a merge; real non-harm work becomes a follow-up issue; a low-ROI finding is a note in the review or dropped, and never blocks.
  - **Close an issue:** completed when the work lands; not planned when it is low ROI and uninvested, superseded, or ruled against; always thank outside authors.
- Reviews block only on harm: data loss, wrong money, a workflow a church cannot complete, or a security or permission regression. Nitpicks are not blockers and are not posted as findings. One hard block stands outside the harm list: a feature or bug fix with no new or updated tests blocks (the full hard-block list lives in `maintainer-review-gates.md`).
- A follow-up issue is filed for real work a review surfaces but the PR should not carry: a genuine defect at any severity, missing work the change depends on, or tests for real behavior. Preferences are never filed (style, naming, taste-driven refactors, speculative cleanup); if a finding is not a defect or missing work, it is a non-blocking note inside the review, or it is dropped. Nothing is filed for something fixed in the same PR that found it.
- Dedupe before filing: search open issues and PRs first, and update or link the existing item. One issue per defect.
- Every issue carries the labels that fit it plus a native issue type (Task, Bug, Feature, Epic, or Question). The retired `bug` and `Epic` labels are never used; the native type carries that meaning.
- Claim first: comment on the issue and be assigned before building, so two people never build the same thing.

## Pull requests

- Open every PR from a fork with maintainer edits enabled (`maintainer_can_modify: true` when creating it through the API). Maintainers refresh branches with `master` so CI runs on current code; a PR that blocks maintainer edits waits on its author for every update.
- Keep your PR branch current yourself: merge `master` in before pushing new commits, and resolve the conflicts. Never leave a stale or conflicted branch for a maintainer to repair.
- Open the PR as a draft. Mark it ready for review only when the work is finished and its tests pass — ready means ready to merge.

## Session hygiene

- One task per session: a fresh session between PR reviews and between issues — never carry one PR's diff into the next review
- PR reviews follow the token discipline in `.agents/skills/churchcrm/pr-review.md`: one fresh session per PR, explicit model routing for subagents, delta re-reviews keyed to the recorded head SHA — never a full re-read by default, and never poll CI with an agent loop
- Confirm `git branch --show-current` before committing docs
- Do not land cross-cutting skill edits on an unrelated feature branch
- After a push that fixes review comments, resolve every thread it fixed before you report done: check each against the pushed code, reply with the SHA when unclear, leave unfixed threads open (`git-workflow.md`)
- Do not merge or close issues unless the maintainer answers yes to a direct question
- User-visible behavior: open a docs tracking issue in ChurchCRM/docs.churchcrm.io (link it from the CRM issue when one exists). It does not block feature merge. Docs PRs wait for the release. See `docs/contributing/pr-review.md`
- Behavior changes: one PR carries the code and the Cypress specs. When the diff removes an element id that `playwright/` selects, update that capture in the same PR; `npm run lint` (`pr gates`) fails the push until it does. Add a new Playwright capture spec (`playwright/workflows/`) only when it passes the value test in `marketing-visuals-pipeline.md`; a standard click-through flow earns none. Images, videos and the manifest are generated artifacts, never committed to this repo; visuals publishes them to cdn.churchcrm.io. Check captures in a git worktree on its own compose project, never on the dev checkout, with the main stack stopped (one stack at a time: `git-workflow.md`): the pipeline deletes `src/Include/Config.php`
- Follow the human-first writing rules in [`docs/contributing/issue-readiness.md`](docs/contributing/issue-readiness.md): BLUF first, concise goals and outcomes, details only when they help a decision.
- Write the current state: positive instructions, no history, no negating comments, migrate a legacy page when you touch it (`skill-architecture.md`)
- Write little. Names and tests carry intent. Comment only to explain intent or a non-obvious constraint; do not narrate the code.
- If the PR author is the same GitHub user the agent is acting as, do not post a review comment. Fix the branch.

## Tests

Run the failing spec in isolation before committing test fixes, when the session's environment can run it. Before a push, run the specs the change touches locally and check UI changes in a browser in light and dark, at desktop, tablet, and phone widths, when the environment has them; a session without a toolchain declares the checks not run in the PR body instead (`git-workflow.md`, `cypress-testing.md`). Do not assume Cypress / Yasumi fixture shapes — read the source. `cy.visit()` paths start with `/`. Raw `fetch`, `cy.task` and `win.fetch` use `absoluteUrl()` from `cypress/support/urls.js` so a subdirectory install keeps the install path.
