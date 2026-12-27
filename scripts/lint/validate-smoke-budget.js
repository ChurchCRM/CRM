#!/usr/bin/env node

/**
 * The smoke suite (cypress/e2e/smoke/) runs on every pull request whatever changed, so it has a
 * budget: at most MAX_TESTS tests. A persona spec's tests come from cypress/support/smoke-areas.js
 * (one per area it reaches, plus one refused area); any other smoke spec counts its it() calls.
 */

const fs = require('node:fs');
const path = require('node:path');
const { pathToFileURL } = require('node:url');

const MAX_TESTS = 150;

function countTests(specSources, { SMOKE_AREAS, WALLED_AREAS, PORTAL_PAGES }) {
    return specSources.reduce((total, source) => {
        const staff = source.match(/runStaffSmoke\("([^"]+)"\)/);
        if (staff) {
            const reached = SMOKE_AREAS.filter((row) => row.personas.includes(staff[1]));
            const walled = WALLED_AREAS.some((page) => !reached.some((row) => row.page === page));
            return total + reached.length + (walled ? 1 : 0);
        }
        if (/runPortalSmoke\(/.test(source)) {
            return total + PORTAL_PAGES.length + 1;
        }
        return total + (source.match(/\bit\(/g) || []).length;
    }, 0);
}

async function check(root = path.join(__dirname, '..', '..')) {
    process.removeAllListeners('warning');
    const areas = await import(pathToFileURL(path.join(root, 'cypress', 'support', 'smoke-areas.js')).href);
    const dir = path.join(root, 'cypress', 'e2e', 'smoke');
    const sources = fs
        .readdirSync(dir)
        .filter((name) => name.endsWith('.spec.js'))
        .map((name) => fs.readFileSync(path.join(dir, name), 'utf8'));
    return countTests(sources, areas);
}

if (require.main === module) {
    check(process.argv[2]).then((total) => {
        if (total > MAX_TESTS) {
            console.error(`✖ The smoke suite has ${total} tests; its budget is ${MAX_TESTS}. It runs on every pull request:`);
            console.error('  move a check into its area suite, or raise MAX_TESTS in scripts/lint/validate-smoke-budget.js with the reason.');
            process.exit(1);
        }
    }, (error) => {
        console.error(error);
        process.exit(1);
    });
}

module.exports = { check, countTests, MAX_TESTS };
