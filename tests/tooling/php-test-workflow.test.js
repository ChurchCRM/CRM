const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const pipeline = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
const build = pipeline.split('\n  build:')[1].split('\n  php-integration:')[0];
const integration = pipeline.split('\n  php-integration:')[1].split('\n  cypress:')[0];

test('every tier runs the database regressions before packaging', () => {
    assert.match(build, /npm run test:php:integration[\s\S]*npm run package/);
});

test('PHP jobs upload isolated app logs on failure', () => {
    for (const job of [build, integration]) {
        assert.match(job, /name: Upload PHP application logs\n\s+if: failure\(\)[\s\S]*?path: temp\/php-tests\/logs\//);
    }
});

test('database regressions publish a fixed port instead of a service container', () => {
    for (const job of [build, integration]) {
        assert.equal(job.includes('\n    services:'), false, job.slice(0, 80));
        assert.equal(job.includes('job.services'), false);
        assert.match(job, /start-service-database\.js --image /);
        assert.match(job, /port=3306/);
        assert.match(job, /if: always\(\)\n\s+run: node scripts\/ci\/start-service-database\.js --stop/, 'stop the database when an earlier step fails');
    }
    assert.match(build, /--image mariadb:10\.11/);
    // One runner tests both engines: MySQL first, then MariaDB 11.8 even when MySQL failed,
    // each with its own JUnit file.
    assert.match(integration, /--image mysql:8\.4[\s\S]*integration-mysql-8\.4\.xml[\s\S]*if: \$\{\{ !cancelled\(\) \}\}\n\s+run: node scripts\/ci\/start-service-database\.js --image mariadb:11\.8[\s\S]*integration-mariadb-11\.8\.xml/);
});

test('PHP 8.6 runs in full CI only', () => {
    const dir = path.join(__dirname, '../../.github/workflows');
    const full = fs.readFileSync(path.join(dir, 'test-full-only.yml'), 'utf8');
    const job = full.split('\n  php-8-6:')[1].split('\n  test-new-system:')[0];
    assert.match(job, /php-version: '8\.6'/);
    assert.match(job, /continue-on-error: true/);
    assert.match(job, /npm run test:php\n/);
    assert.match(job, /npm run test:php:integration/);
    for (const name of ['build-test-package.yml', 'test-cypress.yml']) {
        assert.equal(/8\.6/.test(fs.readFileSync(path.join(dir, name), 'utf8')), false, name);
    }
});
