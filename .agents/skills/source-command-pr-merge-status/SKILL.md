---
name: "source-command-pr-merge-status"
description: "Migrated source command `pr-merge-status`"
---

# source-command-pr-merge-status

Use this skill when the user asks to run the migrated source command `pr-merge-status`.

## Command Template

# /pr-merge-status

Report why a PR is not green, clear the stale blockers, and ask CodeRabbit to approve.

**Arguments:** a PR number or URL. With no argument, stop and ask for one. Do not guess a PR from the branch or the conversation.

Follow "Getting a PR to fully green" in `.agents/skills/pr-review-fix.md`. Its first step is `node scripts/dev/pr-merge-status.js <PR>`.

Report each gate as clear or blocking with the reason, what you resolved, and what the author must change. Post `@coderabbitai approve` only after the maintainer says yes.
