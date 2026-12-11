const assert = require('node:assert/strict');
const { test } = require('node:test');
const { classify, skipGroups } = require('../../scripts/ci/quick-changes');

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

test('generated locale data files are no-app changes', () => {
    assert.equal(classify(['src/locale/locales.json']).class, 'none');
    assert.equal(classify(['src/locale/locale-stats.json', 'docs/guide.md']).class, 'none');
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
