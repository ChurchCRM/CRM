const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const { spawnSync } = require('node:child_process');
const { test } = require('node:test');
const { check, render, retrySync, parseJUnitFailures, readCypressFailures, readFlakyTests } = require('../../scripts/ci/test-run-summary');

const groups = ['build', 'php-integration', 'smoke', 'cypress'];
const successful = () => Object.fromEntries(groups.map(name => [name, { result: 'success' }]));

test('Cypress failure logging prints test names and decoded messages from the matching JUnit files', (t) => {
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-junit-log-'));
    t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
    fs.writeFileSync(path.join(directory, 'junit-shard-1.xml'), '<testsuite file="plugins.spec.js"><testcase name="lists plugins"><failure message="Expected &lt;button&gt;"/></testcase><testcase name="passes"/></testsuite>');
    fs.writeFileSync(path.join(directory, 'junit-other-1.xml'), '<testsuite><testcase name="another shard"><failure message="other failure"/></testcase></testsuite>');

    const result = spawnSync(process.execPath, ['scripts/ci/test-run-summary.js', 'junit-log', path.join(directory, 'junit-shard-*.xml')], { encoding: 'utf8' });
    assert.equal(result.status, 0, result.stderr);
    assert.deepEqual(JSON.parse(result.stdout.trim().replace(/^Cypress failure /, '')), {
        spec: 'plugins.spec.js',
        test: 'lists plugins',
        error: 'Expected <button>',
    });
});

test('all required test groups must pass', () => {
    assert.equal(check(successful()).ok, true);
    for (const name of groups) {
        for (const result of ['failure', 'cancelled', 'skipped', undefined]) {
            const needs = successful();
            needs[name] = { result };
            assert.equal(check(needs).ok, false, `${name}: ${result}`);
            assert.match(check(needs).summary, new RegExp(`${name} \\(${result ?? 'missing'}\\)`));
        }
    }
});

test('the full tier also requires its full-only jobs', () => {
    const full = [...groups, 'full-only'];
    const needs = { ...successful(), 'full-only': { result: 'skipped' } };
    assert.equal(check(needs).ok, true);
    assert.equal(check(needs, [], false, full).ok, false);
    assert.match(check(needs, [], false, full).summary, /full-only \(skipped\)/);
    assert.equal(check(needs, ['full-only'], false, full).ok, true);
    needs['full-only'] = { result: 'success' };
    assert.equal(check(needs, [], false, full).ok, true);
});

test('summary API reads retry transient failures with backoff, then give up', () => {
    let calls = 0;
    const delays = [];
    const value = retrySync(() => {
        calls++;
        if (calls < 3) throw new Error('gh: Server Error (HTTP 502)');
        return 'ok';
    }, 3, 100, ms => delays.push(ms));
    assert.equal(value, 'ok');
    assert.equal(calls, 3);
    assert.deepEqual(delays, [100, 200]);
    assert.throws(() => retrySync(() => { throw new Error('still down'); }, 2, 0, () => {}), /still down/);
});

test('a change outside the zip and the suites passes with every group skipped, build included', () => {
    const needs = Object.fromEntries(groups.map(name => [name, { result: 'skipped' }]));
    assert.equal(check(needs, groups).ok, true);
    assert.equal(check(needs).ok, false);
    assert.equal(check(needs, groups.filter(name => name !== 'build')).ok, false);
    for (const result of ['failure', 'cancelled', undefined]) {
        needs.build = { result };
        assert.equal(check(needs, groups).ok, false);
    }
});

test('change-filtered groups pass when skipped and listed, fail otherwise', () => {
    const needs = successful();
    needs['cypress'] = { result: 'skipped' };
    needs['smoke'] = { result: 'skipped' };
    needs['php-integration'] = { result: 'skipped' };
    const gated = ['php-integration', 'smoke', 'cypress'];
    assert.equal(check(needs, gated).ok, true);
    assert.match(check(needs, gated).summary, /Groups skipped by the change filter: php-integration, smoke, cypress/);
    assert.equal(check(needs).ok, false);
    assert.equal(check(needs, ['cypress']).ok, false);
    needs['cypress'] = { result: 'failure' };
    assert.equal(check(needs, gated).ok, false);
});

test('draft PRs pass with the Cypress groups skipped, and only then', () => {
    const needs = successful();
    for (const name of ['smoke', 'cypress']) needs[name] = { result: 'skipped' };
    assert.equal(check(needs, [], true).ok, true);
    assert.match(check(needs, [], true).summary, /Cypress groups skipped: draft PR/);
    // The same results without the draft flag fail: the excuse is the draft
    // state, not the skip itself.
    assert.equal(check(needs).ok, false);
    assert.equal(check(needs, [], false).ok, false);
    // A Cypress group that ran and failed still fails a draft.
    needs['cypress'] = { result: 'failure' };
    assert.equal(check(needs, [], true).ok, false);
    // The non-Cypress groups stay required on drafts.
    const noIntegration = successful();
    noIntegration['php-integration'] = { result: 'skipped' };
    for (const name of ['smoke', 'cypress']) noIntegration[name] = { result: 'skipped' };
    assert.equal(check(noIntegration, [], true).ok, false);
});

test('draft PRs run every CI job except the Cypress groups', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    const job = id => workflow.split(`\n  ${id}:\n`)[1].split(/\n  \S/)[0];
    const jobIf = id => job(id).split('\n').find(line => line.trim().startsWith('if:')) ?? '';
    for (const id of ['changes', 'build', 'php-integration', 'semgrep', 'test-summary']) {
        assert.doesNotMatch(jobIf(id), /pull_request\.draft/, id);
    }
    for (const id of ['smoke', 'cypress']) {
        assert.match(jobIf(id), /!github\.event\.pull_request\.draft/, id);
    }
    assert.match(job('test-summary'), /DRAFT_PR: \$\{\{ github\.event_name == 'pull_request' && github\.event\.pull_request\.draft \}\}/);
});

test('report links failures, distinguishes skipped jobs, and ranks completed steps', () => {
    const report = render([
        { name: 'API / root / shard 0', html_url: 'https://example.test/jobs/1', conclusion: 'failure', started_at: '2026-11-13T00:00:00Z', completed_at: '2026-11-13T00:04:05Z', steps: [
            { name: 'Install', conclusion: 'success', started_at: '2026-11-13T00:00:00Z', completed_at: '2026-11-13T00:00:10Z' },
            { name: 'Cypress | <failed>\nassertion', conclusion: 'failure' },
        ] },
        { name: 'build', html_url: 'https://example.test/jobs/2', conclusion: 'success', steps: [
            { name: 'Build Docker images', conclusion: 'success', started_at: '2026-11-13T00:00:00Z', completed_at: '2026-11-13T00:03:00Z' },
        ] },
        { name: 'Staff UI', html_url: 'https://example.test/jobs/3', conclusion: 'skipped', steps: [] },
        { name: 'test-summary', conclusion: null, status: 'in_progress', steps: [] },
    ], [
        { name: 'cypress-junit-api', id: 42, size_in_bytes: 1048576, expired: false, expires_at: '2026-11-14T00:00:00Z' },
        { name: 'cypress-artifacts-old', id: 43, size_in_bytes: 0, expired: true },
        { name: 'build-123', id: 44, size_in_bytes: 1, expired: false },
    ], 'https://example.test/runs/123', [
        { spec: 'cypress/e2e/new-system/02-demo-import.spec.js', test: 'Demo Data Import › import demo data', error: 'Expected <failed>\nassertion' },
    ]);
    assert.match(report, /\[API \/ root \/ shard 0\]\(https:\/\/example.test\/jobs\/1\) \| failure \| 4m 5s/);
    assert.match(report, /Cypress &#124; &lt;failed&gt; assertion/);
    assert.match(report, /Staff UI.*skipped \| —/);
    assert.doesNotMatch(report, /test-summary|build-123/);
    assert.match(report, /\[cypress-junit-api\]\(https:\/\/example.test\/runs\/123\/artifacts\/42\) \| 1.0 MiB/);
    assert.match(report, /cypress-artifacts-old \| 0.0 MiB \| Expired/);
    assert.doesNotMatch(report, /artifacts\/43/);
    assert.match(report, /\| cypress\/e2e\/new-system\/02-demo-import\.spec\.js \| Demo Data Import › import demo data \| Expected &lt;failed&gt; assertion \|/);
    const timing = report.split('### Slowest completed steps')[1];
    assert.ok(timing.indexOf('Build Docker images') < timing.indexOf('Install'));
});

test('JUnit failures identify the spec, suite, test and message', () => {
    const xml = `<?xml version="1.0"?>
<testsuites><testsuite name="Root Suite" file="cypress/e2e/new-system/02-demo-import.spec.js">
<testsuite name="Demo Data Import"><testcase classname="Demo Data Import" name="passes"/>
<testcase classname="Demo Data Import" name="imports &amp; verifies demo data"><failure message="Expected &lt;3&gt; families" type="AssertionError">details</failure></testcase>
<testcase classname="Demo Data Import" name="works"><failure>unspecified message</failure></testcase>
</testsuite></testsuite></testsuites>`;
    assert.deepEqual(parseJUnitFailures(xml), [
        { spec: 'cypress/e2e/new-system/02-demo-import.spec.js', test: 'Demo Data Import › imports & verifies demo data', error: 'Expected <3> families' },
        { spec: 'cypress/e2e/new-system/02-demo-import.spec.js', test: 'Demo Data Import › works', error: '' },
    ]);
});

test('JUnit artifacts are read recursively and failing specs are sorted', t => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'crm-cypress-results-'));
    t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
    const nested = path.join(dir, 'cypress-junit-api', 'cypress', 'reports');
    fs.mkdirSync(nested, { recursive: true });
    fs.writeFileSync(path.join(nested, 'second.xml'), '<testsuite file="cypress/e2e/ui/z.spec.js"><testcase classname="Z suite" name="fails late"><failure message="late failure"/></testcase></testsuite>');
    fs.writeFileSync(path.join(nested, 'first.xml'), '<testsuite file="cypress/e2e/api/a.spec.js"><testcase classname="A suite" name="fails early"><failure message="early failure"/></testcase></testsuite>');
    assert.deepEqual(readCypressFailures(dir), [
        { spec: 'cypress/e2e/api/a.spec.js', test: 'A suite › fails early', error: 'early failure' },
        { spec: 'cypress/e2e/ui/z.spec.js', test: 'Z suite › fails late', error: 'late failure' },
    ]);
});

test('summary command writes a failing aggregate and exits nonzero', t => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'crm-test-summary-'));
    t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
    const report = path.join(dir, 'summary.md');
    const needs = successful();
    needs['cypress'].result = 'failure';
    const result = spawnSync(process.execPath, [path.join(__dirname, '../../scripts/ci/test-run-summary.js'), 'check'], {
        encoding: 'utf8', env: { ...process.env, NEEDS_JSON: JSON.stringify(needs), GITHUB_STEP_SUMMARY: report },
    });
    assert.equal(result.status, 1, result.stderr);
    assert.match(fs.readFileSync(report, 'utf8'), /Overall: ❌ FAILED/);
});

test('the local JUnit report is diagnostic and selects only the current test group', t => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'crm-local-junit-'));
    t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
    const summary = path.join(dir, 'summary.md');
    fs.writeFileSync(path.join(dir, 'ui-1.xml'), '<testsuite file="ui.spec.js"><testcase name="fails"><failure message="expected &lt;3&gt;"/></testcase></testsuite>');
    fs.writeFileSync(path.join(dir, 'api-1.xml'), '<testsuite file="api.spec.js"><testcase name="passes"/></testsuite>');
    const report = pattern => {
        fs.writeFileSync(summary, '');
        const result = spawnSync(process.execPath, [path.join(__dirname, '../../scripts/ci/test-run-summary.js'), 'junit', pattern, 'Test group'], {
            cwd: dir, encoding: 'utf8', env: { ...process.env, GITHUB_STEP_SUMMARY: summary },
        });
        assert.equal(result.status, 0, result.stderr);
        return fs.readFileSync(summary, 'utf8');
    };
    assert.match(report('ui-*.xml'), /\| ui\.spec\.js \| fails \| expected &lt;3&gt; \|/);
    assert.match(report('api-*.xml'), /No failing Cypress tests were reported/);
    assert.match(report('missing-*.xml'), /No Cypress JUnit report files were found/);
});

test('the shared Cypress action gates on the test command and generates reports locally', () => {
    const { parse } = require('yaml');
    const readAction = name => parse(fs.readFileSync(path.join(__dirname, `../../.github/actions/${name}/action.yml`), 'utf8'));
    const cypress = readAction('run-cypress-tests').runs.steps;
    const testStep = cypress.find(step => step.id === 'cypress');
    assert.match(testStep.run, /npx cypress run/);
    assert.equal(testStep['continue-on-error'], undefined);
    const failureLog = cypress.find(step => step.name === 'Print failing Cypress tests');
    assert.equal(failureLog.if, "failure() && steps.cypress.outcome == 'failure'");
    assert.match(failureLog.run, /junit-log "\$REPORT_PATH"/);
    const debug = cypress.find(step => step.name === 'Upload debug artifacts');
    assert.equal(debug.if, 'failure()');
    assert.ok(debug.with.path.split('\n').includes('src/logs'));
    assert.equal(cypress.find(step => step.uses === './.github/actions/test-reporter').if, 'always()');
    const reporting = readAction('test-reporter').runs.steps;
    assert.deepEqual(reporting.filter(step => step.uses).map(step => step.uses), ['./.github/actions/upload-artifact']);
    const report = reporting.find(step => step.name === 'Write test report');
    assert.equal(report.if, 'always()');
    assert.equal(report['continue-on-error'], true);
});

test('the Cypress phase holds one lane, runs every shard cell, and the summary requires every group', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    const groupsWorkflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/test-cypress.yml'), 'utf8');
    const job = (text, id) => text.split(`\n  ${id}:\n`)[1].split(/\n  \S/)[0];
    const cypress = job(workflow, 'cypress');
    assert.match(cypress, /needs: \[build, changes, smoke\]\n/);
    assert.match(cypress, /uses: .\/.github\/workflows\/test-cypress.yml/);
    assert.match(cypress, /cancel-in-progress: false\n\s+queue: max/);
    const suite = job(groupsWorkflow, 'suite');
    assert.match(suite, /fail-fast: false/);
    assert.match(suite, /uses: .\/.github\/actions\/cypress-shard/);
    for (const [input, field] of [['php-version', 'php'], ['deployment', 'deployment'], ['test-name', 'test'], ['config-file', 'config'], ['spec', 'spec'], ['shard-total', 'total'], ['shard-index', 'index']]) {
        assert.ok(suite.includes(`${input}: \${{ matrix.${field} }}`), input);
    }
    assert.match(groupsWorkflow, /\n  test-new-system:\n/);
    const summary = job(workflow, 'test-summary');
    assert.match(summary, /needs: \[build, changes, php-integration, smoke, cypress, full-only\]/);
    assert.match(summary, /if: \$\{\{ !cancelled\(\)[\s\S]*NEEDS_JSON: \$\{\{ toJSON\(needs\) }}/);
    const shared = fs.readFileSync(path.join(__dirname, '../../.github/actions/cypress-shard/action.yml'), 'utf8');
    assert.match(shared, /- name: Stop Docker\n      if: always\(\)\n      shell: bash\n      env:\n        DEPLOYMENT: \$\{\{ inputs\.deployment \}\}\n      run: npm run "docker:ci:\$\{DEPLOYMENT\}:down"/);
    assert.match(shared, /ROW_GUARD_REQUIRED=1/);
    assert.match(shared, /ROW_GUARD_DB_PORT=\$\{\{ inputs\.deployment == 'subdir' && '3307' \|\| '3306' \}\}/);
    assert.match(shared, /shard-index: \$\{\{ inputs.shard-index }}/);
});

test('the full-only chains run one job at a time per lane', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/test-full-only.yml'), 'utf8');
    const job = id => workflow.split(`\n  ${id}:\n`)[1].split(/\n  \S/)[0];
    for (const [id, previous] of [
        ['test-new-system-subdir', 'test-new-system'],
        ['test-locale-root', 'test-new-system-subdir'],
        ['test-locale-subdir', 'test-locale-root'],
        ['upgrade-mariadb', 'upgrade-mysql'],
        ['tier-journey-mysql', 'upgrade-mariadb'],
        ['tier-journey-mariadb', 'tier-journey-mysql'],
        ['smoke-mariadb-12', 'tier-journey-mariadb'],
    ]) {
        assert.ok(job(id).includes(`needs: ${previous}\n`), id);
        assert.match(job(id), /if: \$\{\{ !cancelled\(\) \}\}/);
    }
    for (const id of ['test-new-system', 'upgrade-mysql']) assert.doesNotMatch(job(id), /\n    needs:/, id);
});

test('the MariaDB 12.3 smoke job seeds ci-new-system and runs only smoke', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/test-full-only.yml'), 'utf8');
    const job = workflow.split('\n  smoke-mariadb-12:\n')[1].split(/\n  \S/)[0];
    assert.match(job, /name: Smoke \(MariaDB 12\.3, PHP 8\.5\)/);
    assert.match(job, /MARIADB_IMAGE: mariadb:12\.3/);
    assert.match(job, /node scripts\/ci\/docker-config\.js docker\/Config\.parallel\.new-system\.php/);
    assert.match(job, /-f docker\/docker-compose\.mariadb\.yaml -f docker\/docker-compose\.smoke\.yaml --profile ci-new-system/);
    assert.match(job, /config-file: cypress\/configs\/docker-smoke\.config\.ts/);
    assert.match(job, /spec: cypress\/e2e\/smoke\/\*\*\/\*\.spec\.js/);
    assert.match(job, /DATABASE_PORT=3308/);
    assert.match(job, /ROW_GUARD_DB_PORT=3308/);
    assert.match(job, /ROW_GUARD_REQUIRED=1/);
});

test('the two upgrade jobs cover each engine version against both starting schemas', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/test-full-only.yml'), 'utf8');
    const job = id => workflow.split(`\n  ${id}:\n`)[1].split(/\n  \S/)[0];
    const seen = [];
    for (const [id, engine] of [['upgrade-mysql', 'mysql'], ['upgrade-mariadb', 'mariadb']]) {
        const steps = job(id).split('\n    - name: ').filter(step => step.includes('run-cypress-tests'));
        const starts = [...job(id).matchAll(/Start Docker \(([^)]*)\)[\s\S]*?_IMAGE: (\S+)/g)].map(m => m[2]);
        assert.deepEqual(starts.length, 4, id);
        steps.forEach((step, i) => {
            assert.match(step, /php-version: '8\.5'/);
            assert.match(step, /spec: cypress\/e2e\/upgrade\/01-setup-and-restore\.spec\.js/);
            seen.push(`${starts[i]} ${step.match(/UPGRADE_SQL_FILE=\S*\/(\S+)\.sql/)[1]}`);
            if (i) assert.match(step, /if: \$\{\{ !cancelled\(\) }}/);
        });
        assert.equal(steps.length, 4, id);
        assert.ok(starts.every(image => image.startsWith(`${engine}:`)), id);
    }
    assert.deepEqual(seen.sort(), [
        'mariadb:10.11 churchcrm-2.10.4', 'mariadb:10.11 churchinfo-1.3.1',
        'mariadb:11.4 churchcrm-2.10.4', 'mariadb:11.4 churchinfo-1.3.1',
        'mysql:8.0 churchcrm-2.10.4', 'mysql:8.0 churchinfo-1.3.1',
        'mysql:8.4 churchcrm-2.10.4', 'mysql:8.4 churchinfo-1.3.1',
    ]);
});

test('Docker image commands treat the reusable PHP version input as data', { skip: process.platform === 'win32' && 'the workflow step needs a POSIX shell' }, t => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/actions/cypress-shard/action.yml'), 'utf8');
    const step = workflow.split('    - name: Load Docker image\n')[1].split('\n    - name:')[0];
    assert.match(step, /PHP_VERSION: \$\{\{ inputs.php-version }}/);
    const script = step.split('      run: |\n')[1].split('\n').map(line => line.replace(/^ {8}/, '')).join('\n');
    assert.doesNotMatch(script, /\$\{\{/);
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'crm-docker-input-'));
    t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
    fs.mkdirSync(path.join(directory, 'temp'));
    const version = '8.4-$(touch injected)';
    fs.writeFileSync(path.join(directory, 'temp', `docker-image-${version}.tar.gz`), '');
    const log = path.join(directory, 'docker.log');
    const result = spawnSync('bash', ['-e', '-c', `docker() { printf '%s\\n' "$@" >> "$DOCKER_LOG"; }\n${script}`], {
        encoding: 'utf8', cwd: directory, env: { ...process.env, PHP_VERSION: version, DOCKER_LOG: log },
    });
    assert.equal(result.status, 0, result.stderr);
    assert.equal(fs.existsSync(path.join(directory, 'injected')), false);
    assert.equal(fs.readFileSync(log, 'utf8'), `load\ntag\nchurchcrm/crm:php${version}-test\nchurchcrm/crm:php8-debian\n`);
});

test('tests that passed only on retry are listed in the summary', () => {
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'flaky-'));
    fs.mkdirSync(path.join(directory, 'cypress-flaky-a'));
    fs.writeFileSync(path.join(directory, 'cypress-flaky-a', 'flaky.jsonl'), '{"spec":"ui/b.spec.js","test":"b › saves"}\n{"spec":"ui/a.spec.js","test":"a › opens"}\n');
    const flaky = readFlakyTests(directory);
    assert.deepEqual(flaky.map(item => item.spec), ['ui/a.spec.js', 'ui/b.spec.js']);
    const summary = render([], [], 'https://example.test/run', [], flaky);
    assert.match(summary, /### Passed only on retry/);
    assert.match(summary, /\| ui\/a\.spec\.js \| a › opens \|/);
    assert.doesNotMatch(render([], [], 'https://example.test/run', []), /Passed only on retry/);
});

test('Cypress groups the diff cannot reach pass and are named', () => {
    const result = check(successful(), [], false, undefined, ['API', 'Setup wizard']);
    assert.equal(result.ok, true);
    assert.match(result.summary, /not run: API, Setup wizard/);
    assert.doesNotMatch(check(successful()).summary, /not run/);
});
