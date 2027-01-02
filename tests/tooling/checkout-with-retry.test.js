const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const YAML = require('yaml');

const repoRoot = path.join(__dirname, '../..');
const action = fs.readFileSync(path.join(repoRoot, '.github/actions/checkout-with-retry/action.yml'), 'utf8');

const expectedCallSites = [
    { file: '.github/workflows/build-test-package.yml', expectedCount: 8 },
];

test('the build workflow references the checkout retry action with $/', () => {
    const workflowsDir = path.join(repoRoot, '.github/workflows');
    const workflowFiles = fs.readdirSync(workflowsDir).filter((name) => name.endsWith('.yml') || name.endsWith('.yaml')).sort();

    let total = 0;
    const found = [];
    for (const name of workflowFiles) {
        const content = fs.readFileSync(path.join(workflowsDir, name), 'utf8');
        const matches = [...content.matchAll(/^\s*uses:\s*(.+checkout-with-retry.*)$/gm)];
        if (matches.length > 0) {
            found.push({ file: `.github/workflows/${name}`, expectedCount: matches.length });
            for (const match of matches) {
                assert.equal(match[1].trim(), '$/.github/actions/checkout-with-retry', `${name} must use $/.github/actions/checkout-with-retry`);
            }
            total += matches.length;
        }
    }

    assert.equal(total, 8, 'expected exactly eight checkout-with-retry workflow call sites');
    assert.deepEqual(found, expectedCallSites);
});

test('Cypress jobs check out the workspace with one retry before loading its local actions', () => {
    const workflow = YAML.parse(fs.readFileSync(path.join(repoRoot, '.github/workflows/test-cypress.yml'), 'utf8'));

    for (const [name, job] of Object.entries(workflow.jobs)) {
        const [checkout, wait, retry] = job.steps;
        assert.match(checkout.uses, /^actions\/checkout@[0-9a-f]{40}$/, name);
        assert.equal(checkout['continue-on-error'], true, name);
        assert.match(wait.run, /^sleep \d+$/, name);
        assert.equal(retry.uses, checkout.uses, name);
        assert.equal(retry['continue-on-error'], undefined, name);
        for (const step of [wait, retry]) {
            assert.equal(step.if, `\${{ steps.${checkout.id}.outcome == 'failure' }}`, name);
        }
        for (const step of job.steps) {
            assert.doesNotMatch(step.uses ?? '', /^(?:\$\/|ChurchCRM\/CRM\/)/i, name);
        }
    }
});

test('retries checkout with the same pinned SHA, 20s/40s backoff, and terminal failure propagation', () => {
    // Split composite action into step blocks starting with "- name:"
    const stepsSection = action.slice(action.indexOf('steps:'));
    const steps = stepsSection.split(/\n(?= {4}- name: )/).slice(1);
    assert.equal(steps.length, 5, 'expected 3 checkout attempts and 2 backoff waits');

    const [attempt1, wait2, attempt2, wait3, attempt3] = steps;

    // All three checkout steps pin the exact same full 40-char commit SHA.
    const checkoutShas = [attempt1, attempt2, attempt3].map((step) => {
        const match = step.match(/^\s*uses:\s*actions\/checkout@([0-9a-f]{40})\b/m);
        assert.ok(match, `expected full pinned SHA for actions/checkout in step:\n${step}`);
        return match[1];
    });
    assert.equal(new Set(checkoutShas).size, 1, 'all three checkout attempts must pin the same SHA');

    // Attempt 1 allows failure; attempts 2 and 3 run only after prior failures.
    assert.match(attempt1, /^\s*id:\s*attempt-1\s*$/m);
    assert.match(attempt1, /^\s*continue-on-error:\s*true\s*$/m);

    assert.match(wait2, /^\s*if:\s*\$\{\{\s*steps\.attempt-1\.outcome == 'failure'\s*\}\}\s*$/m);
    assert.match(wait2, /^\s*run:\s*sleep 20\s*$/m);

    assert.match(attempt2, /^\s*id:\s*attempt-2\s*$/m);
    assert.match(attempt2, /^\s*if:\s*\$\{\{\s*steps\.attempt-1\.outcome == 'failure'\s*\}\}\s*$/m);
    assert.match(attempt2, /^\s*continue-on-error:\s*true\s*$/m);

    assert.match(
        wait3,
        /^\s*if:\s*\$\{\{\s*steps\.attempt-1\.outcome == 'failure' && steps\.attempt-2\.outcome == 'failure'\s*\}\}\s*$/m
    );
    assert.match(wait3, /^\s*run:\s*sleep 40\s*$/m);

    assert.match(
        attempt3,
        /^\s*if:\s*\$\{\{\s*steps\.attempt-1\.outcome == 'failure' && steps\.attempt-2\.outcome == 'failure'\s*\}\}\s*$/m
    );
    assert.doesNotMatch(attempt3, /^\s*continue-on-error:/m, 'final attempt must propagate failure');
});
