const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {
    releaseGate,
    REQUIRED_JOBS,
    REQUIRED_PREFIXES,
    UPGRADE_JOBS,
    HISTORICAL_UPGRADE_PREFIXES,
} = require('../../scripts/release/release-ci-gate');

const sha = 'a'.repeat(40);
const repo = 'ChurchCRM/CRM';
const full = [...REQUIRED_JOBS, ...REQUIRED_PREFIXES.map(prefix => `${prefix} job`)]
    .map(name => ({ name, conclusion: 'success' }));
const artifact = { name: 'ChurchCRM-7.9.2', expired: false };
const run = (id, overrides = {}) => ({ id, head_sha: sha, status: 'completed', conclusion: 'success', event: 'schedule', display_title: 'CI (full) · master', ...overrides });

function fixture({ runs = [run(2)], jobs = { 2: full }, artifacts = { 2: [artifact] } } = {}) {
    const asked = [];
    const getPages = (endpoint, key) => {
        if (key === 'workflow_runs') {
            asked.push(endpoint);
            assert.match(endpoint, new RegExp('head_sha=' + sha));
            return runs;
        }
        const id = endpoint.match(/runs\/(\d+)\//)[1];
        return (key === 'jobs' ? jobs[id] : artifacts[id]) ?? [];
    };
    getPages.asked = asked;
    return getPages;
}

test('one green full run with its ZIP on the exact SHA is the whole gate', () => {
    const getPages = fixture();
    assert.deepEqual(releaseGate(repo, sha, getPages), { commit: sha, full: { id: 2, artifact: artifact.name } });
    assert.deepEqual(getPages.asked.map(endpoint => endpoint.split('/runs?')[0]), [`repos/${repo}/actions/workflows/build-test-package.yml`]);
    assert.throws(() => releaseGate(repo, 'main', fixture()), /40-character/);
});

test('only a full-tier run counts, even with every job and the ZIP', () => {
    for (const display_title of ['CI (quick) · master', 'CI (pr) · fix/x', 'CI: build, test and package (full suite)']) {
        assert.throws(() => releaseGate(repo, sha, fixture({ runs: [run(2, { display_title })] })), /full-tier/, display_title);
    }
    assert.throws(() => releaseGate(repo, sha, fixture({ runs: [] })), /full-tier build-test-package\.yml/);
});

test('ignores wrong SHA, pull request, failed and pending runs', () => {
    const fullRuns = [
        run(3, { head_sha: 'b'.repeat(40) }),
        run(4, { event: 'pull_request' }),
        run(5, { conclusion: 'failure' }),
        run(6, { status: 'in_progress' }),
        ...Array.from({ length: 25 }, (_, i) => run(100 + i)),
        run(2),
    ];
    assert.equal(releaseGate(repo, sha, fixture({ runs: fullRuns })).full.id, 2);
});

test('rejects a full run that skipped a required group, such as a scheduled run master had already passed', () => {
    const skippedBuild = full.map(job => job.name === 'build' ? { ...job, conclusion: 'skipped' } : job);
    assert.throws(() => releaseGate(repo, sha, fixture({ jobs: { 2: skippedBuild } })), /full-tier/);
    for (const prefix of ['E2E testing / Staff UI shard 0 (subdir, PHP 8.5)', 'full-only / MariaDB tier journey', 'E2E testing / Setup wizard', 'test-summary']) {
        const missing = full.filter(job => !job.name.startsWith(prefix));
        assert.throws(() => releaseGate(repo, sha, fixture({ jobs: { 2: missing } })), /full-tier/, prefix);
    }
});

test('job names are one nesting level deep, as GitHub shows a called workflow\'s jobs', () => {
    // "caller job / job": the entry's cypress and full-only jobs call one workflow each.
    const names = [...REQUIRED_JOBS, ...REQUIRED_PREFIXES];
    assert.ok(names.every(name => !name.startsWith('pipeline /') && name.split(' / ').length <= 6), names.join('\n'));
    for (const quickGroup of ['API shard 0 (root, PHP 8.4)', 'Admin UI shard 1 (root, PHP 8.4)', 'Staff UI shard 3 (root, PHP 8.4)']) {
        assert.ok(REQUIRED_JOBS.includes(`E2E testing / ${quickGroup}`), quickGroup);
    }
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/test-cypress.yml'), 'utf8');
    assert.match(workflow, /\n    name: Setup wizard \(new system, PHP 8\.4\)\n/);
    assert.match(workflow, /\n    name: \$\{\{ matrix\.name \}\}\n/);
    const entry = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    assert.match(entry, /\n  smoke:\n    name: Smoke \(root, PHP 8\.4\)\n/);
    assert.match(entry.split('\n  cypress:\n')[1], /^    name: E2E testing\n/);
    for (const id of ['full-only', 'build', 'test-summary']) {
        assert.doesNotMatch(entry.split(`\n  ${id}:\n`)[1].split(/\n  \S/)[0], /^    name:/m, id);
    }
});

test('rejects artifact-free or expired runs', () => {
    for (const artifacts of [{}, { 2: [{ ...artifact, expired: true }] }]) {
        assert.throws(() => releaseGate(repo, sha, fixture({ artifacts })), /valid release artifact/);
    }
});

test('accepts legacy nested smoke job name (#14307) and complete historical upgrade matrix (#14342)', () => {
    const legacySmoke = full.map(job =>
        job.name === 'Smoke (root, PHP 8.4)' ? { ...job, name: 'E2E testing / Smoke (root, PHP 8.4)' } : job);
    assert.equal(releaseGate(repo, sha, fixture({ jobs: { 2: legacySmoke } })).full.id, 2);

    const withoutAggregateUpgrades = legacySmoke.filter(job => !UPGRADE_JOBS.includes(job.name));
    const historicalUpgrades = [
        ...withoutAggregateUpgrades,
        ...HISTORICAL_UPGRADE_PREFIXES.map(prefix => ({ name: `${prefix} 8.0, php: 8.4)`, conclusion: 'success' })),
    ];
    assert.equal(releaseGate(repo, sha, fixture({ jobs: { 2: historicalUpgrades } })).full.id, 2);

    // Partial historical upgrade set must still fail.
    const partialHistorical = historicalUpgrades.slice(0, -1);
    assert.throws(() => releaseGate(repo, sha, fixture({ jobs: { 2: partialHistorical } })), /full-tier/);
});

test('workflow uses the explicit release SHA and the full run\'s artifact', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/release-publish.yml'), 'utf8');
    assert.match(workflow, /release_sha:\n[^\n]+\n\s+required: true/);
    assert.match(workflow, /COMMIT: \$\{\{ inputs\.release_sha \}\}/);
    assert.match(workflow, /run: node scripts\/release\/release-ci-gate\.js/);
    assert.match(workflow, /sparse-checkout: \|\n\s+scripts\/release\/release-ci-gate\.js\n\s+scripts\/ci\/test-tiers\.js\n/);
    assert.match(workflow, /ARTIFACT: \$\{\{ steps\.run\.outputs\.artifact \}\}/);
    assert.match(workflow, /--name "\$ARTIFACT"/);
    assert.doesNotMatch(workflow, /gh workflow run|full_id/);
});
