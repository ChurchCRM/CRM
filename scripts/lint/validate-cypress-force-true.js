#!/usr/bin/env node

/**
 * Caps `{ force: true }` usage in Cypress tests and support helpers so new
 * actions do not bypass visibility/interactability checks (#14044, #14155).
 *
 * Counts actual `force: true` option properties (including quoted `'force'`
 * and `"force"` keys) while ignoring comments and plain string literals.
 */

const fs = require('fs');
const path = require('path');

const defaultRoot = path.join(__dirname, '..', '..');
const MAX_FORCE_TRUE = 341;
const IDENT_CHAR = /[A-Za-z0-9_$]/;

function isWordBoundary(source, index) {
    return index < 0 || index >= source.length || !IDENT_CHAR.test(source[index]);
}

function skipWhitespaceAndComments(source, start) {
    let i = start;
    while (i < source.length) {
        const ch = source[i];
        const next = source[i + 1];
        if (/\s/.test(ch)) {
            i++;
        } else if (ch === '/' && next === '/') {
            i += 2;
            while (i < source.length && source[i] !== '\n') i++;
        } else if (ch === '/' && next === '*') {
            i += 2;
            while (i < source.length && !(source[i] === '*' && source[i + 1] === '/')) i++;
            i += 2;
        } else {
            break;
        }
    }
    return i;
}

function matchesColonTrue(source, afterKeyIndex) {
    const colonIdx = skipWhitespaceAndComments(source, afterKeyIndex);
    if (source[colonIdx] !== ':') return false;
    const valIdx = skipWhitespaceAndComments(source, colonIdx + 1);
    return source.startsWith('true', valIdx) && isWordBoundary(source, valIdx + 4);
}

function countForceTrueOptions(source) {
    let count = 0;
    let i = 0;
    const len = source.length;

    while (i < len) {
        const ch = source[i];
        const next = source[i + 1];

        // Skip line comments
        if (ch === '/' && next === '/') {
            i += 2;
            while (i < len && source[i] !== '\n') i++;
            continue;
        }

        // Skip block comments
        if (ch === '/' && next === '*') {
            i += 2;
            while (i < len && !(source[i] === '*' && source[i + 1] === '/')) i++;
            i += 2;
            continue;
        }

        // String literals: ignore content unless it is a quoted property key 'force' / "force"
        if (ch === "'" || ch === '"') {
            const quote = ch;
            let value = '';
            i++;
            while (i < len && source[i] !== quote) {
                if (source[i] === '\\' && i + 1 < len) {
                    value += source[i + 1];
                    i += 2;
                    continue;
                }
                value += source[i];
                i++;
            }
            i++; // consume closing quote
            if (value === 'force' && matchesColonTrue(source, i)) {
                count++;
            }
            continue;
        }

        // Template literals: skip content so strings containing `force: true` are ignored
        if (ch === '`') {
            i++;
            while (i < len && source[i] !== '`') {
                if (source[i] === '\\' && i + 1 < len) {
                    i += 2;
                    continue;
                }
                i++;
            }
            i++; // consume closing backtick
            continue;
        }

        // Unquoted identifier `force` followed by `: true`
        if (ch === 'f' && source.startsWith('force', i) && isWordBoundary(source, i - 1) && isWordBoundary(source, i + 5)) {
            if (matchesColonTrue(source, i + 5)) {
                count++;
                i += 5;
                continue;
            }
        }

        i++;
    }

    return count;
}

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

function countInRoot(rootDir) {
    let count = 0;
    for (const subdir of ['cypress/e2e', 'cypress/support']) {
        const dir = path.join(rootDir, subdir);
        if (!fs.existsSync(dir)) continue;
        for (const file of walk(dir)) {
            count += countForceTrueOptions(fs.readFileSync(file, 'utf8'));
        }
    }
    return count;
}

function runCli(argv = process.argv.slice(2)) {
    let rootDir = defaultRoot;
    let maxAllowed = MAX_FORCE_TRUE;

    for (let i = 0; i < argv.length; i++) {
        if (argv[i] === '--root' && argv[i + 1]) {
            rootDir = path.resolve(argv[++i]);
        } else if (argv[i] === '--max' && argv[i + 1]) {
            maxAllowed = Number(argv[++i]);
        }
    }

    const count = countInRoot(rootDir);
    if (count > maxAllowed) {
        console.error(`✖ Found ${count} occurrences of \`force: true\` in Cypress files (cap is ${maxAllowed}).`);
        console.error('  Remove unnecessary `force: true` calls or add a brief comment explaining why a real user cannot interact normally.');
        return 1;
    }

    console.log(`✓ Cypress \`force: true\` count is ${count} (cap: ${maxAllowed}).`);
    if (count < maxAllowed) {
        console.log(`  Tip: lower MAX_FORCE_TRUE to ${count} in scripts/lint/validate-cypress-force-true.js so cleanup cannot rebound.`);
    }
    return 0;
}

if (require.main === module) {
    process.exit(runCli());
}

module.exports = {
    MAX_FORCE_TRUE,
    countForceTrueOptions,
    countInRoot,
    runCli,
};
