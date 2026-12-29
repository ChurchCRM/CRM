const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

test('terms guard diffs against the merge commit base parent', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/locale-terms-guard.yml'), 'utf8');
    assert.match(workflow, /fetch-depth: 2/);
    assert.match(workflow, /locale-terms-guard\.js --base HEAD\^1 /);
    assert.doesNotMatch(workflow, /pull_request\.base\.sha/);
});
