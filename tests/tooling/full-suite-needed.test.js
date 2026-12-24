const test = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');
const { decide, globToRegExp, isActiveFull, isBaseline, isTestable, pushPatterns } = require('../../scripts/ci/full-suite-needed');

const patterns = pushPatterns(fs.readFileSync(path.join(__dirname, '..', '..', '.github', 'workflows', 'build-test-package.yml'), 'utf8'));
const NEW = 'b'.repeat(40);
const OLD = 'a'.repeat(40);
const scheduled = (changedFiles, extra = {}) => decide({ event: 'schedule', sha: NEW, lastSha: OLD, changedFiles, patterns, ...extra });

test('glob matching follows GitHub: ** crosses folders, * does not', () => {
    assert.ok(globToRegExp('**/*.md').test('src/a/b.md'));
    assert.ok(globToRegExp('**/*.md').test('README.md'));
    assert.ok(!globToRegExp('docs/*').test('docs/a/b'));
    assert.ok(globToRegExp('docs/**').test('docs/a/b'));
});

test('the push rules read from build-test-package.yml', () => {
    assert.ok(!isTestable('docs/design/x.md', patterns));
    assert.ok(!isTestable('.github/workflows/issue-management.yml', patterns));
    assert.ok(!isTestable('playwright/artifacts/manifest.json', patterns));
    assert.ok(isTestable('src/people/routes/family-editor.php', patterns));
    assert.ok(isTestable('cypress/e2e/ui/a.spec.js', patterns));
    assert.ok(isTestable('src/locale/i18n/de_DE.json', patterns), 'a push builds translations');
    assert.ok(!isTestable('.github/workflows/build-test-full.yml', patterns), 'a deleted workflow is not re-included');
    for (const file of ['build-test-package.yml', 'test-cypress.yml', 'test-full-only.yml', 'ci-schedule.yml']) {
        assert.ok(isTestable(`.github/workflows/${file}`, patterns), `a later pattern re-includes ${file}`);
    }
});

test('manual, release and push runs always run', () => {
    for (const event of ['workflow_dispatch', 'release', 'push']) {
        assert.strictEqual(decide({ event, sha: NEW, lastSha: NEW, changedFiles: [], patterns }).run, true);
    }
});

test('a scheduled run with no earlier green run runs', () => {
    assert.strictEqual(scheduled([], { lastSha: null }).run, true);
});

test('a scheduled run on a commit that already passed is skipped', () => {
    assert.strictEqual(scheduled([], { lastSha: NEW }).run, false);
});

test('a scheduled run skips when only ignorable files changed', () => {
    assert.strictEqual(scheduled(['docs/a.md', '.coderabbit.yaml', 'playwright/x.png']).run, false);
});

test('a scheduled run runs when one testable file changed', () => {
    const decision = scheduled(['docs/a.md', 'src/api/routes/cart.php']);
    assert.strictEqual(decision.run, true);
    assert.match(decision.reason, /src\/api\/routes\/cart\.php/);
});

test('an unlisted or very large change runs', () => {
    assert.strictEqual(scheduled(null).run, true);
    assert.strictEqual(scheduled(Array.from({ length: 300 }, (_, i) => `docs/${i}.md`)).run, true);
});

test('the baseline is the last green run of the same tier; a full run also covers quick; pull requests never count', () => {
    const run = (title, event = 'schedule') => ({ display_title: title, event });
    assert.ok(isBaseline(run('CI (full) · master'), 'full'));
    assert.ok(!isBaseline(run('CI (quick) · master'), 'full'));
    assert.ok(isBaseline(run('CI (quick) · master'), 'quick'));
    assert.ok(isBaseline(run('CI (full) · master'), 'quick'));
    assert.ok(!isBaseline(run('CI (pr) · x'), 'quick'));
    assert.ok(!isBaseline(run('CI (quick) · x', 'pull_request'), 'quick'));
    assert.ok(!isBaseline(run('CI: build, test and package (quick)'), 'quick'), 'a run from before the tier titles');
});

test('the push paths parse with the pull request branches beside them', () => {
    const text = 'on:\n  pull_request:\n    branches:\n      - \'hotfix/**\'\n  push:\n    paths:\n      - \'**\'\n      - \'!docs/**\'\n  release:\n    types: [published]\n';
    assert.deepEqual(pushPatterns(text), ['**', '!docs/**']);
});

test('the changes job can read the scheduled run history', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '..', '..', '.github', 'workflows', 'build-test-package.yml'), 'utf8');
    const changes = workflow.split('\n  changes:\n')[1].split(/\n  \S/)[0];
    assert.match(changes, /actions: read/);
});

test('a scheduled quick run skips while a full run is active; other runs do not', () => {
    const active = { tier: 'quick', fullActive: true };
    assert.strictEqual(scheduled(['src/api/routes/cart.php'], active).run, false);
    assert.strictEqual(scheduled(['src/api/routes/cart.php'], { tier: 'quick' }).run, true);
    assert.strictEqual(scheduled(['src/api/routes/cart.php'], { tier: 'full', fullActive: true }).run, true);
    assert.strictEqual(decide({ event: 'workflow_dispatch', sha: NEW, lastSha: OLD, changedFiles: [], patterns, tier: 'quick', fullActive: true }).run, true);
});

test('only a non-PR full-titled run counts as an active full', () => {
    assert.ok(isActiveFull({ event: 'schedule', display_title: 'CI (full) 2026-12-24' }));
    assert.ok(!isActiveFull({ event: 'schedule', display_title: 'CI (quick) x' }));
    assert.ok(!isActiveFull({ event: 'pull_request', display_title: 'CI (full) x' }));
});
