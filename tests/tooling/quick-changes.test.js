const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { classify, skipGroups, cypressLane } = require('../../scripts/ci/quick-changes');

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
        'build',
        'php-integration-mysql',
        'php-integration-mariadb-11-8',
        'cypress',
    ]);
});

test('the locale catalog runs everything; the generated completeness file is a no-app change', () => {
    // The app reads locales.json at runtime (text direction, PDF font, calendar flags).
    const catalog = classify(['src/locale/locales.json']);
    assert.equal(catalog.class, 'full');
    assert.deepEqual(skipGroups(catalog), []);
    assert.equal(classify(['src/locale/locale-stats.json', 'docs/guide.md']).class, 'none');
});

test('every pull request starts quick CI, so test-summary always reports', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    const pullRequest = workflow.slice(workflow.indexOf('  pull_request:'), workflow.indexOf('  push:'));
    assert.doesNotMatch(pullRequest, /paths:/);
    assert.match(pullRequest, /ready_for_review/);
});

test('a new pull request head cancels the old run; master never cancels a started run', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    const concurrency = workflow.slice(workflow.indexOf('concurrency:'), workflow.indexOf('\npermissions:'));
    assert.match(concurrency, /format\('pr-\{0\}', github\.event\.pull_request\.number\)/);
    assert.match(concurrency, /cancel-in-progress: \$\{\{ github\.ref != 'refs\/heads\/master' \}\}/);
    assert.doesNotMatch(concurrency, /queue:/);
    assert.doesNotMatch(workflow, /merge_group|ci-priority|ci-bypass|bypass_lane|CI_BYPASS_PR/);
});

test('PHP test changes skip Cypress; integration runs only for integration tests', () => {
    const unit = classify(['tests/php/unit/Model/UserPasswordTest.php']);
    assert.equal(unit.class, 'php-tests');
    assert.equal(unit.runCypress, false);
    assert.equal(unit.runIntegration, false);
    assert.deepEqual(skipGroups(unit), [
        'php-integration-mysql',
        'php-integration-mariadb-11-8',
        'cypress',
    ]);

    const integration = classify(['tests/php/integration/Service/DepositTest.php', 'locale/terms/a.po']);
    assert.equal(integration.class, 'php-tests');
    assert.equal(integration.runIntegration, true);
    assert.deepEqual(skipGroups(integration), [
        'cypress',
    ]);
});

test('one app file in a test-only change runs full', () => {
    assert.equal(classify(['tests/php/unit/Model/UserPasswordTest.php', 'src/Include/Config.php']).class, 'full');
});

test('an unlistable change runs full', () => {
    assert.equal(classify(null).class, 'full');
    assert.equal(classify([]).class, 'full');
});

test('the build skips only when nothing changed inside the zip or the suites', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    const build = workflow.split('\n  build:\n')[1].split(/\n  \S/)[0];
    assert.match(build, /needs: changes/);
    assert.match(build, /if: \$\{\{ github\.event_name == 'push' \|\| needs\.changes\.outputs\.class != 'none' \}\}/);
    for (const files of [['README.md'], ['.agents/skills/churchcrm/git-workflow.md', 'CLAUDE.md'], ['.githooks/pre-push'], ['src/locale/i18n/de_DE.json', 'locale/messages.po', 'locale/terms/context.json']]) {
        assert.equal(classify(files).class, 'none', files.join());
    }
    assert.equal(classify(['README.md', 'src/Include/Header.php']).class, 'full');
    assert.equal(classify(['docs/x.md', 'tests/tooling/quick-changes.test.js']).class, 'php-tests');
});

test('the terms PR reports test-summary itself, since bot PRs start no workflows', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/locale-generate-terms.yml'), 'utf8');
    assert.match(workflow, /statuses: write/);
    assert.match(workflow, /id: terms_pr/);
    assert.match(workflow, /-f context=test-summary/);
});

test('runs alternate between the two Cypress lanes', () => {
    assert.deepEqual(['7', '8', '9'].map(cypressLane), [1, 0, 1]);
    assert.equal(cypressLane(undefined), 0);
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    assert.match(workflow, /lane: \$\{\{ steps\.classify\.outputs\.lane }}/);
});
