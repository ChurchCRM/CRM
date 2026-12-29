const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { test } = require('node:test');
const { classify, runCodeql, skipGroups, selectUiSpecs, selectServiceGroups, prShards, unmappedUiFolders, loadAreaMap } = require('../../scripts/ci/quick-changes');

const workflow = (name) => fs.readFileSync(path.join(__dirname, `../../.github/workflows/${name}`), 'utf8');
const jobOf = (text, id) => text.split(`\n  ${id}:\n`)[1].split(/\n  \S/)[0];

test('app, spec and CI machinery changes run everything', () => {
    for (const file of [
        'src/api/routes/people.php',
        'cypress/e2e/ui/person-editor.spec.js',
        'webpack/people/map-view.js',
        'scripts/ci/docker-config.js',
        '.github/workflows/build-test-package.yml',
        '.github/workflows/test-cypress.yml',
        '.github/workflows/test-full-only.yml',
        '.github/workflows/ci-schedule.yml',
        '.github/actions/cypress-shard/action.yml',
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
        'smoke',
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

test('the run concurrency never queues and has no bypass', () => {
    const ci = workflow('build-test-package.yml');
    const concurrency = ci.slice(ci.indexOf('\nconcurrency:'), ci.indexOf('\npermissions:'));
    assert.doesNotMatch(concurrency, /queue:/);
    assert.doesNotMatch(ci, /ci-priority|ci-bypass|bypass_lane|CI_BYPASS_PR/);
});

test('PHP test changes skip Cypress; integration runs only for integration tests', () => {
    const unit = classify(['tests/php/unit/Model/UserPasswordTest.php']);
    assert.equal(unit.class, 'php-tests');
    assert.equal(unit.runCypress, false);
    assert.equal(unit.runIntegration, false);
    assert.deepEqual(skipGroups(unit), [
        'php-integration',
        'smoke',
        'cypress',
    ]);

    const integration = classify(['tests/php/integration/Service/DepositTest.php', 'locale/terms/a.po']);
    assert.equal(integration.class, 'php-tests');
    assert.equal(integration.runIntegration, true);
    assert.deepEqual(skipGroups(integration), [
        'smoke',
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
    const build = jobOf(workflow('build-test-package.yml'), 'build');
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

test('the Cypress lane comes from the tier plan', () => {
    assert.match(workflow('build-test-package.yml'), /cypress_group: \$\{\{ steps\.classify\.outputs\.cypress_group }}/);
});

const count = (list) => (list ? list.split(',').length : 0);

test('a fundraiser or account change runs the security specs that guard it', () => {
    assert.match(selectUiSpecs(['src/fundraiser/routes/fundraiser.php']).staff, /ui\/security\/finance-page-guards\.spec\.js/);
    assert.match(selectUiSpecs(['src/finance/routes/deposits.php']).staff, /ui\/security\/finance-page-guards\.spec\.js/);
    assert.match(selectUiSpecs(['src/account/routes/2fa.php']).admin, /ui-admin\/admin\.2fa-per-user-required\.spec\.js/);
});

test('a finance-only pull request runs the finance UI specs', () => {
    const result = selectUiSpecs(['src/finance/routes/deposits.php', 'src/finance/views/deposit.php']);
    assert.equal(result.scope, 'areas');
    assert.deepEqual(result.areas, ['finance']);
    assert.ok(result.staff.split(',').every((spec) => spec.startsWith('cypress/e2e/ui/finance/') || spec === 'cypress/e2e/ui/security/finance-page-guards.spec.js'));
    assert.equal(
        result.admin,
        'cypress/e2e/ui-admin/admin.finance-import.spec.js,cypress/e2e/ui-admin/admin.finance.admin-settings.spec.js,cypress/e2e/ui-admin/admin.finance.check-number-optional.spec.js,cypress/e2e/ui-admin/admin.import-batches.spec.js,cypress/e2e/ui-admin/admin.settings-panel.choices.spec.js',
    );
});

test('an admin-only pull request runs the admin UI specs of its area', () => {
    const finance = selectUiSpecs(['src/admin/routes/finance-import.php', 'src/admin/views/finance-import.php']);
    assert.equal(finance.scope, 'areas');
    assert.equal(finance.staff, '');
    assert.equal(
        finance.admin,
        'cypress/e2e/ui-admin/admin.finance-import.spec.js,cypress/e2e/ui-admin/admin.finance.admin-settings.spec.js,cypress/e2e/ui-admin/admin.finance.check-number-optional.spec.js,cypress/e2e/ui-admin/admin.import-batches.spec.js,cypress/e2e/ui-admin/admin.settings-panel.choices.spec.js',
    );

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
        '.github/workflows/test-cypress.yml',
        'scripts/ci/quick-changes.js',
        'scripts/ci/test-tiers.js',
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

test('the merge queue triggers CI, which reports test-summary', () => {
    const ci = workflow('build-test-package.yml');
    assert.match(ci, /\n  merge_group:\n/);
    assert.match(jobOf(ci, 'test-summary'), /run: node scripts\/ci\/test-run-summary\.js check/);
});

test('plugin core files that render on every page keep the whole UI suite', () => {
    for (const file of ['src/ChurchCRM/Plugin/PluginManager.php', 'src/ChurchCRM/Plugin/Hook/HookManager.php', 'src/ChurchCRM/Plugin/Hooks.php']) {
        assert.equal(selectUiSpecs([file]).scope, 'all', file);
    }
    const plugin = selectUiSpecs(['src/plugins/core/example/plugin.php']);
    assert.equal(plugin.scope, 'areas');
    assert.deepEqual(plugin.areas, ['plugins']);
});

test('the changes job writes the tier plan, and a scheduled full run that skips names full-only', () => {
    const out = runQuickChanges({ EVENT: 'schedule', SCHEDULE_RUN: 'true', TIER: 'pr' });
    const suites = JSON.parse(out.match(/^suites=(.*)$/m)[1]);
    assert.ok(suites.some((cell) => cell.name.startsWith('Staff UI')));
    assert.match(out, /^required_groups=build,php-integration,smoke,cypress$/m);
    assert.match(out, /^run_full_only=false$/m);
    const full = runQuickChanges({ EVENT: 'workflow_dispatch', TIER: 'full' });
    assert.match(full, /^class=full$/m);
    assert.match(full, /^run_full_only=true$/m);
    assert.match(full, /^images=8\.4 8\.5$/m);
    assert.match(full, /^required_groups=build,php-integration,smoke,cypress,full-only$/m);
    const skipped = runQuickChanges({ EVENT: 'schedule', SCHEDULE_RUN: 'false', SCHEDULE_REASON: 'already passed', TIER: 'full' });
    assert.match(skipped, /^skip_groups=build,php-integration,smoke,cypress,full-only$/m);
    assert.match(skipped, /^run_full_only=false$/m);
});

test('an empty shard skips Cypress; a nonempty shard or a failed check runs it', () => {
    const shared = fs.readFileSync(path.join(__dirname, '../../.github/actions/cypress-shard/action.yml'), 'utf8');
    const check = shared.split('- name: Check this shard has specs\n')[1].split('\n    - name:')[0];
    assert.match(check, /id: shard/);
    assert.match(check, /if node scripts\/ci\/shard-specs\.js shard-empty; then\n\s+echo "empty=true"/);
    assert.match(check, /else\n\s+echo "empty=false"/);
    const run = shared.split(/\n    - name: Run Cypress\n/)[1].split('\n    - name:')[0];
    assert.match(run, /^      if: \$\{\{ steps\.shard\.outputs\.empty != 'true' \}\}\n/);
});

test('master runs on the schedules, not per push; only scheduled runs read the history', () => {
    const ci = workflow('build-test-package.yml');
    const push = ci.slice(ci.indexOf('\n  push:'), ci.indexOf('    paths:'));
    assert.doesNotMatch(push, /- master/);
    assert.match(push, /- develop/);
    const changes = jobOf(ci, 'changes');
    assert.match(changes, /if: \$\{\{ inputs\.scheduled \}\}/);
    assert.match(changes, /node scripts\/ci\/full-suite-needed\.js/);
    assert.match(changes, /SCHEDULE_RUN: \$\{\{ steps\.gate\.outputs\.run \}\}/);
});

function runQuickChanges(env) {
    const out = path.join(os.tmpdir(), `quick-changes-${process.pid}-${Math.random()}`);
    execFileSync('node', [path.join(__dirname, '../../scripts/ci/quick-changes.js')], { env: { ...process.env, GITHUB_OUTPUT: out, ...env } });
    const text = fs.readFileSync(out, 'utf8');
    fs.rmSync(out);
    return text;
}

test('a scheduled run is full, or none when master already passed', () => {
    const run = (env) => runQuickChanges({ EVENT: 'schedule', ...env });
    assert.match(run({ SCHEDULE_RUN: 'true' }), /class=full/);
    const skipped = run({ SCHEDULE_RUN: 'false', SCHEDULE_REASON: 'abc already passed' });
    assert.match(skipped, /class=none/);
    assert.match(skipped, /skip_groups=build/);
});

test('every master-only condition still holds for scheduled runs', () => {
    const ci = workflow('build-test-package.yml');
    // The ref is refs/heads/master for a scheduled run, so ref-keyed conditions apply to it unchanged.
    assert.match(ci, /if: \$\{\{ needs\.changes\.outputs\.tier == 'quick' && github\.ref == 'refs\/heads\/master' && needs\.cypress\.result == 'success'/);
    // push-gated build and integration jobs run for a schedule through the class (full) instead.
    assert.equal(ci.match(/github\.event_name == 'push' \|\| needs\.changes\.outputs\.(class != 'none'|run_integration == 'true')/g).length, 2);
});

test('a checkout without the Cypress specs runs the whole UI suite, never none', () => {
    const { selectUiSpecs } = require('../../scripts/ci/quick-changes');
    const empty = fs.mkdtempSync(path.join(os.tmpdir(), 'no-specs-'));
    const selected = selectUiSpecs(['src/kiosk/index.php'], { root: empty });
    assert.equal(selected.scope, 'all');
    assert.match(selected.reason, /no Cypress specs/);
});

test('a narrowed pull request runs API and setup wizard only when the diff reaches them', () => {
    const pick = (files, uiScope = selectUiSpecs(files).scope) => selectServiceGroups(files, { tier: 'pr', uiScope });
    assert.deepEqual(pick(['cypress/e2e/ui/kiosk/kiosk.guest-registration.spec.js']), { api: false, setup: false });
    assert.deepEqual(pick(['webpack/kiosk/kiosk.js']), { api: false, setup: false });
    assert.deepEqual(pick(['src/kiosk/routes/api/device.php']), { api: true, setup: false });
    assert.deepEqual(pick(['src/admin/views/import-batches.php']), { api: false, setup: true });
    assert.deepEqual(pick(['cypress/e2e/api/private/admin/x.spec.js']), { api: true, setup: false });
    // No UI specs selected: API stays, so the Cypress matrix is never empty.
    assert.deepEqual(pick(['cypress/e2e/new-system/01-setup-wizard.spec.js']), { api: true, setup: true });
    assert.deepEqual(pick(['cypress/e2e/smoke/office-staff.smoke.spec.js']), { api: true, setup: false });
});

test('API and setup wizard run whenever the selection cannot narrow', () => {
    const both = { api: true, setup: true };
    const kiosk = ['webpack/kiosk/kiosk.js'];
    assert.deepEqual(selectServiceGroups(kiosk, { tier: 'pr', uiScope: 'all' }), both);
    for (const tier of ['quick', 'full']) assert.deepEqual(selectServiceGroups(kiosk, { tier, uiScope: 'areas' }), both, tier);
    assert.deepEqual(selectServiceGroups(null, { tier: 'pr', uiScope: 'areas' }), both);
    assert.deepEqual(selectServiceGroups(kiosk, { tier: 'pr', uiScope: 'areas', map: {} }), both);
    // Shared paths select the whole UI suite, so they start both groups too.
    assert.equal(selectUiSpecs(['src/ChurchCRM/Service/PersonService.php']).scope, 'all');
});

test('a narrowed pull request sizes its UI shards from the selected specs', () => {
    const durations = [{ spec: 'cypress/e2e/ui/a.spec.js', duration: 90000 }, { spec: 'cypress/e2e/ui-admin/b.spec.js', duration: 50 * 60000 }];
    const ui = { scope: 'areas', staff: 'cypress/e2e/ui/a.spec.js', admin: 'cypress/e2e/ui-admin/b.spec.js' };
    assert.deepEqual(prShards(ui, { tier: 'pr', durations }), { staff: 1, admin: 2 });
    assert.deepEqual(prShards({ ...ui, scope: 'all' }, { tier: 'pr', durations }), {});
    assert.deepEqual(prShards(ui, { tier: 'quick', durations }), {});
    // The committed timings: the three kiosk UI specs fit one Staff shard.
    const kiosk = selectUiSpecs(['cypress/e2e/ui/kiosk/kiosk.guest-registration.spec.js']);
    assert.equal(prShards(kiosk, { tier: 'pr' }).staff, 1);
});

test('the workflow wires selection: setup switch, named in the summary', () => {
    const ci = workflow('build-test-package.yml');
    assert.match(jobOf(ci, 'cypress'), /setup: \$\{\{ needs\.changes\.outputs\.run_setup != 'false' \}\}/);
    assert.match(jobOf(ci, 'test-summary'), /UNSELECTED_GROUPS: \$\{\{ needs\.changes\.outputs\.unselected_groups \}\}/);
    assert.match(jobOf(workflow('test-cypress.yml'), 'test-new-system'), /\n    if: \$\{\{ inputs\.setup \}\}\n/);
});

test('CodeQL runs on every non-PR tier and on PRs that touch JavaScript or TypeScript', () => {
    const full = classify(['src/Include/Header.php']);
    assert.equal(runCodeql(full, 'pr', ['src/Include/Header.php']), false);
    for (const file of ['webpack/people/map-view.js', 'cypress/support/e2e.ts', 'scripts/ci/x.mjs', 'package.json', 'package-lock.json', '.github/codeql-config.yml']) {
        assert.equal(runCodeql(classify([file]), 'pr', [file]), true, file);
    }
    assert.equal(runCodeql(full, 'pr', null), true);
    assert.equal(runCodeql(full, 'quick', ['src/Include/Header.php']), true);
    assert.equal(runCodeql(full, 'full', []), true);
    assert.equal(runCodeql(classify(['docs/a.md']), 'full', ['docs/a.md']), false);
});
