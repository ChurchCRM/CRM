const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { releaseGate } = require('../../scripts/release/release-ci-gate');

const sha = 'a'.repeat(40);
const repo = 'ChurchCRM/CRM';
const artifact = { name: 'ChurchCRM-7.9.2', expired: false };
const run = (id, overrides = {}) => ({ id, head_sha: sha, status: 'completed', conclusion: 'success', event: 'schedule', display_title: 'CI (full) · master', ...overrides });

function fixture({ runs = [run(2)], artifacts = { 2: [artifact] } } = {}) {
    const asked = [];
    const askedKeys = [];
    const getPages = (endpoint, key) => {
        askedKeys.push(key);
        if (key === 'workflow_runs') {
            asked.push(endpoint);
            assert.match(endpoint, new RegExp('head_sha=' + sha));
            return runs;
        }
        // The gate judges the run itself; it never inspects the run's jobs.
        assert.notEqual(key, 'jobs');
        const id = endpoint.match(/runs\/(\d+)\//)[1];
        return artifacts[id] ?? [];
    };
    getPages.asked = asked;
    getPages.askedKeys = askedKeys;
    return getPages;
}

test('one green full run with its ZIP on the exact SHA is the whole gate', () => {
    const getPages = fixture();
    assert.deepEqual(releaseGate(repo, sha, getPages), { commit: sha, full: { id: 2, artifact: artifact.name } });
    assert.deepEqual(getPages.asked.map(endpoint => endpoint.split('/runs?')[0]), [`repos/${repo}/actions/workflows/build-test-package.yml`]);
    assert.throws(() => releaseGate(repo, 'main', fixture()), /40-character/);
});

test('a green full run passes whatever its jobs are called', () => {
    // No fixture jobs exist to consult: every test here runs against a
    // getPages that fails if the gate asks for a run's jobs, so a pass can
    // only rest on the run itself, never on job names.
    const getPages = fixture({ runs: [run(2)] });
    assert.equal(releaseGate(repo, sha, getPages).full.id, 2);
    assert.deepEqual(getPages.askedKeys, ['workflow_runs', 'artifacts']);
});

test('only a full-tier run counts, even with the ZIP', () => {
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
