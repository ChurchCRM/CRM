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
    const quickBuild = quick.split('\n  build:')[1].split('\n  php-integration:')[0];
    const quickIntegration = quick.split('\n  php-integration:')[1].split('\n  cypress:')[0];
    const fullMaria = full.split('\n  php-integration-mariadb:')[1].split('\n  php-integration-mariadb-11-8:')[0];
    const fullMaria118 = full.split('\n  php-integration-mariadb-11-8:')[1].split('\n  build:')[0];
    for (const job of [quickBuild, quickIntegration, fullMaria, fullMaria118]) {
        assert.equal(job.includes('\n    services:'), false, job.slice(0, 80));
        assert.equal(job.includes('job.services'), false);
        assert.match(job, /start-service-database\.js --image /);
        assert.match(job, /port=3306/);
        assert.match(job, /if: always\(\)\n\s+run: node scripts\/ci\/start-service-database\.js --stop/, 'stop the database when an earlier step fails');
    }
    assert.match(quickBuild, /--image mariadb:10\.11/);
    // One runner tests both engines: MySQL first, then MariaDB 11.8 even when MySQL failed,
    // each with its own JUnit file.
    assert.match(quickIntegration, /--image mysql:8\.4[\s\S]*integration-mysql-8\.4\.xml[\s\S]*if: \$\{\{ !cancelled\(\) \}\}\n\s+run: node scripts\/ci\/start-service-database\.js --image mariadb:11\.8[\s\S]*integration-mariadb-11\.8\.xml/);
    assert.match(fullMaria, /--image mariadb:10\.11/);
    assert.match(fullMaria118, /--image mariadb:11\.8/);
});
