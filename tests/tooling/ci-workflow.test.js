const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const YAML = require('yaml');
const { tierFor, FULL_CRON, runTitlePrefix } = require('../../scripts/ci/test-tiers');

const dir = path.join(__dirname, '../../.github/workflows');
const read = (file) => fs.readFileSync(path.join(dir, file), 'utf8');
const parse = (file) => YAML.parse(read(file));
const entry = parse('build-test-package.yml');
const cypress = parse('test-cypress.yml');

const HOURLY = '7 * * * *';
const EVENTS = [
    [{ event: 'pull_request', ref: 'refs/pull/7/merge' }, 'pr'],
    [{ event: 'merge_group', ref: 'refs/heads/gh-readonly-queue/master/pr-7' }, 'quick'],
    [{ event: 'workflow_dispatch', ref: 'refs/heads/master', input: 'quick', scheduled: true }, 'quick'],
    [{ event: 'workflow_dispatch', ref: 'refs/heads/master', input: 'full', scheduled: true }, 'full'],
    [{ event: 'push', ref: 'refs/heads/develop' }, 'quick'],
    [{ event: 'push', ref: 'refs/heads/hotfix/x' }, 'quick'],
    [{ event: 'push', ref: 'refs/heads/release/7.9.0' }, 'full'],
    [{ event: 'release', ref: 'refs/tags/7.9.0' }, 'full'],
    [{ event: 'workflow_dispatch', ref: 'refs/heads/x', input: 'quick' }, 'quick'],
    [{ event: 'workflow_dispatch', ref: 'refs/heads/x', input: 'full' }, 'full'],
];

// Evaluates the workflow's tier expression in JavaScript: && and || return operands in both languages.
function evaluate(expression, { event, ref, input = '', scheduled = false }) {
    const body = expression.replace(/==/g, '===').replace(/!inputs/g, '!inputs').replace(/startsWith\(([^,]+), ([^)]+)\)/g, '$1.startsWith($2)');
    return new Function('github', 'inputs', `return ${body};`)({ event_name: event, ref }, { tier: input, scheduled });
}
const tierExpression = (text) => text.match(/\$\{\{ (github\.event_name == 'pull_request' && 'pr' [^}]+) \}\}/)[1];

test('tierFor maps every trigger to its tier', () => {
    for (const [context, tier] of EVENTS) assert.equal(tierFor(context), tier, JSON.stringify(context));
    assert.throws(() => tierFor({ event: 'workflow_dispatch', input: 'nightly' }), /unknown CI tier/);
});

test('the run title and the concurrency group compute the same tier as tierFor', () => {
    const title = tierExpression(entry['run-name']);
    const group = tierExpression(entry.concurrency.group);
    assert.equal(group, title);
    for (const [context, tier] of EVENTS) {
        assert.equal(evaluate(title, context), tier, JSON.stringify(context));
        assert.ok(entry['run-name'].replace(`\${{ ${title} }}`, tier).startsWith(runTitlePrefix(tier)), tier);
    }
});

test('ci-schedule.yml holds both schedules and dispatches each tier as a scheduled run', () => {
    const scheduler = parse('ci-schedule.yml');
    assert.deepEqual(scheduler.on.schedule, [{ cron: HOURLY }, { cron: FULL_CRON, timezone: 'America/Los_Angeles' }]);
    const step = scheduler.jobs.dispatch.steps[0];
    const tierOfCron = (schedule) => evaluate(step.env.TIER.match(/\$\{\{ (.+) \}\}/)[1].replace(/github\.event\.schedule/g, JSON.stringify(schedule)), {});
    assert.equal(tierOfCron(HOURLY), 'quick');
    assert.equal(tierOfCron(FULL_CRON), 'full');
    assert.match(step.run, /gh workflow run build-test-package\.yml --ref master -f tier="\$TIER" -f scheduled=true/);
    assert.match(step.run, /gh run list --workflow build-test-package\.yml --branch master --commit "\$head"/);
    assert.match(step.run, /startswith\(\\"CI \(\$TIER\)\\"\)/);
    assert.match(step.run, /select\(\.status != \\"completed\\" or \.conclusion == \\"success\\"\)/);
    assert.ok(step.run.indexOf('gh run list') < step.run.indexOf('gh workflow run'));
    assert.match(step.run, /if \[ "\$existing" -gt 0 \]; then[\s\S]*exit 0/);
    assert.equal(scheduler.jobs.dispatch.permissions.actions, 'write');
});

test('the CI workflow has no schedule of its own; a scheduled dispatch runs the skip check and queues on master', () => {
    assert.equal(entry.on.schedule, undefined);
    assert.equal(entry.on.workflow_dispatch.inputs.scheduled.type, 'boolean');
    const gate = entry.jobs.changes.steps.find((step) => step.id === 'gate');
    assert.equal(gate.if, '${{ inputs.scheduled }}');
    assert.equal(gate.env.EVENT, 'schedule');
    // A manual quick dispatch gets its own group; a scheduled one shares master's.
    assert.match(entry.concurrency.group, /inputs\.tier == 'quick' && !inputs\.scheduled && github\.run_id/);
});

test('the triggers carry the tier input and every event the mapping names', () => {
    assert.deepEqual(entry.on.workflow_dispatch.inputs.tier.options, ['quick', 'full']);
    assert.equal(entry.on.workflow_dispatch.inputs.tier.default, 'quick');
    assert.deepEqual(entry.on.release, { types: ['published'] });
    assert.ok('merge_group' in entry.on);
    assert.deepEqual(entry.on.push.branches, ['develop', 'hotfix/**', 'release/**']);
    assert.ok(entry.on.pull_request.types.includes('ready_for_review'));
    assert.equal(entry.on.pull_request.paths, undefined);
});

test('the changes job picks the tier and every later job reads it from the plan', () => {
    const steps = entry.jobs.changes.steps;
    const pick = steps.find((step) => step.id === 'tier');
    assert.equal(pick.run, 'node scripts/ci/test-tiers.js');
    assert.deepEqual(Object.keys(pick.env), ['EVENT', 'REF', 'INPUT_TIER']);
    assert.equal(entry.jobs.changes.outputs.tier, '${{ steps.tier.outputs.tier }}');
    for (const id of ['gate', 'classify']) assert.equal(steps.find((step) => step.id === id).env.TIER, '${{ steps.tier.outputs.tier }}', id);
});

test('concurrency: a PR cancels its older run, master and release runs finish', () => {
    assert.equal(entry.concurrency['cancel-in-progress'], "${{ github.ref != 'refs/heads/master' && github.event_name != 'release' }}");
    assert.match(entry.concurrency.group, /github\.event\.pull_request\.number \|\| github\.event_name == 'workflow_dispatch' && inputs\.tier == 'quick' && !inputs\.scheduled && github\.run_id \|\|/);
    assert.equal(entry.jobs.cypress.concurrency.group, '${{ needs.changes.outputs.cypress_group }}');
});

test('scheduled and manual master quick runs share a queue for the shard projection job', () => {
    const projection = entry.jobs['shard-projection'];
    assert.deepEqual(projection.concurrency, {
        group: 'master-quick-shard-projection',
        'cancel-in-progress': false,
        queue: 'max',
    });
    assert.ok(projection.steps.some((step) => step.run === 'node scripts/ci/split-timings.js shard-projection --open-issue'));
});

test('reusable workflows nest one level: no called workflow calls another', () => {
    const files = fs.readdirSync(dir).filter((file) => /\.ya?ml$/.test(file));
    const calls = (text) => [...text.matchAll(/uses: \.\/\.github\/workflows\/([\w.-]+)/g)].map((match) => match[1]);
    const called = new Set(files.flatMap((file) => calls(read(file))));
    assert.deepEqual([...called].filter((file) => file.startsWith('test-')).sort(), ['test-cypress.yml', 'test-full-only.yml']);
    for (const file of called) assert.deepEqual(calls(read(file)), [], `${file} calls a reusable workflow`);
    assert.deepEqual(calls(read('build-test-package.yml')).sort(), ['test-cypress.yml', 'test-full-only.yml']);
});

test('test-summary, the required check, is an unnamed job of the entry file that needs every group', () => {
    const summary = entry.jobs['test-summary'];
    assert.equal(summary.name, undefined);
    assert.deepEqual(summary.needs, ['build', 'changes', 'php-integration', 'smoke', 'cypress', 'full-only']);
    assert.equal(summary.if, "${{ !cancelled() && !startsWith(github.head_ref, 'locale/terms/') }}");
    assert.equal(summary.steps.at(-1).run, 'node scripts/ci/test-run-summary.js check');
});

test('shard-projection can run with skipped ancestors after a successful master quick run', () => {
    const projection = entry.jobs['shard-projection'];
    assert.deepEqual(projection.needs, ['changes', 'cypress', 'test-summary']);
    assert.equal(
        projection.if,
        "${{ !cancelled() && needs.changes.outputs.tier == 'quick' && github.ref == 'refs/heads/master' && needs.cypress.result == 'success' && needs.test-summary.result == 'success' }}",
    );
});

test('smoke runs before the lane: its own job, outside the concurrency group, and cypress needs it', () => {
    const smoke = entry.jobs.smoke;
    assert.equal(smoke.name, 'Smoke (root, PHP 8.4)');
    assert.equal(smoke.concurrency, undefined);
    assert.equal(smoke.uses, undefined);
    assert.deepEqual(smoke.needs, ['build', 'changes']);
    assert.equal(smoke.if, entry.jobs.cypress.if);
    assert.ok(entry.jobs.cypress.needs.includes('smoke'));
    assert.ok(entry.jobs.cypress.concurrency);
    assert.equal(cypress.jobs['test-smoke-root'], undefined);
    assert.deepEqual(Object.keys(cypress.jobs).sort(), ['suite', 'test-new-system']);
    for (const job of Object.values(cypress.jobs)) assert.equal(job.needs, undefined);
});

// A job its if: skips is skipped before its matrix expands, so GitHub shows the raw name
// expression. Conditions that skip only a cancelled run do not count.
function matrixNamedSkippableJobs(workflow) {
    return Object.entries(workflow.jobs ?? {})
        .filter(([, job]) => job.strategy?.matrix && /matrix\./.test(job.name ?? '')
            && job.if !== undefined && !/^\$\{\{ !cancelled\(\) \}\}$|^\$\{\{ always\(\) \}\}$/.test(String(job.if).trim()))
        .map(([id]) => id);
}

test('no job that its if: can skip names itself from the matrix', () => {
    const quickCypressOnMaster = YAML.parse(`jobs:
  test-admin-ui-root:
    name: Admin UI / root / PHP \${{ matrix.php-version }} / shard \${{ matrix.shard }}
    if: \${{ inputs.admin_specs != '' }}
    strategy:
      matrix:
        php-version: ['8.4']
        shard: [0, 1]
`);
    assert.deepEqual(matrixNamedSkippableJobs(quickCypressOnMaster), ['test-admin-ui-root']);
    for (const file of fs.readdirSync(dir).filter((name) => /\.ya?ml$/.test(name))) {
        assert.deepEqual(matrixNamedSkippableJobs(parse(file)), [], file);
    }
});

test('the PR security job and the weekly scan run the same Semgrep and CodeQL steps', () => {
    const scan = (file) => fs.readFileSync(path.join(__dirname, '../../.github/workflows', file), 'utf8').match(/semgrep scan \\\n[\s\S]*?category: \/language:javascript-typescript/)[0].replace(/^ +if: .*\n/gm, '');
    assert.equal(scan('build-test-package.yml'), scan('security-analysis.yml'));
});

test('the PR security job skips CodeQL unless run_codeql is set, and on drafts', () => {
    const workflow = YAML.parse(fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8'));
    const steps = Object.values(workflow.jobs).flatMap((job) => job.steps || []);
    const guard = "${{ needs.changes.outputs.run_codeql == 'true' && (github.event_name != 'pull_request' || !github.event.pull_request.draft) }}";
    for (const name of ['Initialize CodeQL (JavaScript/TypeScript)', 'Run CodeQL']) {
        assert.equal(steps.find((step) => step.name === name)?.if, guard);
    }
});

test('the tier workflows request no permission a fork or bot pull request token cannot grant', () => {
    const writes = [];
    for (const file of ['build-test-package.yml', 'test-cypress.yml', 'test-full-only.yml']) {
        const wf = parse(file);
        const blocks = [['workflow', wf.permissions], ...Object.entries(wf.jobs).map(([id, job]) => [id, job.permissions])];
        for (const [where, perms] of blocks) {
            for (const [scope, level] of Object.entries(perms ?? {})) {
                if (level === 'write') writes.push(`${file} ${where}: ${scope}`);
            }
        }
    }
    const allowed = ['build-test-package.yml semgrep: security-events', 'build-test-package.yml shard-projection: issues'];
    assert.deepEqual(writes.filter((w) => !allowed.includes(w)), []);
});

test('the release preflight job is read-only and never blocks the full tier', () => {
    const job = parse('test-full-only.yml').jobs['release-preflight'];
    assert.equal(job['continue-on-error'], true);
    assert.deepEqual(job.permissions, { contents: 'read' });
    assert.ok(job.steps.some((step) => step.run === 'npm run release:preflight'));
});

test('the bot terms PR branch skips the workflows it cannot start; human branches still run', () => {
    const guard = "${{ !startsWith(github.head_ref, 'locale/terms/') }}";
    assert.equal(entry.jobs.changes.if, guard);
    assert.equal(parse('locale-check.yml').jobs.check.if, guard);
    assert.equal(parse('locale-terms-guard.yml').jobs['terms-guard'].if, guard);
    const skips = (head) => head.startsWith('locale/terms/');
    for (const head of ['', 'fix/x', 'locale/translate/7.9.3-1', 'feature/locale-terms']) assert.equal(skips(head), false);
    assert.equal(skips('locale/terms/7.9.3'), true);
});
