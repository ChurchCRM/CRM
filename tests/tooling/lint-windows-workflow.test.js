const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const root = path.join(__dirname, '../..');
const workflow = fs.readFileSync(path.join(root, '.github/workflows/lint-windows.yml'), 'utf8');
const runner = fs.readFileSync(path.join(root, 'scripts/lint/lint.js'), 'utf8');

test('the Windows job runs the node-only lint checks on a Windows runner', () => {
    assert.match(workflow, /^ {4}runs-on: windows-latest$/m);
    assert.match(workflow, /^ {8}run: node scripts\/lint\/lint\.js --node-only$/m);
});

test('only pull requests that touch the lint runner, the tooling tests or what they cover start it', () => {
    const trigger = workflow.slice(workflow.indexOf('\non:'), workflow.indexOf('\nconcurrency:'));
    const paths = [...trigger.matchAll(/^ {6}- '(.+)'$/gm)].map((match) => match[1]);

    assert.match(trigger, /^ {2}pull_request:$/m);
    assert.doesNotMatch(trigger, /^ {2}push:$/m);
    assert.deepEqual(paths, [
        'scripts/**', 'tests/tooling/**', 'tests/docker/**', 'docker/**', '.githooks/**', 'locale/scripts/**',
        '.github/workflows/**', '.github/actions/**', 'package.json',
    ]);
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
