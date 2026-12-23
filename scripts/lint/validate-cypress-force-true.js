#!/usr/bin/env node

/**
 * Caps `{ force: true }` usage in Cypress tests and support helpers so new
 * actions do not bypass visibility/interactability checks (#14044).
 */

const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..', '..');
const MAX_FORCE_TRUE = 358;
const PATTERN = /\bforce\s*:\s*true\b/g;

function walk(dir) {
    const files = [];
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            files.push(...walk(full));
        } else if (/\.(js|ts)$/.test(entry.name)) {
            files.push(full);
        }
    }
    return files;
}

let count = 0;
for (const subdir of ['cypress/e2e', 'cypress/support']) {
    const dir = path.join(root, subdir);
    if (!fs.existsSync(dir)) continue;
    for (const file of walk(dir)) {
        const matches = fs.readFileSync(file, 'utf8').match(PATTERN);
        if (matches) {
            count += matches.length;
        }
    }
}

if (count > MAX_FORCE_TRUE) {
    console.error(`✖ Found ${count} occurrences of \`force: true\` in Cypress files (cap is ${MAX_FORCE_TRUE}).`);
    console.error('  Remove unnecessary `force: true` calls or add a brief comment explaining why a real user cannot interact normally.');
    process.exit(1);
}

console.log(`✓ Cypress \`force: true\` count is ${count} (cap: ${MAX_FORCE_TRUE}).`);
