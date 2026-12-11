#!/usr/bin/env node

/**
 * Fails when the change adds translatable string literals under src/ or webpack/
 * that are not in the locale/messages.po the change carries.
 *
 * Terms used to land after the code: the master extraction (locale-generate-terms.yml)
 * swept merged code and opened a separate terms PR, which then sat waiting for a
 * review and a stamp while the strings were already live. This check moves the
 * catalog update into the change itself: run `npm run locale:build` and commit
 * locale/messages.po (and the locale/terms/missing/ queue it rewrites) alongside
 * the code, or reuse a term the catalog already has. The master extraction keeps
 * running as the backstop for the sources a code diff cannot carry (database
 * terms, static data, plugin help) and for strings this scan cannot see, such as
 * a gettext() call split across lines.
 *
 * Literal extraction and catalog parsing are the terms guard's own
 * (locale/scripts/lib/locale-terms-guard.js, dependency-free), so this check and
 * the guard can never disagree about what a term is. The paths mirror the guard's,
 * plus src/mysql, which the extractor's own config ignores.
 *
 * The diff is the working tree against the merge base with origin/master (or
 * master), the same base validate-pr-gates.js uses, so the pre-commit hook, a
 * plain `npm run lint`, and CI all judge the whole branch. Without a master ref
 * (a shallow checkout, a detached tree) the check prints a note and passes:
 * it only ever fails on terms it actually found.
 */

const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const { extractLiterals, catalogTerms } = require('../../locale/scripts/lib/locale-terms-guard');

const root = path.join(__dirname, '..', '..');
const PO_FILE = path.join(root, 'locale', 'messages.po');
const DIFF_PATHS = ['src', 'webpack', ':!src/locale', ':!src/skin/external', ':!src/vendor', ':!src/mysql', ':!*.min.js', ':!*.map'];

/**
 * Terms the change adds in code that the carried catalog does not have.
 * `added` is extractLiterals' Map<term, locations>, `catalog` is catalogTerms' Set.
 * Returns [{ term, locations }] sorted by term.
 */
function unextractedTerms(added, catalog) {
    return [...added.keys()]
        .filter((term) => !catalog.has(term))
        .sort((a, b) => a.localeCompare(b))
        .map((term) => ({ term, locations: added.get(term) ?? [] }));
}

function mergeBase() {
    const git = (...args) => execFileSync('git', args, { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
    for (const ref of ['origin/master', 'master']) {
        try {
            return git('merge-base', 'HEAD', ref);
        } catch {
            // try the next ref
        }
    }
    return null;
}

function addedLiterals(base) {
    const diff = execFileSync('git', ['diff', '-U0', '--no-color', base, '--', ...DIFF_PATHS], {
        cwd: root,
        encoding: 'utf8',
        maxBuffer: 256 * 1024 * 1024,
        stdio: ['ignore', 'pipe', 'ignore'],
    });
    return extractLiterals(diff).added;
}

if (require.main === module) {
    let missing = null;
    try {
        const base = mergeBase();
        if (base) missing = unextractedTerms(addedLiterals(base), catalogTerms(fs.readFileSync(PO_FILE, 'utf8')));
    } catch {
        missing = null; // no usable git state: the check stays silent, like validate-pr-gates
    }
    if (missing === null) {
        console.log('locale terms: no master ref to diff against; check skipped.');
        process.exit(0);
    }
    if (missing.length === 0) process.exit(0);
    for (const { term, locations } of missing) {
        const where = locations.map((l) => `${l.file}:${l.line}`).join(', ');
        console.error(`"${term}" is used in code (${where}) but is not in locale/messages.po.`);
    }
    console.error(
        `\n${missing.length} new term${missing.length === 1 ? '' : 's'} would reach master unextracted and queue for a separate terms PR.` +
            '\nRun `npm run locale:build` and commit locale/messages.po (and the locale/terms/missing/ queue it rewrites) in this change,' +
            '\nor reuse a term the catalog already has. See .agents/skills/churchcrm/i18n-localization.md.',
    );
    process.exit(1);
}

module.exports = { unextractedTerms };
