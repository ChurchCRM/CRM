# /pr-merge-status

Report why a PR is not green, clear the stale blockers, and ask CodeRabbit to approve. Follow "Getting a PR to fully green" in [`.agents/skills/pr-review-fix.md`](../../.agents/skills/pr-review-fix.md).

**Arguments:** a PR number or URL. If omitted, use the PR for the current branch.

1. Read the head SHA, `reviewDecision`, mergeability, `gh pr checks`, the latest `coderabbitai` review and its summary comment (the "Automatic approval withheld" list and "Pre-merge checks").
2. List every unresolved review thread (GraphQL `reviewThreads`). For each, read the file at the head SHA and decide: fixed, not fixed, or unclear.
3. Resolve the threads confirmed fixed (`resolveReviewThread`). No approval needed. Leave the rest open.
4. Read `.agents/skills/churchcrm/maintainer-review-gates.md` and check the diff against the hard blocks. Report any that apply; do not post a review.
5. Report: head SHA, each gate (threads, bot state, pre-merge checks, hard blocks, CI) as clear or blocking with the reason, and what you resolved.
6. If only the bot's stale `CHANGES_REQUESTED` remains, ask: "Post `@coderabbitai approve` on #N?" Post it only after a yes.

Rules:

- Never approve, merge, or close.
- Never resolve a thread whose fix you did not confirm in the head code.
- Do not edit the PR title or branch; report what to change.
