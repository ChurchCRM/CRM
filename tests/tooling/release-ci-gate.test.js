const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { releaseGate } = require('../../scripts/release/release-ci-gate');

const sha = 'a'.repeat(40);
const repo = 'ChurchCRM/CRM';
const quick = [
    'build', 'test-summary', 'PHP 8.4 integration (MySQL 8.4, MariaDB 11.8)',
    'cypress / API / root', 'cypress / Admin UI / root', 'cypress / Staff UI / root', 'cypress / Setup wizard / root',
].map(name => ({ name, conclusion: 'success' }));
const full = ['PHP 8.4 and 8.5 images', 'full-summary'].map(name => ({ name, conclusion: 'success' }));
const artifact = { name: 'ChurchCRM-7.9.2', expired: false };
const run = (id, overrides = {}) => ({ id, head_sha: sha, status: 'completed', conclusion: 'success', event: 'schedule', ...overrides });

function fixture({ quickRuns = [run(1)], fullRuns = [run(2)], jobs = { 1: quick, 2: full }, artifacts = { 1: [artifact] } } = {}) {
    return (endpoint, key) => {
        if (key === 'workflow_runs') {
            assert.match(endpoint, new RegExp('head_sha=' + sha));
            return endpoint.includes('build-test-package.yml') ? quickRuns : fullRuns;
        }
        const id = endpoint.match(/runs\/(\d+)\//)[1];
        return (key === 'jobs' ? jobs[id] : artifacts[id]) ?? [];
    };
}

test('requires the exact SHA and a passing pair with an available ZIP', () => {
    assert.deepEqual(releaseGate(repo, sha, fixture()), {
        commit: sha, quick: { id: 1, artifact: artifact.name }, full: { id: 2 },
    });
    assert.throws(() => releaseGate(repo, 'main', fixture()), /40-character/);
});

test('ignores wrong SHA, pull request, failed, pending and skipped runs', () => {
    const quickRuns = [
        run(3, { head_sha: 'b'.repeat(40) }),
        run(4, { event: 'pull_request' }),
        run(5, { conclusion: 'failure' }),
        run(6, { status: 'in_progress' }),
        ...Array.from({ length: 25 }, (_, i) => run(100 + i)),
        run(1),
    ];
    assert.equal(releaseGate(repo, sha, fixture({ quickRuns })).quick.id, 1);
});

test('rejects a green quick run whose required jobs skipped', () => {
    const skipped = quick.map(job => job.name === 'build' ? { ...job, conclusion: 'skipped' } : job);
    assert.throws(() => releaseGate(repo, sha, fixture({ jobs: { 1: skipped, 2: full } })), /build-test-package/);
});

test('rejects artifact-free or expired quick runs', () => {
    for (const artifacts of [{}, { 1: [{ ...artifact, expired: true }] }]) {
        assert.throws(() => releaseGate(repo, sha, fixture({ artifacts })), /valid release artifact/);
    }
});

test('accepts a quick run whose PR-only smoke tripwire skipped', () => {
    const jobs = [...quick, { name: 'cypress / Smoke failed, cancel the run', conclusion: 'skipped' }];
    assert.equal(releaseGate(repo, sha, fixture({ jobs: { 1: jobs, 2: full } })).quick.id, 1);
    const suiteSkipped = quick.map(job => job.name.startsWith('cypress / Staff UI') ? { ...job, conclusion: 'skipped' } : job);
    assert.throws(() => releaseGate(repo, sha, fixture({ jobs: { 1: suiteSkipped, 2: full } })), /build-test-package/);
});

test('rejects absent, failed, or skipped full CI', () => {
    assert.throws(() => releaseGate(repo, sha, fixture({ fullRuns: [] })), /build-test-full/);
    assert.throws(() => releaseGate(repo, sha, fixture({ fullRuns: [run(2, { conclusion: 'failure' })] })), /build-test-full/);
    assert.throws(() => releaseGate(repo, sha, fixture({ jobs: { 1: quick, 2: [{ name: 'full-summary', conclusion: 'success' }] } })), /build-test-full/);
});

test('workflow uses the explicit release SHA and selected artifact', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/release-publish.yml'), 'utf8');
    assert.match(workflow, /release_sha:\n[^\n]+\n\s+required: true/);
    assert.match(workflow, /COMMIT: \$\{\{ inputs\.release_sha \}\}/);
    assert.match(workflow, /run: node scripts\/release\/release-ci-gate\.js/);
    assert.match(workflow, /ARTIFACT: \$\{\{ steps\.run\.outputs\.artifact \}\}/);
    assert.match(workflow, /--name "\$ARTIFACT"/);
    assert.doesNotMatch(workflow, /gh workflow run/);
});
