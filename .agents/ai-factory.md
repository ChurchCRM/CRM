# AI factory protocol

## What this is

Some ChurchCRM work is executed by an agent factory: label-dispatched
coding lanes run from [ChurchCRM/ai-tooling](https://github.com/ChurchCRM/ai-tooling),
under `agent-queue/`, with Hazel coordinating dispatch and the queue.

This page is the protocol for any agent session working in this repo:
a lane run, an interactive Claude Code, Codex, or Copilot session, or a
contributor's agent. It explains the signals you will see on issues and
PRs and the behavior those signals require.

It is a pointer, not a second copy of the process.

- Process and runner behavior: [ai-tooling `agent-queue/`](https://github.com/ChurchCRM/ai-tooling/tree/main/agent-queue)
- Detailed designs: [ai-tooling specs](https://github.com/ChurchCRM/ai-tooling/tree/main/agent-queue/specs)
- If this page and ai-tooling differ, ai-tooling wins. Work with no
  factory labels follows the normal repo rules; labels add the contract below.

## Label glossary

Queue labels live on issues:

| Label | Meaning |
|---|---|
| `agent:codex` | Queued for the Codex lane. |
| `agent:claude` | Queued for the Claude lane. |
| `agent:grok` | Queued for the Grok lane. |
| `agent:running` | A lane has claimed the issue and a run is active. |
| `agent:blocked` | A run stopped without finishing. The reason is on the issue. |
| `agent:review` | The run's PR cleared CI and the CodeRabbit gate; review is pending or running. |

PR labels:

| Label | Meaning |
|---|---|
| `built-by:codex` | The Codex lane built this PR. |
| `built-by:claude` | The Claude lane built this PR. |
| `built-by:grok` | The Grok lane built this PR. |
| `safe-to-merge` | CI, CodeRabbit, and the review lane are clear. |

`safe-to-merge` is a clearance signal only. Merging is always the
maintainer's click, never an agent's.

## Hands-off rules

- Never start work on an issue labeled `agent:running`.
- Never start work on an issue queued for a lane unless you are that
  lane's dispatched run. Being the same model or tool does not make an
  interactive session the lane.
- Never add or remove `agent:*`, `built-by:*`, or `safe-to-merge`
  labels. The runner manages run state; Hazel manages dispatch.
- Never relabel an issue to redirect it to another lane.
- Good First Issues never enter the factory. They are contributor
  stock, and the runner refuses them.

## If you are a lane run

The dispatch comment on the lead issue is your assignment. Read it
before the issue body plan you form for yourself: it names the lane,
the scope, and any grouping.

Grouped work ships as one PR:

- The lead issue carries the lane label and the dispatch comment.
- The comment names every issue in the group.
- One PR closes the whole group. Do not split it into per-issue PRs.

Sequential work is not grouped work. When parts must land in order
because each part needs the previous part's code, they ship as a
stack: the dispatch declares it (`Stack: <name>, part N of M, base:
<part N-1's branch>`), each part branches from its parent part's
branch, and its PR targets that branch, never `master`. The rules
live in `.agents/skills/churchcrm/git-workflow.md` (Stacked pull
requests); the canonical spec is
[`agent-queue/specs/stacked-prs.md`](https://github.com/ChurchCRM/ai-tooling/blob/main/agent-queue/specs/stacked-prs.md)
in ai-tooling.

If you cannot proceed, end with one line in this exact form:

```text
BLOCKED: <reason, and what would unblock it>
```

Use it for a missing decision, a missing base branch, or a failed premise.

Quota exhaustion is not a block. Do not emit `BLOCKED:` for it: the
runner detects the quota stop, returns the issue to its lane queue, and
pauses the lane until its reset.

## PR contract

- Pull request CI (`build-test-package.yml`, check `test-summary`) is the shipping gate.
- The lane watches its own PR after opening it. On red CI it makes at
  most two fix attempts on the same branch; after that the issue goes
  `agent:blocked` with the failing checks named.
- A CodeRabbit review pass on the current head is a hard gate.
- The review lane reads the PR in a fresh context and posts one verdict
  comment. A lane never reviews its own builds.
- Open the PR as a draft. Flip it to Ready when the work is complete:
  Ready is what starts the full CI.
- A review that requests changes puts the PR back to draft, and the author
  moves it to Ready once the changes are pushed. A Comment review leaves
  the draft state alone. CodeRabbit never changes it.
- `safe-to-merge` never authorizes you to merge. Merges are always
  George's (dawoudio's) click.

## Where state lives

Read state at its source. Do not copy it into issues, docs, or chat
summaries that will go stale.

- Ordered backlog: [QUEUE.md](https://github.com/ChurchCRM/ai-tooling/blob/main/agent-queue/QUEUE.md)
- Lane status and usage: [usage-live/](https://github.com/ChurchCRM/ai-tooling/tree/main/agent-queue/usage-live),
  as `status-<lane>.json` and `<lane>.json` per lane. A lane whose
  preflight fails reports phase `held` with the reason; nothing is
  claimed until it clears.
- Fleet rollup: `usage-live/fleet.json`, published by the Claude lane
  from every lane's files.
- Live view: the watch view in ai-tooling (`agent-queue/watch.py`).
- Per-issue state: the labels on the issue and its PR are the state;
  everything else is a view of them.

## Who is who

- The lanes (Codex, Grok, Claude) run from George's i7 and push as
  **dawoudio**, the host's own GitHub login. Claude reviews may claim
  at any time (`REVIEW_ANYTIME=1`); Claude builds stay gated on the
  machine being free.
- **Hazel** (GitHub: churchcrm-hazel) orchestrates: she maintains the
  queue, dispatches at George's direction, and verifies outcomes.
- **NanoClaw** is a separate Discord support agent. It is not a lane
  and does not take factory work.
