const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/docs.yml'), 'utf8');
const [head, jobs] = workflow.split('\njobs:');
const publish = jobs.split('\n  specs-pr:')[1] ?? '';

test('the specs are not published on a push to master', () => {
    assert.doesNotMatch(head, /^ {2}push:/m);
    assert.match(head, /^ {2}workflow_dispatch:/m);
    assert.doesNotMatch(workflow, /git push origin master/);
});

test('the dispatch job opens a PR with least-privilege scopes', () => {
    assert.ok(publish, 'specs-pr job exists');
    assert.match(publish, /github\.event_name == 'workflow_dispatch'/);
    assert.match(publish, /peter-evans\/create-pull-request@/);
    assert.match(publish, /branch: docs\/openapi-specs/);
    assert.match(publish, /context=test-summary/);
    assert.match(publish, /contents: write/);
    assert.match(publish, /pull-requests: write/);
    assert.match(publish, /statuses: write/);
    assert.doesNotMatch(publish, /checks: write/);
    assert.doesNotMatch(publish, /git push/);
});

test('the workflow-level permissions stay read-only', () => {
    assert.doesNotMatch(head, /(contents|pull-requests): write/);
});
