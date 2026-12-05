---
title: Code Standards
intent: Always-on floor. Topic skills and src/ hold the rest.
---

# Code Standards

PHP 8.4+. Versions: `package.json`, `composer.json`. Review: `maintainer-review-gates.md`.

- Use the ORM for database reads and writes. Follow `database-operations.md` for DDL
- Business logic in `src/ChurchCRM/Service/`. A service never names its callers (route, page, form, cart, report); see `service-layer.md`
- No pass-through shells: a function, class, or page that only forwards to another (a wrapper around a service method, a page that POSTs to itself to redirect) is deleted and its callers use the target directly
- `use` imports. Explicit `?int $param = null`
- Deleted `Functions.php` globals → `ChurchCRM\Utils\*`
- IDs: `(int)` or `InputUtils::filterInt()`
- Output: `InputUtils::escapeHTML()` / `escapeAttribute()`
- JSON in `<script>`: `InputUtils::jsonEncodeForScript()`
- Dates: inside the app a date is ISO (`Y-m-d`, church timezone). Only a date-picker text field uses `sDatePickerFormat`. Convert at the edge with `DateTimeUtils`: `normalizeDate()` / `parseAndValidate()` in, `formatForDatePicker()` out, `datePickerJsFormat()` for the widget. `type="date"` inputs and the API send ISO: check with `parseIsoDate()`. Never `strtotime()` / `createFromFormat()` on request input, never print an ISO date into a picker field (`npm run lint` checks)
- Redirects: `RedirectUtils` — not raw `header('Location')`
- Confirmations and messages: `confirmAction()` / `alertAction()` / `CRM.notify()`, never native or direct `bootbox.confirm/alert` (`frontend-development.md`)
- UI and styling: `frontend-development.md` is the only rule set (Tabler, light and dark, desktop/tablet/phone, `npm run lint`). Wrap `gettext()` / `i18next.t()`
- JS: new application JavaScript is a `webpack/` entry, registered in `webpack.config.js`, and loaded by the page that uses it with one `<script src="<?= SystemURLs::assetVersioned('/skin/v2/NAME.min.js') ?>">`. `src/skin/js/` is closed: do not add a file there and do not add to a file there. Behavior that already lives in `src/skin/js/` moves into a webpack entry in the same change, and those lines are deleted from `src/skin/js/`. Plugin JavaScript stays in the plugin. No inline `<script>` blocks for page logic; a one-line config handoff with `InputUtils::jsonEncodeForScript()` is fine. Read `window.CRM` at run time (inside `onLocalesReady`), never at module load (`webpack-typescript.md`)
- Reports: follow [reports.md](reports.md). Services format dates, money and labels from settings; templates only lay them out. Church-specific reports belong in a shareable plugin (`plugin-system.md`).
- Custom fields: `CustomFieldService` decides who may see a field (`canView()`) and writes values; pages and reports never map FieldSecurity or write `person_custom` / `family_custom` themselves (`npm run lint` checks)
- Tests with behavior changes
- Repo tooling is Node. PHP only when the script must load the app or ORM; shell only to bootstrap before Node exists. No Python.
- `package.json` scripts are what a developer runs by hand (documented), a lifecycle hook, or an entry point a workflow shares with local use. No aliases, no flag variants (`npm run x -- --flag`), no one-off tooling; run those with `node scripts/...`. A script is one command or a short `&&` chain of npm scripts. Shell logic (`||`, `&`, pipes, `cp`, `rm`, `find`) goes in `scripts/*.js` (Node, cross-platform)
- `npm run build` installs Composer dependencies, builds webpack, then signs the finished tree. Formatters and validators belong in `npm run lint` and the hooks, not the build
- Comments are rare. Names and tests carry intent. Do not restate the next line. Comment only a *why* that the code cannot say (CI trap, security invariant, deliberate deviation). Do not add paragraph comments in specs. A comment in `src/` never names a test, spec, Cypress or Playwright; say why the code behaves as it does.

## Strict vs Loose Comparisons

Inputs such as raw `$_GET` values can be strings, even for numeric fields.
When you change `==` to `===`, cast first: `(int)$type_ID === 11`.
Do not `(int)` a string slug getter.

## SystemConfig Settings

Define the `ConfigItem` in `buildConfigs()` and surface it in its area admin hub (`/admin/people`). No setting lives anywhere else; there is no all-settings page. A `ConfigItem` that no code reads is deleted. See `settings-placement.md`.

## Admin Page Headers

All new admin pages must follow this pattern for consistent navigation and styling. `Header.php` renders the page header; pass variables only.

**Route handler:** Pass breadcrumbs, title, subtitle via `$pageArgs`:
```php
'aBreadcrumbs' => PageHeader::breadcrumbs([
    [gettext('Admin'), '/admin/'],
    [gettext('Page Name')],
]),
'sPageTitle' => gettext('Page Title'),
'sPageSubtitle' => gettext('Optional subtitle'),
```

**View:** Include `Header.php` at the top (it renders breadcrumbs, title, subtitle automatically). Do NOT duplicate the header in the view—`Header.php` handles it.

See `src/admin/views/feature-toggles.php` and `src/admin/routes/system.php` (Feature Toggles page) for pattern example.
