---
description: Sweep open PRs blocked on the UI validation recorded gate — check out each branch, build, reset the DB, browser-test the changed pages, upload the screenshots to the PR, record the verdict.
argument-hint: "[PR number, blank for the full sweep]"
---

# UI validation sweep

Run this exactly as written. Every step is mechanical. Do not improvise, do not skip steps, and never merge or approve anything.

Scope: if an argument was given, run Phase 2 for that one PR only. If no argument was given, run Phase 1 to build the list, then Phase 2 for every PR on it, one at a time, in list order.

## Phase 0 — setup (once)

1. Run `npm run docker:test:start`.
2. Open http://localhost and confirm the login page loads. Sign in as `admin` / `changeme` and confirm the dashboard loads.
3. If either check fails, stop and report it. Do not continue.

## Phase 1 — build the list (full sweep only)

The gate is the CodeRabbit custom check "UI validation recorded" in `.coderabbit.yaml` at the repo root. It never appears as a check-run name; do not search check runs for it. A PR is on the list when BOTH are true:

- Its diff changes at least one UI file: a path under `src/skin/` or `webpack/`, or a Twig template, or a PHP view that renders HTML.
- Its body does not contain a `## UI validation` section.

The list is the open PRs carrying the `ui-validation` label: run `gh pr list --repo ChurchCRM/CRM --state open --label ui-validation --limit 100 --json number,title,headRefName`. Only when the label search returns nothing, fall back to applying the two rules above to the output of `gh pr list --repo ChurchCRM/CRM --state open --limit 100 --json number,title,headRefName,body,files`. Print the list (number, title, branch) before starting Phase 2.

## Phase 2 — per PR, in this exact order

1. Create a worktree for the branch: `git worktree add ../ui-sweep-<number> <branch>`. Never switch the main checkout off master. The running stack serves the main checkout's files, so the browser would never see a worktree's code: every PR gets its own stack, started from its worktree, in steps 2 and 3.
2. Stop the main stack: `docker compose -p docker stop`. Then run `npm run build` in the worktree. If it exits non-zero, record the outcome as `BUILD FAILED`, restart the main stack with `docker compose -p docker start`, go to step 9, and do not touch the PR further.
3. Start this PR's stack from the worktree with `npm run docker:test:start`, then reset the database with `npm run docker:test:reset:db`. Open http://localhost, sign in as `admin` / `changeme`, and confirm the dashboard loads. If the reset fails twice or the dashboard does not load, record the outcome as `STACK FAILED`, go to step 9.
4. List the changed pages: from the PR's changed files, take every UI file from the Phase 1 rule. Write the page list down. Each UI file maps to the page it renders; when a file is a shared partial or layout, check the main page that includes it.
5. Browser test: create the folder `ui-checks/<number>/`. For every page, at every combination of theme (light, dark) and width (1280, 820, 375), open the page and save a screenshot named `<page>-<theme>-<width>.png` in that folder. That is 6 screenshots per page. For each screenshot record two facts: console errors (none, or the count) and horizontal scroll (no, or yes). Look at every screenshot. A page FAILS when any of these is true in any combination: a console error, horizontal scroll, overlapping or cut-off text, content running off the edge of the screen, a button or menu that cannot be reached, text that cannot be read against its background, a missing or broken-looking element.
6. Verdict: PASS when every page passed every combination. FAIL when any page failed.
7. Record the result on the PR:
   - PASS: append this block to the PR body with `gh pr edit <number> --body-file` (existing body plus the block; never remove existing text). Replace the bracketed parts with the facts from step 5.

     ```
     ## UI validation
     - Verdict: PASS
     - Pages checked: [comma-separated page paths]
     - Widths: 1280, 820, 375
     - Themes: light, dark
     - Console errors: none
     - Horizontal scroll: none
     ```

     Then post a comment on the PR titled `UI validation captures` and attach every screenshot from `ui-checks/<number>/` to it (upload the files through the PR page in the browser).
   - FAIL: do not edit the PR body. Post one comment on the PR in exactly this shape, and attach the screenshots of the failing combinations to it:

     ```
     UI validation: FAIL
     - [page], [theme], [width]px: [console errors: N / horizontal scroll: yes / what is broken]
     ```
8. Confirm the gate: wait up to 10 minutes, checking once a minute, for the PR's CodeRabbit pre-merge check result to update. Record whether the gate is now green or still red. Do not edit the block more than twice.
9. Clean up: run `docker compose ls`, find the project whose working directory is this PR's worktree, and remove that stack with `docker compose -p <that project> down -v`. Restart the main stack with `docker compose -p docker start`. Delete the `ui-checks/<number>/` folder (the screenshots live on the PR now) and remove the worktree with `git worktree remove ../ui-sweep-<number>`.
10. Print exactly one line: `PR <number>: <pages> pages — CLEARED / FAIL RECORDED / BUILD FAILED / STACK FAILED`. Then start the next PR at step 1. The database reset in step 3 happens for every PR, even if the previous PR passed.

## Rules

- One PR at a time. Never run two worktrees or two stacks at once.
- Only record a PASS for pages you actually opened and viewed at all 6 combinations.
- Fork branches: validate and comment exactly as above, but never push commits to them.
- No merges, no approvals, no label changes, no comments other than the two in step 7.

## Final report

When the list is done, print: total PRs, then the count and PR numbers for each outcome: CLEARED, FAIL RECORDED, BUILD FAILED, STACK FAILED, and any PR whose gate is still red after step 8.
