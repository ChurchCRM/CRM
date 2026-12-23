const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { suites, shardCount, cypressGroup, requiredGroups, TIERS, ALL_STAFF, ALL_ADMIN } = require('../../scripts/ci/test-tiers');

const read = (file) => fs.readFileSync(path.join(__dirname, '../../.github/workflows', file), 'utf8');
const job = (workflow, id) => workflow.split(`\n  ${id}:\n`)[1].split(/\n  \S/)[0];
const names = (cells) => cells.map((cell) => cell.name);
const quickCells = [
    'API / root / PHP 8.4 / shard 0',
    'Admin UI / root / PHP 8.4 / shard 0',
    'Admin UI / root / PHP 8.4 / shard 1',
    'Staff UI / root / PHP 8.4 / shard 0',
    'Staff UI / root / PHP 8.4 / shard 1',
    'Staff UI / root / PHP 8.4 / shard 2',
    'Staff UI / root / PHP 8.4 / shard 3',
];
const php85 = (deployment) => [
    `Smoke / ${deployment} / PHP 8.5 / shard 0`,
    `API / ${deployment} / PHP 8.5 / shard 0`,
    `Admin UI / ${deployment} / PHP 8.5 / shard 0`,
    `Admin UI / ${deployment} / PHP 8.5 / shard 1`,
    `Staff UI / ${deployment} / PHP 8.5 / shard 0`,
    `Staff UI / ${deployment} / PHP 8.5 / shard 1`,
    `Staff UI / ${deployment} / PHP 8.5 / shard 2`,
    `Staff UI / ${deployment} / PHP 8.5 / shard 3`,
];

test('pr and quick run the PHP 8.4 root suite; full adds PHP 8.5 under /churchcrm only', () => {
    assert.deepEqual(names(suites('pr')), quickCells);
    assert.deepEqual(names(suites('quick')), quickCells);
    assert.deepEqual(names(suites('full')), [...quickCells, ...php85('subdir')]);
    assert.deepEqual(TIERS.full.images, ['8.4', '8.5']);
    for (const tier of ['pr', 'quick']) {
        assert.deepEqual(TIERS[tier].images, ['8.4'], tier);
        assert.equal(TIERS[tier].fullOnly, false, tier);
    }
    assert.equal(TIERS.full.fullOnly, true);
    assert.deepEqual(requiredGroups('pr'), ['build', 'php-integration', 'cypress']);
    assert.deepEqual(requiredGroups('quick'), ['build', 'php-integration', 'cypress']);
    assert.deepEqual(requiredGroups('full'), ['build', 'php-integration', 'cypress', 'full-only']);
    assert.throws(() => suites('nightly'), /unknown CI tier/);
});

test('every cell names its shard, config and specs; the pull request selection narrows the UI groups', () => {
    const api = suites('quick')[0];
    assert.deepEqual(api, {
        name: 'API / root / PHP 8.4 / shard 0', test: 'api-shard-0', config: 'cypress/configs/docker-api.config.ts',
        spec: 'cypress/e2e/api/**/*.spec.js', total: 1, index: '0', php: '8.4', deployment: 'root',
    });
    const full = suites('full');
    assert.equal(full.find((cell) => cell.name === 'Smoke / subdir / PHP 8.5 / shard 0').test, 'smoke');
    assert.ok(full.filter((cell) => cell.name.startsWith('Staff UI')).every((cell) => cell.spec === ALL_STAFF && cell.total === 4));
    assert.ok(full.filter((cell) => cell.name.startsWith('Admin UI')).every((cell) => cell.spec === ALL_ADMIN && cell.total === 2));

    const narrowed = suites('pr', { staff: 'cypress/e2e/ui/finance/a.spec.js', admin: '' });
    assert.deepEqual(names(narrowed), quickCells.filter((name) => !name.startsWith('Admin UI')));
    assert.ok(narrowed.filter((cell) => cell.name.startsWith('Staff UI')).every((cell) => cell.spec === 'cypress/e2e/ui/finance/a.spec.js'));
    assert.deepEqual(names(suites('pr', { staff: '', admin: '' })), ['API / root / PHP 8.4 / shard 0']);
});

test('a pull request sizes its UI shards and can drop the API group', () => {
    const cells = suites('pr', { staff: 'cypress/e2e/ui/kiosk/a.spec.js', admin: '', api: false, shards: { staff: 1 } });
    assert.deepEqual(names(cells), ['Staff UI / root / PHP 8.4 / shard 0']);
    assert.equal(cells[0].total, 1);
    assert.deepEqual(names(suites('pr', { shards: { staff: 2, admin: 1 } })), [
        'API / root / PHP 8.4 / shard 0', 'Admin UI / root / PHP 8.4 / shard 0', 'Staff UI / root / PHP 8.4 / shard 0', 'Staff UI / root / PHP 8.4 / shard 1',
    ]);
});

test('shards are ceil(selected minutes / 20), at least 1 and at most the group maximum', () => {
    const min = 60000;
    const durations = [{ spec: 'a', duration: 5 * min }, { spec: 'b', duration: 30 * min }, { spec: 'c', duration: 55 * min }];
    assert.equal(shardCount(['a'], durations, 4), 1);
    assert.equal(shardCount(['a', 'b'], durations, 4), 2);
    assert.equal(shardCount(['a', 'b', 'c'], durations, 4), 4);
    assert.equal(shardCount(['b', 'c'], durations, 2), 2);
    assert.equal(shardCount([], durations, 4), 1);
    // An unknown spec counts as the average (30 minutes).
    assert.equal(shardCount(['new-1'], durations, 4), 2);
    assert.equal(shardCount(['new-1', 'new-2'], durations, 4), 3);
});

test('pull requests share two Cypress lanes, master quick runs have their own, a full run never waits', () => {
    assert.deepEqual(['7', '8'].map((runNumber) => cypressGroup('pr', { runNumber })), ['quick-cypress-lane-1', 'quick-cypress-lane-0']);
    assert.deepEqual(['7', '8'].map((runNumber) => cypressGroup('pr', { runNumber, uiScope: 'all', prNumber: '42' })), ['quick-cypress-lane-1', 'quick-cypress-lane-0']);
    for (const uiScope of ['areas', 'none']) assert.equal(cypressGroup('pr', { runNumber: '7', uiScope, prNumber: '42' }), 'pr-cypress-42', uiScope);
    assert.equal(cypressGroup('quick', { ref: 'refs/heads/develop', runNumber: '7', uiScope: 'all' }), 'quick-cypress-lane-1');
    assert.equal(cypressGroup('quick', { ref: 'refs/heads/master', runNumber: '7' }), 'quick-cypress-master');
    assert.equal(cypressGroup('quick', { ref: 'refs/heads/develop', runNumber: '7' }), 'quick-cypress-lane-1');
    assert.equal(cypressGroup('full', { ref: 'refs/heads/master', runId: '99' }), 'full-cypress-99');
});

test('each trigger workflow calls the pipeline with its tier', () => {
    for (const [file, tier] of [['pr-ci.yml', 'pr'], ['build-test-package.yml', 'quick'], ['build-test-full.yml', 'full']]) {
        const pipeline = job(read(file), 'pipeline');
        assert.match(pipeline, /uses: \.\/\.github\/workflows\/test-pipeline\.yml\n\s+with:\n\s+tier: (\w+)/, file);
        assert.equal(pipeline.match(/tier: (\w+)/)[1], tier, file);
    }
    const pr = read('pr-ci.yml');
    assert.match(pr, /\n  pull_request:\n/);
    assert.doesNotMatch(read('build-test-package.yml'), /\n  pull_request:\n/);
});

test('the pipeline runs the tier plan as data: one Cypress matrix and one full-only job', () => {
    const pipeline = read('test-pipeline.yml');
    assert.match(job(pipeline, 'changes'), /TIER: \$\{\{ inputs\.tier \}\}/);
    const cypress = job(pipeline, 'cypress');
    assert.match(cypress, /uses: \.\/\.github\/workflows\/test-cypress\.yml/);
    assert.match(cypress, /suites: \$\{\{ needs\.changes\.outputs\.suites \}\}/);
    assert.match(cypress, /group: \$\{\{ needs\.changes\.outputs\.cypress_group \}\}/);
    const fullOnly = job(pipeline, 'full-only');
    assert.match(fullOnly, /if: \$\{\{ needs\.changes\.outputs\.run_full_only == 'true' \}\}/);
    assert.match(fullOnly, /uses: \.\/\.github\/workflows\/test-full-only\.yml/);
    assert.match(job(pipeline, 'build'), /IMAGES: \$\{\{ needs\.changes\.outputs\.images \}\}/);
    assert.match(job(pipeline, 'summary'), /REQUIRED_GROUPS: \$\{\{ needs\.changes\.outputs\.required_groups \}\}/);

    const groups = read('test-cypress.yml');
    const suite = job(groups, 'suite');
    assert.match(suite, /include: \$\{\{ fromJSON\(inputs\.suites\) \}\}/);
    assert.match(suite, /max-parallel: \$\{\{ inputs\.max-parallel \}\}/);
    assert.match(job(groups, 'test-smoke-root'), /php-version: '8\.4'\n\s+deployment: root/);

    const extras = read('test-full-only.yml');
    for (const id of ['test-new-system', 'test-new-system-subdir', 'test-locale-root', 'test-locale-subdir', 'upgrade-mysql', 'upgrade-mariadb', 'tier-journey-mysql', 'tier-journey-mariadb']) {
        assert.ok(extras.includes(`\n  ${id}:\n`), id);
    }
    assert.doesNotMatch(extras, /full-build-/);
});
