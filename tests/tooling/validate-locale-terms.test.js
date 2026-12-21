const assert = require('node:assert/strict');
const { test } = require('node:test');

const { unextractedTerms } = require('../../scripts/lint/validate-locale-terms');

const added = (entries) => new Map(entries);
const loc = (file, line) => [{ file, line }];

test('a term already in the catalog is not reported', () => {
    const missing = unextractedTerms(added([['Save Changes', loc('src/Foo.php', 12)]]), new Set(['Save Changes']));
    assert.deepEqual(missing, []);
});

test('a term missing from the catalog is reported with its locations', () => {
    const missing = unextractedTerms(
        added([
            ['Brand New Label', loc('src/Foo.php', 30)],
            ['Save Changes', loc('src/Bar.php', 4)],
        ]),
        new Set(['Save Changes']),
    );
    assert.deepEqual(missing, [{ term: 'Brand New Label', locations: [{ file: 'src/Foo.php', line: 30 }] }]);
});

test('a term the catalog holds as a plural form counts as extracted', () => {
    // catalogTerms() folds msgid and msgid_plural into one set; a plural-only
    // catalog entry must satisfy the check the same as a singular one.
    const missing = unextractedTerms(added([['%d group', loc('src/Foo.php', 8)]]), new Set(['%d groups', '%d group']));
    assert.deepEqual(missing, []);
});

test('no added terms means no failures', () => {
    assert.deepEqual(unextractedTerms(new Map(), new Set(['Save Changes'])), []);
});

test('reports are sorted by term', () => {
    const missing = unextractedTerms(
        added([
            ['Zebra', loc('src/Z.php', 1)],
            ['Apple', loc('src/A.php', 2)],
        ]),
        new Set(),
    );
    assert.deepEqual(
        missing.map((m) => m.term),
        ['Apple', 'Zebra'],
    );
});
