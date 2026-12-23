# /pr-review

Review a ChurchCRM pull request using the maintainer gates.

**Arguments:** a PR number or URL. With no argument, stop and ask for one. Do not guess a PR from the branch or the conversation.

First run `node scripts/dev/pr-review-prepass.js <PR>`. It makes no model calls and prints the opening line, linked issue, tests, UI-pass statement, unresolved threads, touched hard-block areas and added-line signals. Review only what it flags plus the diff; do not re-derive its facts.

Read in order:

1. `.agents/skills/churchcrm/maintainer-review-gates.md`
2. `.agents/skills/churchcrm/pr-review.md`

## Rules

- Draft in chat first. Do not post until a maintainer says to post.
- Do not approve. Do not merge.
- Hard blocks → Request changes. Everything else → Comment.
- UI changes: require a tablet/mobile manual pass. Ask for screenshots if they exist. Do not block only because shots are missing.
- UI changes: check `playwright/` for anything the diff removes or renames (ids, routes, settings, labels). Request changes if a spec or video would break; a missing new capture is only a follow-up.
- Dates, times, numbers, currency, timezone: follow `timezone-handling.md`. API/storage is ISO or naive `sTimeZone` wall-clock. Display settings are not parse formats. Wrong contract is Request changes.
- Posted reviews include a checkbox list of what is still open.
- Do not ask for `locale:build`.
- Be thankful. Do not nitpick.
