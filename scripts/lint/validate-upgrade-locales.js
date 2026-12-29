#!/usr/bin/env node

/**
 * The 7.8.3 upgrade copies a self-service account's language to the person
 * only when it is a language ChurchCRM ships. That list is written out in the
 * SQL. The script shipped with 7.8.3 and is frozen (see
 * validate-upgrade-script-version.js): installs that ran it never run it
 * again, and no account from before a locale existed can hold that locale, so
 * the list is never edited again. A locale added after the freeze is recorded
 * in POST_FREEZE_LOCALES below instead of in the SQL. This check guards what
 * can still go wrong: a duplicate in the list, or a code the list names that
 * src/locale/locales.json no longer ships.
 *
 *   node scripts/lint/validate-upgrade-locales.js
 */

// Locales added after the 7.8.3 upgrade script froze. They are not in the
// script's language list, by design: no install running that step can hold
// one. Add a new locale's code here when it is added to locales.json.
const POST_FREEZE_LOCALES = ['fr_CA'];

const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.join(__dirname, '..', '..');
const UPGRADE_SQL = 'src/mysql/upgrade/7.8.3-member-sign-in.sql';
const LOCALES_JSON = 'src/locale/locales.json';

/** The quoted codes in the `IN (...)` list that follows the ui.locale join. */
function upgradeLocaleCodes(sql) {
    const block = sql.match(/`setting_name` = 'ui\.locale'[\s\S]*?\bIN \(([^)]*)\)/);
    if (!block) {
        return null;
    }
    return [...block[1].matchAll(/'([^']*)'/g)].map((match) => match[1]);
}

function shippedLocaleCodes(locales) {
    return Object.values(locales).map((entry) => entry.locale);
}

/** @returns {string[]} one line per problem; empty when the lists agree */
function compare(upgradeCodes, shippedCodes, postFreezeCodes = POST_FREEZE_LOCALES) {
    if (upgradeCodes === null) {
        return [`${UPGRADE_SQL}: the ui.locale language list was not found`];
    }
    const problems = [];
    const seen = new Set();
    for (const code of upgradeCodes) {
        if (seen.has(code)) {
            problems.push(`${UPGRADE_SQL}: '${code}' is listed twice`);
        }
        seen.add(code);
    }
    const postFreeze = new Set(postFreezeCodes);
    const shipped = new Set(shippedCodes);
    for (const code of shipped) {
        if (!seen.has(code) && !postFreeze.has(code)) {
            problems.push(
                `${UPGRADE_SQL}: '${code}' is in ${LOCALES_JSON} but missing from the language list. ` +
                    `The script is frozen: if '${code}' was added after 7.8.3 shipped, record it in POST_FREEZE_LOCALES in scripts/lint/validate-upgrade-locales.js instead of editing the SQL.`,
            );
        }
    }
    for (const code of seen) {
        if (!shipped.has(code)) {
            problems.push(`${UPGRADE_SQL}: '${code}' is in the language list but not in ${LOCALES_JSON}`);
        }
    }
    return problems;
}

function main() {
    const sql = fs.readFileSync(path.join(ROOT, UPGRADE_SQL), 'utf8');
    const locales = JSON.parse(fs.readFileSync(path.join(ROOT, LOCALES_JSON), 'utf8'));
    const problems = compare(upgradeLocaleCodes(sql), shippedLocaleCodes(locales));
    if (problems.length > 0) {
        console.error(problems.join('\n'));
        process.exit(1);
    }
    console.log(`${UPGRADE_SQL}: the language list matches ${LOCALES_JSON} (post-freeze locales exempt)`);
}

if (require.main === module) {
    main();
}

module.exports = { compare, shippedLocaleCodes, upgradeLocaleCodes, POST_FREEZE_LOCALES };
