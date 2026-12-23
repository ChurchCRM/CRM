# /pr-merge-status

Report why a PR is not green, clear the stale blockers, and ask CodeRabbit to approve. Follow "Getting a PR to fully green" in [`.agents/skills/pr-review-fix.md`](../../.agents/skills/pr-review-fix.md).

**Arguments:** a PR number or URL. With no argument, stop and ask for one. Do not guess a PR from the branch or the conversation.

1. Run `node scripts/dev/pr-merge-status.js <PR>`. It reads every gate with `gh` and makes no model calls: head SHA, review decision, merge state, failing CI, CodeRabbit's latest review, failing pre-merge checks, unresolved threads, title length.
2. For each open thread, read the file at the head SHA and decide fixed, not fixed, or unclear. A thread marked `[outdated]` is usually fixed; confirm it.
3. Resolve the confirmed ones: `node scripts/dev/pr-merge-status.js <PR> --resolve=ID,ID`. Leave the rest open.
4. Read `.agents/skills/churchcrm/maintainer-review-gates.md` and check the diff against the hard blocks. Report any that apply; do not post a review.
5. Report each gate as clear or blocking with the reason, and what you resolved. A failing pre-merge check is a blocker no thread resolution clears: name what the author must change.
6. If the result is clear and only the bot's `CHANGES_REQUESTED` remains, ask "Post `@coderabbitai approve` on #N?". After a yes, run the script with `--approve`.

Rules:

- Never approve, merge, or close.
- Never resolve a thread whose fix you did not confirm in the head code.
- Do not edit the PR title or branch; report what to change.
