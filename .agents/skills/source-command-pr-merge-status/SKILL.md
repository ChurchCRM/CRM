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

Harm blocks even in an edge case (data loss, wrong money, a workflow a church cannot complete, or a security or permission regression). A feature or bug fix with no new or updated tests also blocks under the [maintainer gates](../churchcrm/maintainer-review-gates.md#hard-blocks--request-changes). Apply the ROI definition in `AGENTS.md` after checking those gates. Low-ROI findings are review notes at most. Report red CI and missing required approvals as blocking.
