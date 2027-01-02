---
title: Cypress Testing
intent: How to write, run and keep ChurchCRM Cypress specs, including permission (persona gate) tests. Load this for any spec work.
---

# Cypress Testing

Layout and how-to: `cypress/README.md`.
CI, shards, the test database, the test stack and the cleanup guard: `ci-test-infrastructure.md`.
Scripts: `package.json` (`test`, `test:api`, `test:ui`).
Config: `cypress/configs/docker.config.ts`.
App under test: `DEVELOPING.md` (`npm run docker:test:start`).

## Where tests go

Every new behavior test is a Cypress E2E spec. Server logic is tested through its route with an API spec. A PHP test is allowed only for an assertion a Cypress spec cannot make (the rule is in `tests/php/README.md`); a PR that adds one outside those cases is asked for a Cypress spec instead.

- API: `cypress/e2e/api/` (admin-only APIs in `api/private/admin/` named `private.admin.*`; the rest in `api/private/standard/` and its siblings)
- UI: `cypress/e2e/ui/` (admin-only pages in `cypress/e2e/ui-admin/` named `admin.*`)
- A spec holds one audience. An admin-only route or page is tested in an admin folder, never inside a standard spec
- Helpers: `cypress/support/` — use `cy.setupAdminSession()` (or the current role session helper) instead of inventing login. An API-key call (`makePrivate*APICall`) replaces the PHP session: for a fresh admin session, call `cy.adminRequestLogin()` from `cypress/support/test-env.js`, then `cy.visit()` the page under test, since it loads none. `cy.freshAdminFormLogin()` is only for specs that test the sign-in form or where sign-in lands.

## Must

- New endpoint or user-visible flow gets a test in the same PR (`maintainer-review-gates.md`)
- Clear `src/logs/$(date +%Y-%m-%d)-*.log` before a local run; read the log even if the spec passes
- Before push, run the specs the change touches locally: `npm run docker:test:reset:db`, then `cypress run` with a comma-separated `--spec` list (new specs plus the existing ones for pages you changed). The reset replaces the test database with the seed, so aim runs only at the test stack. Seed rows that specs approve or delete are gone until the next reset. Specs that need a record should create their own, not consume a seed row
- Test the workflow a church person does, not CRUD. Name each UI spec for a role and a goal ("treasurer closes a deposit", "secretary merges two families") and walk the steps they take on the page: set up their data through the API, act in the UI, then assert what they see after a reload and what the API now holds. A feature or migration PR covers every flow the page offers: save, delete with its confirm, filter, report or export, the next page in the flow, and the user the role check turns away. An API spec proves the endpoint contract; it does not stand in for the page flow
- Test behavior, not presence. A test asserts what a user gets, saves, or is denied. Do not add tests that only check a page renders, a link navigates, a button fills inputs, or an element `not.exist` on a page that never had it. Negative tests are for permission and validation rules that the server enforces; one per rule. A role wrapper applied once to a route group gets one denial test; a wrapper added route by route gets one per route. Denial tests use the zero-permission user (`makePrivateNoPermAPICall`). Fold several checks of one page into one test
- Page coverage: use the detailed workflow spec that already visits a page. Add a health-only entry in `cypress/support/page-health-pages.js` only when detailed coverage is missing. Remove that entry when a detailed workflow covers it. Informational pages may retain health-only coverage
- A test never branches on missing data and passes by logging "skipping". Create the record in a `before` hook through the API, or drop the test
- Stable selectors: `id`, `data-cy`, `name`, href/text — not visual utility classes
- Optional demo values go in `src/admin/demo/config.json`, which keeps the Cypress seed stable
- Delete what a spec creates, in `after`, through the API. The row-count guard fails a spec file that leaves rows behind; a deposit you closed must be reopened before it can be deleted (`ci-test-infrastructure.md`)
- Permission checks are persona gate rows, never a flag-named helper in a spec (Permission tests, below)
- Commit specs without `.only` / `.skip`
- `allowCypressEnv` is false. Secrets go through `cy.readEnv(key)` or `cy.rememberTestEnv(keys)` / `Cypress.testEnv(key)` in `cypress/support/test-env.js`. Public run flags (`rowCountGuard`, `LOCALE_TIER`) use `Cypress.expose()`; select the locale tier with `--expose LOCALE_TIER=full`
- Mailpit lives at `Cypress.mailpitUrl()` for `cy.request()`; use the `mail:*` tasks where the stack may have none. The config resolves it from `MAILPIT_URL` or `MAILSERVER_GUI_PORT`, so a run on an isolated stack reaches that stack's Mailpit, not the developer's on 8025
- The server counts days in `sTimeZone`; CI's browser is on UTC, a day ahead every evening. A spec that builds dates from the browser clock calls `cy.useChurchTimeZone()` in a root `before()` and `cy.useHostTimeZone()` in a root `after()` (`cypress/support/church-time-zone.js`). Check it locally with `TZ=UTC npx cypress run ...` between 8 pm and midnight Eastern
- Comment only a CI or Cypress trap, in one line.

## Page load coverage

The staff and admin health specs visit only URLs in `cypress/support/page-health-pages.js`. They check document status, same-origin 5xx responses, missing scripts/styles, and uncaught JavaScript exceptions. They contain no page-specific content assertions.

Track missing actionable workflows in focused issues. Replace their health entries as detailed tests land. Do not add a second visit merely to assert HTTP 200 on a page already exercised by a workflow. `mvc-pages.js` is a separate inventory for authentication boundaries and install-path checks; it does not describe missing workflow coverage.

## Install path

A site can live under `/churchcrm`. Cypress resolves root-relative paths in `cy.request`, `cy.visit` and `cy.intercept` against `baseUrl`, so those are fine. Raw `fetch`, `cy.task` and `win.fetch` do not: `new URL('/path', 'http://host/churchcrm/')` drops the install path and hits the origin.

Use `absoluteUrl(path)` from `cypress/support/urls.js` for any URL that leaves Cypress. It strips a leading slash, forces a trailing slash on the base, and resolves so both root and subdirectory installs keep the install path. It throws if the result drops the install path, so a bad call fails at the construction site with the path, base and result.

When a task or raw fetch fails, put the URL, status and a short body snippet in the error. The JUnit artifact only carries the message; without the URL the next person has to reconstruct which host and path were hit.

```js
import { absoluteUrl } from "../../../support/urls";

cy.task("passwordReset:race", { url: absoluteUrl(url()), password });
fetch(absoluteUrl("/api/background/timerjobs"), { method: "POST" });
```

`npm run lint` (`subdir-safe urls`) scans `cypress/` for the constructions that discard the install path: a literal root-relative first argument to `new URL()`, a zero-arg `url()` call passed to `new URL()`, a raw `fetch('/…')`, or a `location.href` assignment. A server-provided path that already includes the install prefix stays `new URL(serverPath, baseUrl)` so Cypress does not double the prefix. A deliberate root-relative line ends with `// subdir-ok: <reason>`.

**Form actions that already contain the root path.** A form `action` (or any server-rendered URL) built with `SystemURLs::getRootPath()` / `$sRootPath` already includes the install prefix on a subdirectory install (`/churchcrm/finance/reports/giving-statements`). Concatenating it (or passing it raw) to `cy.request` / `cy.visit` makes Cypress resolve it against `baseUrl` again, producing `/churchcrm/churchcrm/…` and a 404. The PR workflow only runs the root path, so this only fails in the full CI subdirectory suite. Prefer a known relative path (`"/finance/reports/giving-statements/download"`) or strip the base path and call `absoluteUrl(relative)`. Do not hand a full root-relative action that already includes the install path straight to Cypress.

`cypress/e2e/ui/navigation/install-path-requests.spec.js` loads every page and fails on a same-origin request outside the install path. Bugs in server-built URLs, `.htaccess` or cookie paths show up in the full CI subdirectory run.

## Database access

A behavior spec creates, changes, reads and deletes records through the API or the UI, the way a user or a client would. Take ids from the create response, assert on API reads or the page, clean up with the API (`cy.cleanupEvents()`, deactivate and `DELETE /api/ministries/ministries/{id}`). Never write a row the app would not write: a ministry inserted by SQL has no team, pool group or calendar.

`cy.dbQuery()` is for two things only:

- a dedicated schema spec: columns, UNIQUE keys, foreign keys and their ON DELETE rules, enum domains, migrations (`private.volunteer.setup.spec.js` for Volunteer v2). A constraint test goes in such a spec, not in a behavior spec
- a deterministic fixture or reset utility that does not stand in for the rule under test: a named function in `cypress/support/` for a state no route writes, or for time passing (`member-sign-in-fixtures.js`: a passkey, a grant's last day, an expired link). It passes its own file, `cy.dbQuery(sql, params, { fixture: "cypress/support/<file>.js" })`

To request pages while a database rebuild is in flight, pause it with the `rebuild:*` tasks (`cypress/e2e/new-system/06-start-fresh.spec.js`) and run `rebuild:resume` in `afterEach`.

Settings go through `cy.setSystemConfig()` (the admin API checks them); capture with `cy.getSystemConfig()` and put back with `cy.restoreSystemConfig()`. An x-api-key request answers with its own session cookie, so a step between a sign-in and the pages it opens runs in `inOwnCookieJar()` (`cypress/support/cookie-jar.js`).

```js
// Not: POST, then SELECT event_id FROM events_event WHERE event_title = ?
cy.makePrivateAdminAPICall("POST", "/api/events", event, 200).then(({ body }) => {
    eventId = body.eventId;
});
```

`npm run lint` checks SQL use under `cypress/`. A file may use SQL only when `cypress/db-access.json` approves it (`kind` `schema` or `fixture`, and a `reason`) or its baseline allows that many uses. Approval is for schema specs and support utilities; a behavior spec sits on the baseline. The baseline only goes down: after moving a spec to the API, run `node scripts/lint/validate-cypress-db-access.js --update`. `--report` prints the counts by category. The `db:query` and `db:upgradeBlock` tasks enforce the same list at run time: they refuse a spec the list does not name, and only an approved schema spec changes the schema or runs an upgrade block. If an endpoint lacks what a real client needs (an id, a field), fix the endpoint; do not add one only for tests.

## PDF reports

- Include names, memos and addresses containing HTML metacharacters and Unicode in route-level regressions. Check that text stays literal and totals remain correct. Use the current test policy above; avoid adding standalone PHP scripts for report behavior.
- A PDF content assertion, a screenshot's existence and a physical stock-alignment pass are separate evidence. Record each pass explicitly; inspect generated screenshots before claiming visual validation.

- Assert report text with `pdfText()` from `cypress/support/pdf-text.js`: `cy.request({ encoding: "binary" })`, inflate each FlateDecode stream with `DecompressionStream("deflate")`, collect the `(text) Tj` operands. No PDF parser dependency needed
- Assert a sequence after a unique marker, not `includes` alone, so the test proves which record printed what
- The directory report pre-selects classifications (Unassigned people never print); `DELETE /api/family/{id}` only unlinks members, use `?deleteMembers=true` when the test created people

## Read APIs in UI specs

Inside a UI spec, read data between visits with `cy.request("/api/…")` (same origin, cookies sent). The `makePrivate*APICall` helpers send `X-API-Key`, and the fresh PHP session cookie in the response replaces the `setupAdminSession()` login, so the next `cy.visit()` lands on the login page. Use the API-key helpers in API specs.

## Run a spec

```bash
npx cypress run --config-file cypress/configs/docker.config.ts --spec "cypress/e2e/ui/path/to/test.spec.js"
```

Stack, reset and scripts: `ci-test-infrastructure.md`.

## Layout and helpers

- API specs: `cypress/e2e/api/private/{standard,admin,...}/`
- UI specs: `cypress/e2e/ui/[feature]/`
- Configs: `cypress/configs/docker.config.ts` (every CI job and `npm run test*`) and `cypress/configs/new-system.config.ts` (setup wizard, `npm run test:new-system`). Every script passes `--config-file`; credentials live in these configs
- Support: `cypress/support/ui-commands.js`, `cypress/support/api-commands.js` (imported from `cypress/support/e2e.js`)
- CI logs: `cypress-terminal-report` captures browser console output into `cypress/logs/`, uploaded as GitHub Actions artifacts

## API Specs

`cypress/e2e/api/**` tests only the API.

- Authenticate with the API-key helpers in `cypress/support/api-commands.js`: `cy.makePrivateAdminAPICall`, `cy.makePrivateUserAPICall`, the role-specific `makePrivate*APICall` variants, and `cy.apiRequest` for non-failing requests. When the cookie session itself is under test, log in with `cy.request` inside `cy.session`, never through the login page
- No `setup*Session` UI-login commands and no `cy.visit` in an API spec. `npm run lint` holds the folder to this
- Rendered HTML, page and DOM checks belong in the UI groups (`cypress/e2e/ui/**` staff, `cypress/e2e/ui-admin/**` admin)
- One spec file per area and auth role (route group plus role), not one per endpoint or case. Every file pays Cypress startup and the row-count guard (#9769), so add a test to the existing area spec before creating a file
- No pure-404 negative tests. A not-found check is one case inside a routing-contract spec
- The spec leaves DB row counts unchanged; clean up in its `after`
- No `cy.wait(<ms>)`, except for a documented external rate limit
- CI runs API as one shard. Keep it fast by spec hygiene, not more shards

Cover each endpoint with:

1. Success: valid payload, 200, expected data structure and property types
2. Validation: invalid input (bad dates, missing fields), 400
3. Auth: 401 unauthenticated, 403 insufficient role
4. Edge cases: null values, empty arrays, boundaries

```javascript
describe('POST /api/payments', () => {
    it('creates a payment with valid data', () => {
        const payload = { familyId: 1, amount: 100.00, method: 'CHECK', date: '2024-01-15' };

        cy.makePrivateAdminAPICall("POST", "/api/payments", payload, 200)
            .then((response) => {
                expect(response.body).to.have.property('success', true);
            });
    });

    it('returns 400 for an invalid date', () => {
        cy.makePrivateAdminAPICall("POST", "/api/payments",
            { familyId: 1, amount: 100.00, method: 'CHECK', date: 'invalid-date' }, 400);
    });

    it('returns 401 when not authenticated', () => {
        cy.apiRequest({ method: "POST", url: "/api/payments", body: {}, failOnStatusCode: false })
            .then((response) => {
                expect(response.status).to.equal(401);
            });
    });
});
```

## Cypress 16

The repo is on `cypress ^16.7` (`package.json`).

- `Cypress.env()` is removed (`allowCypressEnv: false`). Read secrets with `cy.readEnv` / `cy.rememberTestEnv` (`cypress/support/test-env.js`); expose public non-secret values with `Cypress.expose()` from the config
- `cy.request()` makes API calls. `cy.intercept()` is for requests the app itself makes
- Do not use `--workers` or `--shard`: specs share one database and the row-count guard. CI shards with `scripts/ci/shard-specs.js` by duration across separate runners (`ci-test-infrastructure.md`)
- Chrome is the browser (`--browser chrome` in `.github/actions/run-cypress-tests/action.yml`); Electron is deprecated in Cypress 16, so a new config or job names Chrome
- Memory: `manageBrowserMemory` replaces `experimentalMemoryManagement` in a config

## UI Specs

Log in with `cy.session()`-based commands in `beforeEach`:

```javascript
describe('Feature X', () => {
    beforeEach(() => {
        cy.setupAdminSession();
        cy.visit('/path/to/page');
    });

    it('completes the workflow', () => {
        cy.get('#element-id').click();
        cy.get('#result').should('exist');
    });
});
```

Session commands (credentials come from the config's `env`):

- `cy.setupAdminSession()` (`admin.*`)
- `cy.setupStandardSession()` (`standard.*`)
- `cy.setupNoFinanceSession()` (`nofinance.*`)
- Other role sessions: `cypress/support/ui-commands.js`

Add a credential needed by both runners to both `cypress/configs/docker.config.ts` and `cypress/configs/new-system.config.ts`. Credentials stay in config, never in spec files.

Other helpers: `cy.typeInQuill(selector, text)`, `cy.tomSelect*`, `cy.waitForNotification()`.

Spec structure:

- Select by element id, `data-cy` or `name`; keep those ids stable in templates
- Test complete user workflows end to end
- Name tests for the behavior they check
- Keep each test independent of state left by another
- Delete commented-out code and TODOs

## Debugging 500 Errors

Find the root cause of every HTTP 500 in a spec.

1. Clear logs: `rm -f src/logs/$(date +%Y-%m-%d)-*.log`
2. Run the failing spec
3. Read `src/logs/$(date +%Y-%m-%d)-php.log` and `-app.log`

Common causes: `HttpNotFoundException` (wrong route path, e.g. `/api/family/` vs `/api/families/`), `PropelException` (ORM query, missing column, type mismatch), `TypeError` (null where an object is expected), missing middleware or wrong middleware order.

Review both logs after every run, including passing runs, to catch silently logged exceptions.

## Keep Tests in Sync with Code

Update the specs in the same commit as the code change:

- Required field added or removed: update validation specs
- API response schema changed: update response assertions
- Form layout or labels moved: update element existence and navigation steps
- Dropdown options changed: update selector assertions

Workflow: change the code, run the existing specs, update them to the new behavior with the same intent, rerun, review code and spec diffs together, commit both. Fix or rewrite failing specs; commit without `skip()` / `.only()` and without commented-out tests.

New API endpoints ship with specs in `cypress/e2e/api/private/standard/` (standard-user endpoints) or `cypress/e2e/api/private/admin/` (admin-only), covering success, response shape and 401.

Before committing: clear logs, run the touched specs, read both logs, commit once specs pass and logs are clean.

## Timing-Based Flakiness

| Pattern | Rule |
|---------|------|
| `cy.intercept()` placement | Register before `cy.visit()` or the triggering action |
| Mutations | `cy.wait("@alias")` on every POST/PUT/DELETE, including reset/cleanup calls |
| `select()` | Start from a different baseline value; selecting the current value fires no `change` event |
| `cy.contains()` | Scope to a container id; a bare `cy.contains("text")` can match sidebar nav |

Checklist for a spec that saves or loads state:

- [ ] `cy.intercept()` registered before `cy.visit()` or the interaction
- [ ] Every mutation has a `cy.wait("@alias")`, reset calls included
- [ ] `select()` tests start from a known different value
- [ ] `cy.contains()` scoped to a container

## Permission tests

Design and rules: `docs/design/authz-test-strategy.md`. Roles and middleware: `authorization-security.md`.

A permission test says which persona can or cannot reach a surface. It names no flag and no middleware, so the RBAC redesign (ADR 0002) changes persona data, not specs.

### Pieces

| File | Holds |
|---|---|
| `cypress/support/personas-data.js` | Each persona: seed user, login or API key, the flags it documents |
| `cypress/support/gates/<surface>.js` | Rows for one surface; `gates/index.js` joins them |
| `cypress/support/gates/personas.js` | Persona groups (`STAFF`, `except(...)`) for `allow` and `deny` lists |
| `cypress/support/gate-runner.js` | `runApiGates(persona)` and `runPageGates(persona)` turn rows into one `it()` each |
| `cypress/e2e/{api,ui}/personas/<persona>/` | One spec per persona that calls the runners |
| `cypress/support/gates/coverage.js` | Every PHP file under `src/` with a role middleware, and how its gate is tested |
| `cypress/e2e/api/private/security/gate-coverage.spec.js` | Fails on an unlisted gated file, a stale entry, or more pending entries than `MAX_PENDING` |

### Add a gated route or page

1. Add a row to `gates/<surface>.js`: `id`, `audience`, `classification`, `api: { method, url }` and/or `page`, `allow`, `deny`. `deny` includes the nearest neighbor (the persona with the adjacent grants but not this one) and `zero-permission-staff`. `allow` lists at least one persona that must succeed.
2. Probe a safe read. A route that mutates is `denyOnly: true`: the runner sends refused personas only, never an allowed one that would change data.
3. One row per enforcement boundary. A middleware added once to a route group gets one row; a middleware added route by route gets a row per route.
4. List the file in `COVERAGE` (`gates/coverage.js`) with `rows: [...]`, an existing `spec`, or a `pending` reason. A `pending` entry counts against `MAX_PENDING`; give a gate a row before raising the cap.
5. Run the persona specs and `gate-coverage.spec.js` on the test stack.

A denial is a 403 JSON body with `success: false` for the API, or a redirect to `/system/access-denied` for a page. Only the access-denied page's own spec asserts the role text.

### Add a persona

1. Add the seed user to `cypress/data/seed.sql` (named columns, password `changeme`) and its API key to the Cypress configs; `npm run lint` (`cypress api keys`) checks every `*.api.key` against the seed.
2. Add the persona to `personas-data.js` with a stated intent and its `flags`.
3. Add it to the lists in the rows it belongs to, and add `cypress/e2e/{api,ui}/personas/<persona>/` specs that call the runners.

A persona that is a portal member signs in by session and has no API key.

### Change a gate

Change `allow` or `deny` in the row. If the middleware moved to another flag, the row stays and only `flags` in `personas-data.js` changes.
