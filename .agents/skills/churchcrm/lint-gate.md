---
title: Lint Gate
intent: The one lint suite CI runs, what it guards, and the couplings that make an edit fail it. Load this before pushing, and whenever a lint check fails.
---

# Lint Gate

## The one command

```bash
npm run lint
```

That is the whole gate. It is the exact command the build job's **Lint and fast regression tests** step runs in `.github/workflows/build-test-package.yml`, and the pre-commit hook (`.githooks/pre-commit`, enabled by `npm install` via the `prepare` script) invokes the same command on every commit and blocks a red one. The pre-push hook runs it again as a backstop, except for docs-only pushes (below).

One definition, invoked from every place: a local green is a CI lint green by construction. Never run a hand-picked subset of the checks and call it the gate, except the docs-only check below. A subset drifts from CI, and what it misses returns as a red CI run on the PR. Before any push, run the full suite yourself and state the result in the PR body; a red suite is fixed before the push, never pushed for CI to discover.

## Docs and skill-only pushes

A push whose changes are only docs and skill files runs a quick validity check at pre-push instead of the full suite. The files are everything under `docs/`, `.agents/`, `.claude/commands/`, and any `*.md` file. Any other file in the push runs the full suite.

The check is `bash scripts/dev/docs-check.sh <base>`: no whitespace errors (`git diff --check`), and balanced code fences in each changed markdown file. It needs no Node or PHP. CI still runs the full suite on the PR, so the full gate always runs before merge.

The suite needs its toolchain once: `npm ci`, `npm run build:php`, `npm run test:php:install`. A host with Docker but no Node gets it with `bash scripts/dev/setup-dev.sh --docker`; the hooks then run the gate in that dev container. Only a session with neither Node nor Docker skips the hook, and that is not a red suite (see `git-workflow.md`).

## When the host PHP is not 8.4

The PHP regression tests run on the host `php`, and the suite needs PHP 8.4. Check `php -v` before you start, not at commit time — on an older host PHP that one check cannot pass, however clean the change is.

When the host PHP is not 8.4, do not stop and do not bypass the hook: run the whole gate in the Docker dev stack instead. The dev container carries PHP 8.4, and the repo is bind-mounted into it, so the gate tests your working tree:

```bash
bash scripts/dev/setup-dev.sh --docker   # once: starts the stack, installs the toolchain as your user
docker compose -f docker/docker-compose.dev.yaml exec -T --user "$(id -u):$(id -g)" \
  -e HOME=/tmp/host-user -e TMPDIR=/tmp/host-user/tmp webserver bash -c \
  'mkdir -p "$TMPDIR" && cd /home/ChurchCRM && npm run lint'
```

Run as your own user: a root run leaves root-owned `node_modules` and build output in your checkout. State the result in the PR body the same as a host result, naming where it ran: "lint green (dev container, PHP 8.4)".

Only when Docker itself is unavailable on the host is a wrong host PHP a block: report it, naming the PHP version gap. Never install a second PHP alongside the host one, and never reach for `--no-verify` — a gate that ran in the wrong environment proves nothing either way.

## What it guards

`scripts/lint/lint.js` runs every check in parallel and prints only the failures: the Composer lock pair, the PHP unit regression tests, Biome lint and format, the TypeScript typecheck, the tooling script tests (`tests/tooling/`), locale sync, the locale script tests and the locale terms check, and the convention validators — icons, namespace and use-statement case, ORM base classes, native dialogs, date input, custom-field access, subdir-safe URLs, Cypress conventions and spec coverage, seed-data-only, pinned Actions, upgrade and schema guards, and the PR gates.

## The coupling map

Most lint failures are couplings: an edit in one place is only half a change. The other half:

- **Edit a workflow under `.github/workflows/`** → the tooling tests read the workflows as fixtures (test summary, supported databases, full-suite-needed, shard specs). The supported-databases sync rewrites the `# supported floor` database images in `build-test-package.yml` from `supported-databases.json`; change a version there and the sync script's expectations move in the same PR.
- **Edit a script under `scripts/ci/` or `scripts/lint/`** → its unit tests in `tests/tooling/` move with it, in the same PR. Example: `scripts/ci/test-run-summary.js` ↔ `tests/tooling/test-run-summary.test.js`.
- **Edit `composer.json` (`src/` or `tests/php`)** → regenerate the matching `composer.lock` (`composer update --lock --no-install --working-dir=<dir>`) and stage both files together; the lock-pair check compares them.
- **Change a route, a page, or any behavior** → the spec-coverage check wants a Cypress spec that exercises it (see `cypress-testing.md`). Remove or rename an element id and the PR gates check fails while a `playwright/` capture still selects it; update the capture in the same PR.
- **Change `orm/schema.xml` or `src/mysql/install/Install.sql`** → the schema and upgrade guards want the registered upgrade script in the same change (see `db-schema-migration.md`).
- **Add or reword a translatable string under `src/` or `webpack/`** → run `npm run locale:build` and commit `locale/messages.po` (and the `locale/terms/missing/` queue it rewrites) in the same PR. The locale terms check compares the branch's new `gettext()` / `t()` literals against the catalog the branch carries; a string that lands without its catalog entry fails the gate instead of queuing for a separate terms PR. The master extraction remains the backstop for database, static-data and plugin-help terms.

## When it fails

A failing check prints its full output and usually names its own fix, often the exact command. Fix it and re-run the whole suite; do not commit around it. The emergency bypass is `git commit --no-verify`, justified in the PR description — expect CI to run the same suite and fail the same way.
