const { test } = require('node:test');
const assert = require('node:assert/strict');
const { findInlineClassRefs } = require('../../scripts/lint/validate-inline-class-refs');

test('flags a fully qualified ChurchCRM class in code', () => {
    const hits = findInlineClassRefs('<?php\n$x = \\ChurchCRM\\Service\\RecurrenceDateGenerator::WEEKDAYS;\n');
    assert.equal(hits.length, 1);
    assert.equal(hits[0].line, 2);
});

test('flags new, instanceof, catch and ::class forms', () => {
    const source = [
        '<?php',
        '$a = new \\ChurchCRM\\Utils\\CsvExporter();',
        '$b = $a instanceof \\ChurchCRM\\Utils\\CsvExporter;',
        'try {} catch (\\ChurchCRM\\Exceptions\\PhotoSizeException $e) {}',
        '$c = \\ChurchCRM\\Utils\\CsvExporter::class;',
    ].join('\n');
    assert.deepEqual(findInlineClassRefs(source).map((h) => h.line), [2, 3, 4, 5]);
});

test('flags a fully qualified attribute and a lowercase namespace segment', () => {
    const source = '<?php\n#[\\ChurchCRM\\Attr]\nfunction f(): \\churchcrm\\dto\\SystemConfig {}\n';
    assert.deepEqual(findInlineClassRefs(source).map((h) => h.line), [2, 3]);
});

test('ignores use imports and names that merely contain a ChurchCRM segment', () => {
    const source = '<?php\nnamespace ChurchCRM\\Service;\nuse ChurchCRM\\model\\ChurchCRM\\User;\nuse ChurchCRM\\Utils\\CsvExporter;\n';
    assert.deepEqual(findInlineClassRefs(source), []);
});

test('ignores comments, docblocks and strings', () => {
    const source = [
        '<?php',
        '// \\ChurchCRM\\Service\\Foo in a line comment',
        '# \\ChurchCRM\\Service\\Foo in a hash comment',
        '/** @see \\ChurchCRM\\Service\\Foo */',
        "$s = '\\\\ChurchCRM\\\\Service\\\\Foo';",
        '$t = "\\ChurchCRM\\Service\\Foo";',
        '$h = <<<EOT',
        '\\ChurchCRM\\Service\\Foo',
        'EOT;',
    ].join('\n');
    assert.deepEqual(findInlineClassRefs(source), []);
});

test('ignores inline HTML outside PHP blocks but checks PHP blocks in a template', () => {
    const source = '<p>\\ChurchCRM\\Service\\Foo</p>\n<?php $x = \\ChurchCRM\\Service\\Foo::y(); ?>\n<p>\\ChurchCRM\\Service\\Foo</p>\n';
    assert.deepEqual(findInlineClassRefs(source).map((h) => h.line), [2]);
});
