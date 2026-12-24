#!/usr/bin/env node

/**
 * Caps `{ force: true }` usage in Cypress tests and support helpers so new
 * actions do not bypass visibility/interactability checks (#14044, #14155).
 *
 * Uses the repository's TypeScript parser to count actual `force: true`
 * object literal property assignments (including quoted `'force'` and
 * `"force"` keys) while ignoring comments, strings, regex literals,
 * template text, and ternary expressions.
 */

const fs = require('fs');
const path = require('path');
const ts = require('typescript');

const defaultRoot = path.join(__dirname, '..', '..');
const MAX_FORCE_TRUE = 350;

function isForcePropertyName(nameNode) {
    if (ts.isIdentifier(nameNode)) {
        return nameNode.text === 'force';
    }
    if (ts.isStringLiteral(nameNode) || ts.isNoSubstitutionTemplateLiteral(nameNode)) {
        return nameNode.text === 'force';
    }
    return false;
}

function countForceTrueOptions(source, filePath = 'file.ts') {
    const ext = path.extname(filePath).toLowerCase();
    const scriptKind = ext === '.ts' || ext === '.mts' || ext === '.cts' ? ts.ScriptKind.TS : ts.ScriptKind.JS;
    const sourceFile = ts.createSourceFile(filePath, source, ts.ScriptTarget.Latest, true, scriptKind);
    let count = 0;

    function visit(node) {
        if (
            ts.isPropertyAssignment(node) &&
            isForcePropertyName(node.name) &&
            node.initializer.kind === ts.SyntaxKind.TrueKeyword
        ) {
            count++;
        }
        ts.forEachChild(node, visit);
    }

    visit(sourceFile);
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
            count += countForceTrueOptions(fs.readFileSync(file, 'utf8'), file);
        }
    }
    return count;
}

function runCli(argv = process.argv.slice(2)) {
    let rootDir = defaultRoot;
    let maxAllowed = MAX_FORCE_TRUE;

    for (let i = 0; i < argv.length; i++) {
        if (argv[i] === '--root' && i + 1 < argv.length) {
            rootDir = path.resolve(argv[++i]);
        } else if (argv[i] === '--root') {
            console.error('✖ Missing value for --root: expected a directory path.');
            return 1;
        } else if (argv[i] === '--max' && i + 1 < argv.length) {
            const rawMax = argv[++i];
            if (!/^\d+$/.test(rawMax)) {
                console.error(`✖ Invalid --max value "${rawMax}": expected a non-negative integer.`);
                return 1;
            }
            maxAllowed = Number(rawMax);
        } else if (argv[i] === '--max') {
            console.error('✖ Missing value for --max: expected a non-negative integer.');
            return 1;
        }
    }

    if (!fs.existsSync(rootDir) || !fs.statSync(rootDir).isDirectory()) {
        console.error(`✖ Invalid --root directory "${rootDir}": path does not exist or is not a directory.`);
        return 1;
    }

    if (!Number.isInteger(maxAllowed) || maxAllowed < 0) {
        console.error(`✖ Invalid cap "${maxAllowed}": expected a non-negative integer.`);
        return 1;
    }

    const scanDirs = ['cypress/e2e', 'cypress/support'].map((subdir) => path.join(rootDir, subdir));
    if (!scanDirs.every((dir) => fs.existsSync(dir) && fs.statSync(dir).isDirectory())) {
        console.error(`✖ Invalid --root directory "${rootDir}": expected both cypress/e2e and cypress/support.`);
        return 1;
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
