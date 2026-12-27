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

A low-ROI finding never counts as a blocker here: under George's high ROI definition (`AGENTS.md`), an edge case, craft or polish, speculative cleanup, or tech debt that neither speeds nor improves the process is a note at most and never holds a PR open. Report a PR as blocked only on the harm bar (data loss, wrong money, an uncompletable workflow, a security or permission regression), red CI, or a missing required approval.
