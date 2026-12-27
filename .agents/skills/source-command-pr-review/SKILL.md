---
name: "source-command-pr-review"
description: "Migrated source command `pr-review`"
---

# source-command-pr-review

Use this skill when the user asks to run the migrated source command `pr-review`.

## Command Template

# /pr-review

Review a ChurchCRM pull request using the maintainer gates.

**Arguments:** a PR number or URL. With no argument, stop and ask for one. Do not guess a PR from the branch or the conversation.

Run `node scripts/dev/pr-review-prepass.js <PR>` first (Token discipline, rule 4, in `pr-review.md`). Then read in order:

1. `.agents/skills/churchcrm/maintainer-review-gates.md`
2. `.agents/skills/churchcrm/pr-review.md`
3. `.agents/skills/churchcrm/church-review.md`

## Rules

- Draft in chat first. Do not post until a maintainer says to post.
- Do not approve. Do not merge.
- Hard blocks → Request changes. Everything else → Comment.
- Low ROI never blocks: a finding that is low ROI under George's high ROI definition (`AGENTS.md`) — an edge case, craft or polish, speculative cleanup, or tech debt that neither speeds nor improves the process — is a note at most, never grounds for Request changes. The merge bar is harm only: data loss, wrong money, an uncompletable workflow, a security or permission regression.
- Every draft includes the church-user impact line from `pr-review.md` Phase 6.
- UI changes: require a tablet/mobile manual pass. Ask for screenshots if they exist. Do not block only because shots are missing.
- UI changes: check `playwright/` for anything the diff removes or renames (ids, routes, settings, labels). Request changes if a spec or video would break; a missing new capture is only a follow-up.
- Dates, times, numbers, currency, timezone: follow `timezone-handling.md`. API/storage is ISO or naive `sTimeZone` wall-clock. Display settings are not parse formats. Wrong contract is Request changes.
- Posted reviews include a checkbox list of what is still open.
- Do not ask for `locale:build`.
- Be thankful. Do not nitpick.
- Token discipline: follow the Token discipline section in `pr-review.md`.
