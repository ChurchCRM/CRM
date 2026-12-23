const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { releaseGate, REQUIRED_JOBS, REQUIRED_PREFIXES } = require('../../scripts/release/release-ci-gate');

const sha = 'a'.repeat(40);
const repo = 'ChurchCRM/CRM';
const full = [...REQUIRED_JOBS, ...REQUIRED_PREFIXES.map(prefix => `${prefix} job`)]
    .map(name => ({ name, conclusion: 'success' }));
const artifact = { name: 'ChurchCRM-7.9.2', expired: false };
const run = (id, overrides = {}) => ({ id, head_sha: sha, status: 'completed', conclusion: 'success', event: 'schedule', ...overrides });

function fixture({ fullRuns = [run(2)], quickRuns = [run(1)], jobs = { 2: full }, artifacts = { 2: [artifact] } } = {}) {
    const asked = [];
    const getPages = (endpoint, key) => {
        if (key === 'workflow_runs') {
            asked.push(endpoint);
            assert.match(endpoint, new RegExp('head_sha=' + sha));
            return endpoint.includes('build-test-full.yml') ? fullRuns : quickRuns;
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
    assert.deepEqual(getPages.asked.map(endpoint => endpoint.split('/runs?')[0]), [`repos/${repo}/actions/workflows/build-test-full.yml`]);
    assert.throws(() => releaseGate(repo, 'main', fixture()), /40-character/);
});

test('a green quick run never stands in for the full run', () => {
    const jobs = { 1: full, 2: full };
    const artifacts = { 1: [artifact] };
    assert.throws(() => releaseGate(repo, sha, fixture({ fullRuns: [], jobs, artifacts })), /build-test-full/);
    assert.throws(() => releaseGate(repo, sha, fixture({ jobs, artifacts })), /valid release artifact/);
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
    assert.equal(releaseGate(repo, sha, fixture({ fullRuns })).full.id, 2);
});

test('rejects a full run that skipped a required group, such as a scheduled run master had already passed', () => {
    const skippedBuild = full.map(job => job.name === 'pipeline / build' ? { ...job, conclusion: 'skipped' } : job);
    assert.throws(() => releaseGate(repo, sha, fixture({ jobs: { 2: skippedBuild } })), /build-test-full/);
    for (const prefix of ['pipeline / cypress / Staff UI / subdir / PHP 8.5', 'pipeline / full-only / MariaDB tier journey', 'pipeline / cypress / Setup wizard']) {
        const missing = full.filter(job => !job.name.startsWith(prefix));
        assert.throws(() => releaseGate(repo, sha, fixture({ jobs: { 2: missing } })), /build-test-full/, prefix);
    }
    assert.throws(() => releaseGate(repo, sha, fixture({ jobs: { 2: [{ name: 'full-summary', conclusion: 'success' }] } })), /build-test-full/);
});

test('accepts a run whose PR-only smoke tripwire skipped, and requires the quick suite inside the full tier', () => {
    const jobs = [...full, { name: 'pipeline / cypress / Smoke failed, cancel the run', conclusion: 'skipped' }];
    assert.equal(releaseGate(repo, sha, fixture({ jobs: { 2: jobs } })).full.id, 2);
    for (const quickGroup of ['Smoke / root / PHP 8.4', 'API / root / PHP 8.4', 'Admin UI / root / PHP 8.4', 'Staff UI / root / PHP 8.4']) {
        assert.ok(REQUIRED_PREFIXES.some(prefix => prefix.startsWith(`pipeline / cypress / ${quickGroup}`)), quickGroup);
    }
});

test('rejects artifact-free or expired runs', () => {
    for (const artifacts of [{}, { 2: [{ ...artifact, expired: true }] }]) {
        assert.throws(() => releaseGate(repo, sha, fixture({ artifacts })), /valid release artifact/);
    }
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
