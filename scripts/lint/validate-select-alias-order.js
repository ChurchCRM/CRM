#!/usr/bin/env node

/**
 * Perpl matches the values of a select() query to their names by position: real columns first,
 * then every computed column in the order withColumn() / addAsColumn() added it. A select() list
 * in any other order, or one that leaves a computed column out, puts values under the wrong names
 * without an error. Reads one statement at a time, with column names written as literals.
 */

const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..', '..');
const SKIPPED_DIRS = new Set(['vendor', 'node_modules', 'Base', 'Map', 'locale', 'skin', 'cache']);

function findViolations(file, source) {
    const violations = [];
    for (const match of source.matchAll(/->select\(\s*\[([^\]]*)\]\s*\)/g)) {
        const selected = [...match[1].matchAll(/'([^']+)'|"([^"]+)"/g)].map((name) => name[1] ?? name[2]);
        const start = source.lastIndexOf(';', match.index) + 1;
        const end = source.indexOf(';', match.index);
        const statement = source.slice(start, end === -1 ? undefined : end);
        const computed = [
            ...statement.matchAll(/addAsColumn\(\s*['"](\w+)['"]|withColumn\([^;]*?,\s*['"](\w+)['"]\s*\)/g),
        ].map((name) => name[1] ?? name[2]);
        if (!computed.some((name) => selected.includes(name))) {
            continue;
        }
        const expected = [...selected.filter((name) => !computed.includes(name)), ...computed];
        if (expected.join() !== selected.join()) {
            const line = source.slice(0, match.index).split('\n').length;
            violations.push(`${file}:${line} select() must list [${expected.join(', ')}] in that order`);
        }
    }
    return violations;
}

function phpFiles(dir) {
    return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            return SKIPPED_DIRS.has(entry.name) ? [] : phpFiles(full);
        }
        return entry.name.endsWith('.php') ? [full] : [];
    });
}

if (require.main === module) {
    const violations = phpFiles(path.join(root, 'src')).flatMap((file) =>
        findViolations(path.relative(root, file).split(path.sep).join('/'), fs.readFileSync(file, 'utf8')),
    );
    if (violations.length > 0) {
        console.error(violations.join('\n'));
        process.exit(1);
    }
    console.log('Every select() lists its computed columns in the order they are added.');
}

module.exports = { findViolations };
