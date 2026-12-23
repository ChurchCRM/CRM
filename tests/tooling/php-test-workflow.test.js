const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

test('pull request CI runs the database regressions', () => {
    const quick = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    const job = quick.split('\n  build:')[1].split('\n  cypress:')[0];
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
    const quickBuild = quick.split('\n  build:')[1].split('\n  php-integration-mysql:')[0];
    const quickMysql = quick.split('\n  php-integration-mysql:')[1].split('\n  php-integration-mariadb-11-8:')[0];
    const quickMaria118 = quick.split('\n  php-integration-mariadb-11-8:')[1].split('\n  cypress:')[0];
    const fullMaria = full.split('\n  php-integration-mariadb:')[1].split('\n  php-integration-mariadb-11-8:')[0];
    const fullMaria118 = full.split('\n  php-integration-mariadb-11-8:')[1].split('\n  build:')[0];
    for (const job of [quickBuild, quickMysql, quickMaria118, fullMaria, fullMaria118]) {
        assert.equal(job.includes('\n    services:'), false, job.slice(0, 80));
        assert.equal(job.includes('job.services'), false);
        assert.match(job, /start-service-database\.js --image /);
        assert.match(job, /port=3306/);
        assert.match(job, /if: always\(\)\n\s+run: node scripts\/ci\/start-service-database\.js --stop/, 'stop the database when an earlier step fails');
    }
    assert.match(quickBuild, /--image mariadb:10\.11/);
    assert.match(quickMysql, /--image mysql:8\.4/);
    assert.match(quickMaria118, /--image mariadb:11\.8/);
    assert.match(fullMaria, /--image mariadb:10\.11/);
    assert.match(fullMaria118, /--image mariadb:11\.8/);
});

test('PHP 8.6 runs in full CI only', () => {
    const dir = path.join(__dirname, '../../.github/workflows');
    const full = fs.readFileSync(path.join(dir, 'build-test-full.yml'), 'utf8');
    const job = full.split('\n  php-8-6:')[1].split('\n  build:')[0];
    assert.match(job, /php-version: '8\.6'/);
    assert.match(job, /continue-on-error: true/);
    assert.match(job, /npm run test:php\n/);
    assert.match(job, /npm run test:php:integration/);
    assert.equal(/needs\.php-8-6\.result/.test(full), false, 'full-summary does not gate on 8.6');
    for (const name of ['build-test-package.yml', 'quick-cypress.yml']) {
        assert.equal(/8\.6/.test(fs.readFileSync(path.join(dir, name), 'utf8')), false, name);
    }
});
