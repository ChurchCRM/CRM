const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

test('the Apache image check runs the production stack across container replacement', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/docker-release-check.yml'), 'utf8');
    const job = workflow.split('\n  production:')[1].split('\n  compose:')[0];
    const step = job.split('- name: Test the production stack keeps setup closed across container replacement')[1]?.split('\n      - ')[0];
    assert.ok(step, 'production job runs the compose replacement test');
    assert.ok(job.indexOf('tags: churchcrm-check:${{ matrix.flavor }}') < job.indexOf('test-production-compose.js'));
    assert.match(step, /if: matrix\.flavor == 'apache'/);
    assert.match(step, /run: node tests\/docker\/test-production-compose\.js churchcrm-check:apache$/m);
});
