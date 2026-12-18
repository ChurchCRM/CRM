const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { classify, skipGroups, mergeQueueClassification } = require('../../scripts/ci/quick-changes');

test('app, spec and CI machinery changes run everything', () => {
    for (const file of [
        'src/api/routes/people.php',
        'cypress/e2e/ui/person-editor.spec.js',
        'webpack/people/map-view.js',
        'scripts/ci/docker-config.js',
        '.github/workflows/build-test-package.yml',
        '.github/workflows/test-root-suite.yml',
        '.github/actions/run-cypress-tests/action.yml',
        'composer.json',
        'src/locale/states/US.json',
    ]) {
        const result = classify([file]);
        assert.equal(result.class, 'full', file);
        assert.deepEqual(skipGroups(result), [], file);
    }
});

test('translation, docs and agent changes skip every test group', () => {
    const result = classify([
        'src/locale/i18n/de_DE.json',
        'locale/terms/messages/de.po',
        'locale/messages.po',
        'docs/user-guide/finances.md',
        '.agents/skills/churchcrm/ci-test-infrastructure.md',
        '.github/workflows/docs.yml',
    ]);
    assert.equal(result.class, 'none');
    assert.equal(result.runCypress, false);
    assert.equal(result.runIntegration, false);
    assert.equal(result.runSemgrep, false);
    assert.deepEqual(skipGroups(result), [
        'php-integration-mariadb',
        'test-api-root',
        'test-admin-ui-root',
        'test-staff-ui-root',
        'test-new-system',
    ]);
});

test('the locale catalog runs everything; the generated completeness file is a no-app change', () => {
    // The app reads locales.json at runtime (text direction, PDF font, calendar flags).
    const catalog = classify(['src/locale/locales.json']);
    assert.equal(catalog.class, 'full');
    assert.deepEqual(skipGroups(catalog), []);
    assert.equal(classify(['src/locale/locale-stats.json', 'docs/guide.md']).class, 'none');
});

test('a pull request that changes only the locale catalog starts quick CI', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    const pullRequestPaths = workflow.slice(workflow.indexOf('  pull_request:'), workflow.indexOf('  push:'));
    assert.match(pullRequestPaths, /'!src\/locale\/locale-stats\.json'/);
    assert.doesNotMatch(pullRequestPaths, /'!src\/locale\/locales\.json'/);
});

test('master, queue, priority, bypass and ordinary runs each take their own quick CI lane', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    const concurrency = workflow.slice(workflow.indexOf('concurrency:'), workflow.indexOf('\npermissions:'));
    // Master runs never wait behind pull request traffic.
    assert.match(concurrency, /github\.ref == 'refs\/heads\/master' && 'churchcrm-quick-ci-master'/);
    // Merge queue builds take their own lane, never the main lane: a queued
    // merge must not wait behind ordinary pull request runs.
    assert.match(concurrency, /github\.event_name == 'merge_group' && 'churchcrm-quick-ci-queue'/);
    // A ci-priority pull request skips the shared queue in its own lane.
    assert.match(concurrency, /contains\(github\.event\.pull_request\.labels\.\*\.name, 'ci-priority'\) && 'churchcrm-quick-ci-priority'/);
    // A ci-bypass pull request takes a group unique to its run, so it never waits.
    assert.match(concurrency, /contains\(github\.event\.pull_request\.labels\.\*\.name, 'ci-bypass'\) && format\('churchcrm-quick-ci-bypass-\{0\}', github\.run_id\)/);
    // A merge queue build bypasses when CI_BYPASS_PR names its lead PR (the
    // queue ref carries the lead PR number).
    assert.match(concurrency, /vars\.CI_BYPASS_PR != '' && contains\(github\.ref, format\('pr-\{0\}-', vars\.CI_BYPASS_PR\)\)/);
    // A manual dispatch bypasses when its bypass_lane input is set.
    assert.match(concurrency, /github\.event_name == 'workflow_dispatch' && inputs\.bypass_lane && format\('churchcrm-quick-ci-bypass-\{0\}', github\.run_id\)/);
    // Everything else shares the one main lane.
    assert.match(concurrency, /\|\| 'churchcrm-quick-ci' \}\}/);
    // Waiting runs stay pending and a started run is never cancelled.
    assert.match(concurrency, /cancel-in-progress: false/);
    assert.match(concurrency, /queue: max/);
});

test('master runs start at once: the quiet period is gone, the lane bypass stays', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    // Removed Dec 16, 2026: the sleep-600 quiet period in the changes job
    // and its skip_quiet_period dispatch input. A master head sat untested
    // for over 40 minutes behind that wait, so a push to master now starts
    // work immediately.
    assert.doesNotMatch(workflow, /skip_quiet_period/);
    assert.doesNotMatch(workflow, /Master quiet period/);
    assert.doesNotMatch(workflow, /sleep 600/);
    const dispatch = workflow.slice(workflow.indexOf('  workflow_dispatch:'), workflow.indexOf('  merge_group:'));
    // The lane bypass is a dispatch input (see the concurrency block).
    assert.match(dispatch, /bypass_lane:/);
    assert.match(dispatch, /type: boolean/);
    assert.match(dispatch, /default: false/);
});

test('merge queue builds trigger quick CI with no path filters', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    // Without this trigger a queued merge never reports its checks and the queue stalls.
    const mergeGroup = workflow.slice(workflow.indexOf('  merge_group:'), workflow.indexOf('\njobs:'));
    assert.match(mergeGroup, /^  merge_group:/m);
    assert.doesNotMatch(mergeGroup, /paths:/);
});

test('PHP test changes skip Cypress; integration runs only for integration tests', () => {
    const unit = classify(['tests/php/unit/Model/UserPasswordTest.php']);
    assert.equal(unit.class, 'php-tests');
    assert.equal(unit.runCypress, false);
    assert.equal(unit.runIntegration, false);
    assert.deepEqual(skipGroups(unit), [
        'php-integration-mariadb',
        'test-api-root',
        'test-admin-ui-root',
        'test-staff-ui-root',
        'test-new-system',
    ]);

    const integration = classify(['tests/php/integration/Service/DepositTest.php', 'locale/terms/a.po']);
    assert.equal(integration.class, 'php-tests');
    assert.equal(integration.runIntegration, true);
    assert.deepEqual(skipGroups(integration), [
        'test-api-root',
        'test-admin-ui-root',
        'test-staff-ui-root',
        'test-new-system',
    ]);
});

test('one app file in a test-only change runs full', () => {
    assert.equal(classify(['tests/php/unit/Model/UserPasswordTest.php', 'src/Include/Config.php']).class, 'full');
});

test('an unlistable change runs full', () => {
    assert.equal(classify(null).class, 'full');
    assert.equal(classify([]).class, 'full');
});

test('merge queue builds get the slim subset class', () => {
    const result = mergeQueueClassification();
    assert.equal(result.class, 'merge-queue');
    // The full Cypress groups skip (test-summary requires the two targeted
    // merge-queue jobs instead); the MariaDB integration group still runs;
    // Semgrep does not.
    assert.equal(result.runCypress, false);
    assert.equal(result.runIntegration, true);
    assert.equal(result.runSemgrep, false);
    assert.deepEqual(skipGroups(result), [
        'test-api-root',
        'test-admin-ui-root',
        'test-staff-ui-root',
        'test-new-system',
    ]);
});
