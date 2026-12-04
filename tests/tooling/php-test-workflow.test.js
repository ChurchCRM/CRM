const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

test('pull request CI runs the database regressions', () => {
    const quick = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    const job = quick.split('\n  build:')[1].split('\n  test-api-root:')[0];
    assert.match(job, /npm run test:php:integration[\s\S]*npm run package/);
});

test('full CI runs the database regressions on MariaDB', () => {
    const full = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-full.yml'), 'utf8');
    const job = full.split('\n  php-integration-mariadb:')[1].split('\n  build:')[0];
    assert.match(job, /image: mariadb:/);
    assert.match(job, /npm run test:php:integration/);
});
