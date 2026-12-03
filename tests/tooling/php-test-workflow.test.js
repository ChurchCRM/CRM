const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

test('pull request CI runs the database regressions', () => {
    const quick = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    assert.match(quick.split('\n  lint:')[1].split('\n  build:')[0], /npm run test:php:integration/);
});
