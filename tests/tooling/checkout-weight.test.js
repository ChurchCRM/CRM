const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const workflows = path.join(__dirname, '../../.github/workflows');
const read = (file) => fs.readFileSync(path.join(workflows, file), 'utf8');

function job(file, name) {
    const text = read(file);
    const start = text.indexOf(`\n  ${name}:\n`);
    assert.notEqual(start, -1, `${file} has job ${name}`);
    const rest = text.slice(start + 1);
    const next = rest.slice(1).search(/\n  [A-Za-z0-9_-]+:\n/);
    return next === -1 ? rest : rest.slice(0, next + 1);
}

function sparsePaths(block) {
    const lines = block.split('\n');
    const at = lines.findIndex((line) => line.includes('sparse-checkout:'));
    assert.notEqual(at, -1, 'job narrows its checkout');
    const indent = lines[at].search(/\S/);
    const inline = lines[at].split('sparse-checkout:')[1].trim();
    if (inline !== '|') {
        return [inline];
    }
    const paths = [];
    for (const line of lines.slice(at + 1)) {
        if (line.search(/\S/) <= indent) {
            break;
        }
        paths.push(line.trim());
    }
    return paths.sort();
}

const sparse = [
    ['branch-cleanup.yml', 'delete-branches', ['scripts/maintainer']],
    ['dependabot-review.yml', 'fact-check', ['.github/actions', 'scripts/maintainer']],
    ['issue-management.yml', 'security-guard', ['.github/issue-comments']],
    ['weekly-issue-metrics.yml', 'report', ['.github/actions', 'scripts/maintainer']],
    ['docker-release-check.yml', 'upgrade', ['docker', 'tests/docker']],
    ['docker-compose-check.yml', 'compose', ['docker', 'tests/docker']],
    ['release-bookkeeping.yml', 'manage-milestones', ['scripts/release']],
    ['release-bookkeeping.yml', 'docs-release', ['scripts/release']],
    ['release-publish.yml', 'notify_docs', ['scripts/release']],
    ['build-test-package.yml', 'changes', ['.github/workflows', 'cypress/e2e', 'scripts/ci']],
    ['build-test-package.yml', 'test-summary', ['.github/actions', 'cypress/e2e', 'scripts/ci']],
];

for (const [file, name, paths] of sparse) {
    test(`${file} ${name} checks out only ${paths.join(', ')}`, () => {
        assert.deepEqual(sparsePaths(job(file, name)), paths);
    });
}

test('jobs that push or build the whole tree keep a full working tree', () => {
    assert.doesNotMatch(job('release-bookkeeping.yml', 'publish-summary'), /sparse-checkout/);
    assert.doesNotMatch(job('docker-release-check.yml', 'production'), /sparse-checkout/);
    assert.doesNotMatch(job('docs.yml', 'specs-pr'), /sparse-checkout|persist-credentials/);
});

test('the terms report keeps full commit history without file contents', () => {
    const text = read('locale-generate-terms.yml');
    assert.match(text, /fetch-depth: 0\n\s+# [^\n]+\n\s+filter: blob:none/);
});

test('the retry action forwards sparse paths and a blobless filter to every attempt', () => {
    const action = fs.readFileSync(path.join(__dirname, '../../.github/actions/checkout-with-retry/action.yml'), 'utf8');
    assert.equal(action.match(/sparse-checkout: \$\{\{ inputs\.sparse-checkout \}\}/g).length, 3);
    assert.equal(action.match(/filter: \$\{\{ inputs\.sparse-checkout != '' && 'blob:none' \|\| '' \}\}/g).length, 3);
});

test('the PR Semgrep job fetches full history so --baseline-commit can diff against the PR base', () => {
    const block = job('build-test-package.yml', 'semgrep');
    assert.match(block, /fetch-depth: 0/);
    assert.match(block, /--baseline-commit "\$BASE_SHA"/);
    assert.match(block, /continue-on-error: \$\{\{ github\.event_name != 'pull_request' \}\}/);
});

test('no checkout fetches tags or the full history without a stated reason', () => {
    for (const file of fs.readdirSync(workflows).filter((name) => name.endsWith('.yml'))) {
        const text = read(file);
        assert.doesNotMatch(text, /fetch-tags: true/, file);
        const deep = text.match(/fetch-depth: 0/g)?.length ?? 0;
        const reasons = new Set(['locale-generate-terms.yml', 'build-test-package.yml']);
        assert.equal(deep, reasons.has(file) ? 1 : 0, file);
    }
});
