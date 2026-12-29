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

test('the release check upgrades a populated stack from the previous release image', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/docker-release-check.yml'), 'utf8');
    const job = workflow.split('\n  upgrade:')[1]?.split('\n  compose:')[0];
    assert.ok(job, 'the workflow has an upgrade job');
    assert.match(job, /gh release list --repo ChurchCRM\/CRM --exclude-drafts --exclude-pre-releases --limit 2/);
    assert.ok(job.indexOf('-t churchcrm-check:upgrade build-context') < job.indexOf('test-upgrade.js'));
    assert.match(job, /node tests\/docker\/test-upgrade\.js "churchcrm\/crm:\$OLD_TAG-php8-apache" churchcrm-check:upgrade$/m);
    assert.match(job, /run: node tests\/docker\/test-production-compose\.js churchcrm-check:upgrade 18080 --serves-app$/m);
    assert.match(job, /run: node tests\/docker\/test-lifecycle\.js churchcrm-check:upgrade$/m);
});

test('a change to a dev, test or CI compose file runs the compose check, not the image builds', () => {
    const images = fs.readFileSync(path.join(__dirname, '../../.github/workflows/docker-release-check.yml'), 'utf8');
    const compose = fs.readFileSync(path.join(__dirname, '../../.github/workflows/docker-compose-check.yml'), 'utf8');
    assert.match(images, /- '!docker\/docker-compose\*\.yaml'/);
    assert.doesNotMatch(images, /\n  compose:\n/);
    assert.match(compose, /- 'docker\/docker-compose\*\.yaml'/);
    assert.match(compose, /- 'docker\/production\/\*\*'/);
    assert.match(compose, /run: node --test tests\/docker\/test-compose-security\.test\.js/);
});

test('the production image is built from the latest release, checked against its recorded digest', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/docker-release-check.yml'), 'utf8');
    const job = workflow.split('\n  production:')[1].split('\n  upgrade:')[0];
    assert.doesNotMatch(job, /gh release download \d/);
    assert.match(job, /tag=\$\(gh release view --repo ChurchCRM\/CRM --json tagName --jq \.tagName\)/);
    assert.match(job, /sha256sum --check/);
});
