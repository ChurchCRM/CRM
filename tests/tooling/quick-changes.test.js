const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { test } = require('node:test');
const { classify, skipGroups, cypressLane, selectUiSpecs, unmappedUiFolders, loadAreaMap } = require('../../scripts/ci/quick-changes');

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
        'php-integration',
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
    assert.doesNotMatch(workflow, /ci-priority|ci-bypass|bypass_lane|CI_BYPASS_PR/);
});

test('PHP test changes skip Cypress; integration runs only for integration tests', () => {
    const unit = classify(['tests/php/unit/Model/UserPasswordTest.php']);
    assert.equal(unit.class, 'php-tests');
    assert.equal(unit.runCypress, false);
    assert.equal(unit.runIntegration, false);
    assert.deepEqual(skipGroups(unit), [
        'php-integration',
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

const count = (list) => (list ? list.split(',').length : 0);

test('a fundraiser or account change runs the security specs that guard it', () => {
    assert.match(selectUiSpecs(['src/fundraiser/routes/fundraiser.php']).staff, /ui\/security\/finance-page-guards\.spec\.js/);
    assert.match(selectUiSpecs(['src/finance/routes/deposits.php']).staff, /ui\/security\/finance-page-guards\.spec\.js/);
    assert.match(selectUiSpecs(['src/account/routes/2fa.php']).staff, /ui\/security\/2fa-per-user-required\.spec\.js/);
});

test('a finance-only pull request runs the finance UI specs', () => {
    const result = selectUiSpecs(['src/finance/routes/deposits.php', 'src/finance/views/deposit.php']);
    assert.equal(result.scope, 'areas');
    assert.deepEqual(result.areas, ['finance']);
    assert.ok(result.staff.split(',').every((spec) => spec.startsWith('cypress/e2e/ui/finance/') || spec === 'cypress/e2e/ui/security/finance-page-guards.spec.js'));
    assert.equal(result.admin, 'cypress/e2e/ui-admin/admin.finance-import.spec.js');
});

test('an admin-only pull request runs the admin UI specs of its area', () => {
    const finance = selectUiSpecs(['src/admin/routes/finance-import.php', 'src/admin/views/finance-import.php']);
    assert.equal(finance.scope, 'areas');
    assert.equal(finance.staff, '');
    assert.equal(finance.admin, 'cypress/e2e/ui-admin/admin.finance-import.spec.js');

    const settings = selectUiSpecs(['src/admin/views/settings.php']);
    assert.equal(settings.scope, 'areas');
    assert.equal(settings.staff, '');
    assert.ok(count(settings.admin) > 20);
    assert.ok(settings.admin.split(',').every((spec) => spec.startsWith('cypress/e2e/ui-admin/')));
});

test('shared or unmapped paths run the whole UI suite', () => {
    for (const file of [
        'src/ChurchCRM/model/ChurchCRM/Person.php',
        'src/ChurchCRM/Service/DepositService.php',
        'src/Include/Header.php',
        'src/skin/js/x.js',
        'webpack/common/notify.ts',
        'src/ChurchCRM/Slim/MvcAppFactory.php',
        'src/ChurchCRM/Authentication/AuthenticationManager.php',
        'src/session/routes/password-reset.php',
        '.github/workflows/quick-cypress.yml',
        'scripts/ci/quick-changes.js',
        'src/setup/routes/setup.php',
    ]) {
        assert.equal(selectUiSpecs([file]).scope, 'all', file);
    }
    assert.equal(selectUiSpecs(['src/finance/routes/deposits.php', 'src/Include/Header.php']).scope, 'all');
});

test('changed UI specs always run, with their area', () => {
    const result = selectUiSpecs(['cypress/e2e/ui/finance/finance.deposits.spec.js']);
    assert.equal(result.scope, 'areas');
    assert.ok(result.staff.split(',').includes('cypress/e2e/ui/finance/finance.deposits.spec.js'));
    const sweep = selectUiSpecs(['cypress/e2e/ui/dashboard.landing.spec.js']);
    assert.equal(sweep.scope, 'areas');
    assert.equal(sweep.staff, 'cypress/e2e/ui/dashboard.landing.spec.js');
    const removed = selectUiSpecs(['cypress/e2e/ui/new-folder/gone.spec.js']);
    assert.equal(removed.scope, 'all');
});

test('only API or smoke spec changes run no UI specs', () => {
    const result = selectUiSpecs(['cypress/e2e/api/private/admin/x.spec.js', 'cypress/e2e/smoke/office-staff.smoke.spec.js']);
    assert.equal(result.scope, 'none');
    assert.equal(result.staff, '');
    assert.equal(result.admin, '');
});

test('push, merge_group and dispatch runs keep the whole UI suite', () => {
    for (const event of ['push', 'merge_group', 'workflow_dispatch']) {
        const result = selectUiSpecs(['src/finance/routes/deposits.php'], { event });
        assert.equal(result.scope, 'all', String(event));
    }
    assert.equal(selectUiSpecs(null).scope, 'all');
});

test('every cypress/e2e/ui* folder is mapped, and a new folder fails the check', () => {
    assert.deepEqual(unmappedUiFolders(), []);
    const map = loadAreaMap();
    map.areas.finance.specs = map.areas.finance.specs.filter((spec) => !spec.startsWith('cypress/e2e/ui/finance'));
    assert.deepEqual(unmappedUiFolders(map), ['cypress/e2e/ui/finance']);
});

test('the merge queue triggers quick CI and test-summary requires the Cypress groups there', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    assert.match(workflow, /\n  merge_group:\n/);
    assert.ok(workflow.includes('staff_specs: ${{ needs.changes.outputs.staff_specs }}'));
});

test('plugin core files that render on every page keep the whole UI suite', () => {
    for (const file of ['src/ChurchCRM/Plugin/PluginManager.php', 'src/ChurchCRM/Plugin/Hook/HookManager.php', 'src/ChurchCRM/Plugin/Hooks.php']) {
        assert.equal(selectUiSpecs([file]).scope, 'all', file);
    }
    const plugin = selectUiSpecs(['src/plugins/core/example/plugin.php']);
    assert.equal(plugin.scope, 'areas');
    assert.deepEqual(plugin.areas, ['plugins']);
});

test('a UI group is skipped only when its selection is empty', () => {
    const groups = fs.readFileSync(path.join(__dirname, '../../.github/workflows/quick-cypress.yml'), 'utf8');
    for (const [id, input] of [['test-admin-ui-root', 'admin_specs'], ['test-staff-ui-root', 'staff_specs']]) {
        const job = groups.split(`\n  ${id}:\n`)[1].split(/\n  \S/)[0];
        const condition = job.match(/^    if: (.*)$/m);
        assert.ok(condition, `${id} has an if`);
        assert.equal(condition[1], `\${{ inputs.${input} != '' }}`, id);
    }
});

test('an empty shard skips Cypress; a nonempty shard or a failed check runs it', () => {
    const shared = fs.readFileSync(path.join(__dirname, '../../.github/workflows/test-root-suite.yml'), 'utf8');
    const check = shared.split('- name: Check this shard has specs\n')[1].split('\n    - name:')[0];
    assert.match(check, /id: shard/);
    assert.match(check, /if node scripts\/ci\/shard-specs\.js shard-empty; then\n\s+echo "empty=true"/);
    assert.match(check, /else\n\s+echo "empty=false"/);
    const run = shared.split(/\n    - name: Run Cypress [^\n]*\n/)[1].split('\n    - name:')[0];
    assert.match(run, /^      if: \$\{\{ steps\.shard\.outputs\.empty != 'true' \}\}\n/);
});

test('master runs hourly on a schedule, not per push', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    const push = workflow.slice(workflow.indexOf('  push:'), workflow.indexOf('    paths:'));
    assert.doesNotMatch(push, /- master/);
    assert.match(push, /- develop/);
    assert.match(push, /- 'release\/\*\*'/);
    const schedule = workflow.slice(workflow.indexOf('  schedule:'), workflow.indexOf('  workflow_dispatch:'));
    assert.match(schedule, /- cron: '\d+ \* \* \* \*'/);
    const changes = workflow.split('\n  changes:\n')[1].split(/\n  \S/)[0];
    assert.match(changes, /if: \$\{\{ github\.event_name == 'schedule' \}\}/);
    assert.match(changes, /WORKFLOW: build-test-package\.yml/);
    assert.match(changes, /node scripts\/ci\/full-suite-needed\.js/);
    assert.match(changes, /SCHEDULE_RUN: \$\{\{ steps\.gate\.outputs\.run \}\}/);
});

test('a scheduled run is full, or none when master already passed', () => {
    const script = path.join(__dirname, '../../scripts/ci/quick-changes.js');
    const run = (env) => {
        const out = path.join(os.tmpdir(), `quick-changes-${process.pid}-${Math.random()}`);
        execFileSync('node', [script], { env: { ...process.env, EVENT: 'schedule', GITHUB_OUTPUT: out, ...env } });
        const text = fs.readFileSync(out, 'utf8');
        fs.rmSync(out);
        return text;
    };
    assert.match(run({ SCHEDULE_RUN: 'true' }), /class=full/);
    const skipped = run({ SCHEDULE_RUN: 'false', SCHEDULE_REASON: 'abc already passed' });
    assert.match(skipped, /class=none/);
    assert.match(skipped, /skip_groups=build/);
});

test('every master-only condition still holds for scheduled runs', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    // The ref is refs/heads/master for a scheduled run, so ref-keyed conditions apply to it unchanged.
    assert.match(workflow, /github\.ref == 'refs\/heads\/master' && 'quick-cypress-master'/);
    assert.match(workflow, /if: \$\{\{ github\.ref == 'refs\/heads\/master' && needs\.cypress\.result == 'success'/);
    // push-gated build and integration jobs run for a schedule through the class (full) instead.
    assert.equal(workflow.match(/github\.event_name == 'push' \|\| needs\.changes\.outputs\.(class != 'none'|run_integration == 'true')/g).length, 2);
});

test('a checkout without the Cypress specs runs the whole UI suite, never none', () => {
    const { selectUiSpecs } = require('../../scripts/ci/quick-changes');
    const empty = fs.mkdtempSync(path.join(os.tmpdir(), 'no-specs-'));
    const selected = selectUiSpecs(['src/kiosk/index.php'], { root: empty });
    assert.equal(selected.scope, 'all');
    assert.match(selected.reason, /no Cypress specs/);
});
