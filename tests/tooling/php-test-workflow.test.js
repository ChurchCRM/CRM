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
    assert.match(job, /start-service-database\.js --image mariadb:/);
    assert.match(job, /npm run test:php:integration/);
});

test('database regressions publish a fixed port instead of a service container', () => {
    const quick = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    const full = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-full.yml'), 'utf8');
    const quickBuild = quick.split('\n  build:')[1].split('\n  php-integration-mariadb:')[0];
    const quickMaria = quick.split('\n  php-integration-mariadb:')[1].split('\n  test-api-root:')[0];
    const fullMaria = full.split('\n  php-integration-mariadb:')[1].split('\n  build:')[0];
    for (const job of [quickBuild, quickMaria, fullMaria]) {
        assert.equal(job.includes('\n    services:'), false, job.slice(0, 80));
        assert.equal(job.includes('job.services'), false);
        assert.match(job, /start-service-database\.js --image /);
        assert.match(job, /port=3306/);
        assert.match(job, /if: always\(\)\n\s+run: node scripts\/ci\/start-service-database\.js --stop/, 'stop the database when an earlier step fails');
    }
    assert.match(quickBuild, /--image mysql:8\.4/);
    assert.match(quickMaria, /--image mariadb:11\.8/);
    assert.match(fullMaria, /--image mariadb:10\.11/);
});
