---
title: i18n & Localization
intent: How to add UI strings. New terms land with the code: run locale:build and commit the catalog in the same PR.
---

# i18n

Locale list: `src/locale/locales.json`. Country list: `src/ChurchCRM/data/countries.json`, read through `Countries` and `Country`; `LocaleInfo::getCountry()` links a locale to its country. Correcting a country: [docs/contributing/country-data.md](../../../docs/contributing/country-data.md).
The country decides phone formats, dialing code, currency, time zone, distance unit and postal rules. The locale decides words and grammar, family-name plurals included. Key a regional format to the country and a word rule to the locale, never to the alphabet.
Locale loop: [docs/maintainers/locale-pipeline.md](../../../docs/maintainers/locale-pipeline.md). Design: [docs/maintainers/locale-design.md](../../../docs/maintainers/locale-design.md).
Translation-agent rules: [Locale Translation](./locale-translation-workflow.md).
Feature localization guidance: `locale/README.md`.
Translations live in the repo: `src/locale/i18n/<locale>.json` is the source of truth, and each locale `.po`/`.mo` is compiled from it at build time (`npm run locale:compile`, part of `npm run build`). The `.po`/`.mo` are gitignored: never commit them. After a fresh checkout or a JSON edit, run `npm run locale:compile` before testing a non-English page. There is no outside translation service.
Extract job: `.github/workflows/locale-generate-terms.yml` (`Locale: extract terms`: waits 15 minutes after the last merge to `master`, then `npm run locale:build` (extract, prune, missing queue) and one terms PR, `locale: new terms from code (+N / -M) - <date>`, on `locale/terms/<version>`).
The terms PR body lists each new and removed msgid, where it is in the code, and **Needs a look** flags (code-like, HTML, whitespace, near-duplicate, reworded term that loses translations). Generator: `locale/scripts/lib/locale-terms-diff.js`; run it locally with `node locale/scripts/lib/locale-terms-diff.js --base HEAD` after `npm run locale:build` to see what your PR will add.

## Reports and PDFs

Downloaded and generated PDFs and reports render in the church's configured locale, never the signed-in user's; a report path reading the session locale is a defect ([report-locale.md](../../../docs/design/report-locale.md)).

## Feature PR

1. Wrap PHP UI text in `gettext()`
2. Wrap JS UI text in `i18next.t()`
3. Before introducing a msgid, compare it against `locale/messages.po` for case, punctuation, whitespace, and near-identical wording. Reuse the existing key for the same meaning; keep distinct wording when its context or meaning differs.
4. Before committing, review each added or changed `gettext()` / `i18next.t()` term against the existing catalog. Fix accidental variants in source; check for removed terms that would discard translations. Explain any intentional near-duplicates or rewordings in the PR body. The `Locale: terms guard` CI check runs this comparison on the PR diff. An intentional variant passes CI with the `locale-terms-ok` label.
5. Run `npm run locale:build` and commit `locale/messages.po` (and the `locale/terms/missing/` queue it rewrites) with the source. The lint gate's locale terms check fails a change whose new strings are not in the catalog it carries. The extraction on merge to `master` still runs, as the backstop for database, static-data and plugin-help terms, and for any string the diff scan cannot see (for example a `gettext()` call split across lines).

## Phrases

Use one whole phrase (`gettext('Delete Group')`) or `sprintf(gettext('Delete %s'), …)`.
SOV locales cannot reorder concatenated pieces such as `gettext('Delete') . ' ' . gettext('Group')`.

Title Case for chrome (labels, buttons, headings). Sentence case for help and toasts.
Keep acronyms `ID`, `URL`, `API`.

## Terms

- Source strings use US English spelling (color, organize, canceled, behavior, catalog). Regional spelling lives in the English variant locales (`en` is en-GB, `en-au`, `en-ca`, `en-za`, `en-jm`), never in the source.
- Reuse an existing msgid before adding one. Grep `locale/messages.po` for case, trailing punctuation, colon and ellipsis variants (`Save Changes`, `Loading...`) and use the existing form.
- Add no near-duplicate terms: one msgid per wording, differing only by case or punctuation.
- A PR that rewords a source term re-translates it in the same PR, so no locale loses it: `npm run locale:missing -- --term "New wording"`, translate, `npm run locale:apply` ([locale-pipeline.md](../../../docs/maintainers/locale-pipeline.md#rewording-a-string)). List each old term → new term in the PR body.

Family status in UI: Active / Inactive. Actions: Set Active / Set Inactive.

## Language review

Every PR that adds or changes UI text gets this check from its author before Ready and from its reviewer before merge:

- Correct US English: spelling, grammar, punctuation.
- Plain, professional wording a church volunteer understands: no jargon, variable names, or exclamation marks.
- One name per concept, matching the catalog and the status wording above, on every surface the PR touches.
- Capitalization follows Phrases above.
- Several values in one string use numbered placeholders (`%1$s`, `%2$d`) or named i18next variables, so translators can reorder them.

## Right-to-left

Check changed UI in a right-to-left language (Hebrew or Arabic) as well as English:

- Direction-aware classes and logical CSS: `ms-`/`me-`, `text-start`/`text-end`, `margin-inline-start`; never `left`/`right` for layout.
- Directional icons (arrows, chevrons) point the reading direction.
- Left-to-right values inside translated text (email, URL, phone, ID, code) stay readable.
- A new stylesheet loads in both directions (`webpack-typescript.md`, Skin Bundles).

## Counts

Put the number after a label so no language needs plural forms: `sprintf(gettext('Families emailed: %d'), $n)`, `i18next.t('Members copied: {{total}}', { total: n })`.
Use a named variable such as `total` in `i18next.t()`: a `count` option makes the extractor emit `one`/`other` terms, and languages with more forms (ru, pl, cs, ar) fall back to `other`.
Unit abbreviations (`{{minutes}} min left`) are fine. Keep existing translated plurals; rewording a msgid discards its translations unless the PR re-translates it.

## Moving UI

Translations are keyed by the English msgid, not the file. Moving a `gettext()` call to another page keeps its translations; rewording it discards them in every locale.

- Move the string verbatim. Do copy edits in a separate PR.
- Settings: reuse the `ConfigItem` tooltip via `SystemConfig::getSettingsConfig()` instead of retyping a label or tooltip in the view.
- Before adding a string, grep `src/locale/` for the old msgid and reuse it. A new msgid is a cost, so justify it in the PR body.
- Keep the wording on a move ("Hide X" → "Show X" is a new term).

JS: `i18next` loads in the footer — wrap inline `i18next.t()` in `$(document).ready()` / `DOMContentLoaded`.

Plugins ship their own translations. Plugin strings stay out of core `messages.po`.
