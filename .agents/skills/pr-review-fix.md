# PR Review & Fix Workflow

Use this after a human or bot leaves review comments. It follows `churchcrm/git-workflow.md`.

1. Read every thread: the GraphQL call in `churchcrm/pr-review.md` Phase 1 (inline threads from people and bots, plus review states), `gh pr view <num> --comments`, and the Files changed tab.
2. Confirm you are on the PR branch (`git branch --show-current`).
3. Apply each requested change as a separate logical edit. Treat Copilot and other-agent suggestions as hints; verify each against the ChurchCRM skills.
4. Run `npm run lint` and the matching build (`npm run build:php`, `npm run build:webpack`, or `npm run build`) when the session's environment can run them. In a session without a toolchain, they do not block the commit — name them as not run when you report (`git-workflow.md` → Sessions without a toolchain).
5. Commit the fixes under the task approval; the diff goes in the PR.
6. Push to the PR branch without a separate push approval — one push for the whole batch of threads, not one per fix. Use a conventional commit; use `--force-with-lease` only for a rebase of that same branch.
7. After the push, check each thread against the pushed code and resolve the ones it fixed. Reply with the commit SHA when the fix is not obvious. Leave unfixed threads open with a reply and list them in your report.
8. Propose a durable pattern as a skill edit in a separate follow-up PR.

## Bot review comments

CodeRabbit reads the diff and the skill cards. It finds repo-rule slips, missing tests for changed behavior and unescaped output. It does not run the stack, so it misses runtime coupling (seed counters, spec order, a 404 on a signed-in route); CI finds those.

- Verify each finding against the code. Fix a real one. A finding it labels Minor, Quick win or preventive rides the next push that has to happen anyway, because every push restarts CI. Say so in one line on the thread and resolve it.
- It reviews a limited number of times per hour and pauses after a few commits, so later commits can go unreviewed. Its pre-merge checks update only on a review: a gap you fixed stays red until the next one, and a `changes_requested` review from the bot clears the same way.
- A bot editing a thread you resolved, a refreshed summary comment and a "thanks" reply are echoes. They need no action.
- A required check that never started because of `paths:` in the workflow is not a failure (`ci-test-infrastructure.md`).

## Getting a PR to fully green

CodeRabbit approves a PR itself (`request_changes_workflow` in `.coderabbit.yaml`) only when every gate below holds. A green CodeRabbit status check is not approval.

| Gate | Where to read it | Clears when |
|------|------------------|-------------|
| Open review threads | GraphQL `reviewThreads` (`isResolved`, `isOutdated`) | Each thread is resolved. CodeRabbit lists the ones blocking it under "Automatic approval withheld" in its summary comment |
| Bot review state | `reviewDecision`; `reviews` by `coderabbitai` | `CHANGES_REQUESTED` stays until the bot reviews again, or until `@coderabbitai approve` |
| Pre-merge checks | "Pre-merge checks" block in the bot's latest review | Fix the cause (title over 72 chars, issue assessment, docs) and wait for the next review |
| Hard blocks | `churchcrm/maintainer-review-gates.md` | A maintainer judges these; the bot's checks mirror only some |
| CI | `gh pr checks` | Green on the current head |

Procedure:

1. Read the head SHA, `reviewDecision`, the bot's latest review and summary comment, and every unresolved thread.
2. For each unresolved thread, read the file at the head SHA. A thread marked outdated is usually fixed; confirm it, do not assume.
3. Resolve a thread only when the head code addresses it (`resolveReviewThread`). A fixed thread nobody resolved is what usually stalls approval.
4. Leave unfixed threads open with a reply, and fix them in one batch push.
5. When every thread is resolved or deliberately left open, post `@coderabbitai approve` as a top-level comment. It resolves the threads CodeRabbit started and requests approval. Posting it is an outward-facing comment: ask the maintainer first.
6. Keep the PR title under 72 characters with no conventional-commit prefix.

`/pr-merge-status <PR>` runs this procedure and reports the result. Agents never approve or merge themselves.
