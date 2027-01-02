#!/usr/bin/env node

/**
 * Fails on a ChurchCRM class written fully qualified in code (`\ChurchCRM\Service\Foo::bar()`).
 * Import it with `use` and refer to it by its short name. Comments, docblocks and strings are
 * not code and are not flagged.
 */

const fs = require('fs');
const path = require('path');
const { stripNonCode } = require('./lib/php-code');

const root = path.join(__dirname, '..', '..');
const SCAN_ROOTS = ['src', 'tests'];
const SKIP_DIRS = new Set(['vendor', 'node_modules', '.git']);
const INLINE_REF = /(?<![\w\\])\\ChurchCRM\\/i;

function walk(dir, out) {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        if (entry.isDirectory()) {
            if (!SKIP_DIRS.has(entry.name)) walk(path.join(dir, entry.name), out);
        } else if (entry.isFile() && entry.name.endsWith('.php')) {
            out.push(path.join(dir, entry.name));
        }
    }
    return out;
}

function findInlineClassRefs(source) {
    const code = stripNonCode(source);
    const lines = source.split('\n');
    const hits = [];
    code.split('\n').forEach((line, index) => {
        const match = INLINE_REF.exec(line);
        if (match) {
            hits.push({ line: index + 1, text: lines[index].trim(), column: match.index });
        }
    });
    return hits;
}

if (require.main === module) {
    console.log('🔍 Inline ChurchCRM Class Reference Validation');
    console.log('==============================================\n');

    const files = SCAN_ROOTS.flatMap((dir) => {
        const abs = path.join(root, dir);
        return fs.existsSync(abs) ? walk(abs, []) : [];
    });
    const failures = [];
    for (const file of files) {
        for (const hit of findInlineClassRefs(fs.readFileSync(file, 'utf8'))) {
            failures.push({ file: path.relative(root, file), ...hit });
        }
    }

    if (failures.length > 0) {
        console.error(`❌ Found ${failures.length} fully qualified ChurchCRM class reference(s) in code:\n`);
        for (const { file, line, text } of failures) {
            console.error(`  ${file}:${line}`);
            console.error(`    ${text}\n`);
        }
        console.error('Add a `use ChurchCRM\\...;` import and refer to the class by its short name.');
        process.exit(1);
    }

    console.log(`✨ No inline ChurchCRM class references in ${files.length} PHP file(s).`);
}

module.exports = { findInlineClassRefs };
