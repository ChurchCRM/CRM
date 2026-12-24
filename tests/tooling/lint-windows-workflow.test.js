const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const root = path.join(__dirname, '../..');
const fullOnly = fs.readFileSync(path.join(root, '.github/workflows/test-full-only.yml'), 'utf8');
const workflow = fullOnly.slice(fullOnly.indexOf('\n  lint-windows:\n'), fullOnly.indexOf('\n  test-new-system:\n'));
const runner = fs.readFileSync(path.join(root, 'scripts/lint/lint.js'), 'utf8');

test('the Windows job runs the node-only lint checks on a Windows runner', () => {
    assert.match(workflow, /^ {4}name: Lint on Windows$/m);
    assert.match(workflow, /^ {4}runs-on: windows-latest$/m);
    assert.match(workflow, /^ {8}run: node scripts\/lint\/lint\.js --node-only$/m);
});

test('the Windows lint runs in the full tier only, with no workflow of its own', () => {
    assert.ok(!fs.existsSync(path.join(root, '.github/workflows/lint-windows.yml')));
    assert.doesNotMatch(workflow, /^ {4}if:/m);
});

test('every check --node-only leaves out is a check the lint runner has', () => {
    const list = /^const beyondNode = \[(.+)\];$/m.exec(runner);
    assert.ok(list, 'lint.js no longer declares beyondNode on one line');
    const names = [...list[1].matchAll(/'([^']+)'/g)].map((match) => match[1]);

    assert.deepEqual(names, ['composer lock', 'PHP regression tests']);
    for (const name of names) {
        // A renamed check would otherwise run on Windows again without anyone choosing that.
        assert.match(runner, new RegExp(`^ {4}'${name}': `, 'm'), `${name} is not a key of checks`);
    }
});
