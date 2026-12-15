const { describe, it } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const { literalsInLine } = require('../../locale/scripts/lib/locale-terms-guard');

const source = fs.readFileSync(path.join(__dirname, '../../src/admin/routes/api/import.php'), 'utf8');

function block(opening, closing) {
    const start = source.indexOf(opening);
    assert.notEqual(start, -1, `import.php has no ${opening}`);
    return source.slice(start, source.indexOf(closing, start)).split('\n');
}

const keyOf = (line) => line.match(/^\s*'(\w+)'\s*=>/)?.[1];

describe('people import field labels', () => {
    const labelLines = block('function csvCoreFieldLabels(): array', '\n}').filter(keyOf);
    const aliasKeys = block('const CSV_FIELD_ALIASES = [', '\n];').map(keyOf).filter(Boolean);

    it('gives every importable field a label', () => {
        assert.deepEqual(labelLines.map(keyOf), aliasKeys);
    });

    it('writes each label as a literal the translation extraction finds', () => {
        for (const line of labelLines) {
            assert.equal(literalsInLine(line).length, 1, `no translatable literal in: ${line.trim()}`);
        }
        assert.ok(labelLines.some((line) => literalsInLine(line)[0] === 'Second Address 1'));
    });
});
