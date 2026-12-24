const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

test('the master publish job opens a PR for the specs and never pushes to master', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/docs.yml'), 'utf8');
    const job = workflow.split('\n  publish:')[1];
    assert.doesNotMatch(job, /git push/);
    assert.match(job, /peter-evans\/create-pull-request@/);
    assert.match(job, /pull-requests: write/);
    assert.match(job, /context=test-summary/);
});
