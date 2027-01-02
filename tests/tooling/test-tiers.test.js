const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { suites, shardCount, cypressGroup, requiredGroups, TIERS, ALL_STAFF, ALL_ADMIN } = require('../../scripts/ci/test-tiers');

const read = (file) => fs.readFileSync(path.join(__dirname, '../../.github/workflows', file), 'utf8');
const job = (workflow, id) => workflow.split(`\n  ${id}:\n`)[1].split(/\n  \S/)[0];
const names = (cells) => cells.map((cell) => cell.name);
const quickCells = [
    'API shard 0 (root, PHP 8.4)',
    'Admin UI shard 0 (root, PHP 8.4)',
    'Admin UI shard 1 (root, PHP 8.4)',
    'Staff UI shard 0 (root, PHP 8.4)',
    'Staff UI shard 1 (root, PHP 8.4)',
    'Staff UI shard 2 (root, PHP 8.4)',
    'Staff UI shard 3 (root, PHP 8.4)',
];
const php85 = (deployment) => [
    `Smoke shard 0 (${deployment}, PHP 8.5)`,
    `API shard 0 (${deployment}, PHP 8.5)`,
    `Admin UI shard 0 (${deployment}, PHP 8.5)`,
    `Admin UI shard 1 (${deployment}, PHP 8.5)`,
    `Staff UI shard 0 (${deployment}, PHP 8.5)`,
    `Staff UI shard 1 (${deployment}, PHP 8.5)`,
    `Staff UI shard 2 (${deployment}, PHP 8.5)`,
    `Staff UI shard 3 (${deployment}, PHP 8.5)`,
    `Live services shard 0 (${deployment}, PHP 8.5)`,
];

test('pr and quick run the PHP 8.4 root suite; full adds PHP 8.5 at the root and under /churchcrm', () => {
    assert.deepEqual(names(suites('pr')), quickCells);
    assert.deepEqual(names(suites('quick')), quickCells);
    assert.deepEqual(names(suites('full')), [...quickCells, ...php85('root'), ...php85('subdir')]);
    assert.deepEqual(TIERS.full.images, ['8.4', '8.5']);
    for (const tier of ['pr', 'quick']) {
        assert.deepEqual(TIERS[tier].images, ['8.4'], tier);
        assert.equal(TIERS[tier].fullOnly, false, tier);
    }
    assert.equal(TIERS.full.fullOnly, true);
    assert.deepEqual(requiredGroups('pr'), ['build', 'php-integration', 'smoke', 'cypress']);
    assert.deepEqual(requiredGroups('quick'), ['build', 'php-integration', 'smoke', 'cypress']);
    assert.deepEqual(requiredGroups('full'), ['build', 'php-integration', 'smoke', 'cypress', 'full-only']);
    assert.throws(() => suites('nightly'), /unknown CI tier/);
});

test('every cell names its shard, config and specs; the pull request selection narrows the UI groups', () => {
    const api = suites('quick')[0];
    assert.deepEqual(api, {
        name: 'API shard 0 (root, PHP 8.4)', test: 'api-shard-0', config: 'cypress/configs/docker-api.config.ts',
        spec: 'cypress/e2e/api/**/*.spec.js', total: 1, index: '0', php: '8.4', deployment: 'root',
    });
    const full = suites('full');
    assert.equal(full.find((cell) => cell.name === 'Smoke shard 0 (subdir, PHP 8.5)').test, 'smoke');
    assert.ok(full.filter((cell) => cell.name.startsWith('Staff UI')).every((cell) => cell.spec === ALL_STAFF && cell.total === 4));
    assert.ok(full.filter((cell) => cell.name.startsWith('Admin UI')).every((cell) => cell.spec === ALL_ADMIN && cell.total === 2));

    const narrowed = suites('pr', { staff: 'cypress/e2e/ui/finance/a.spec.js', admin: '' });
    assert.deepEqual(names(narrowed), quickCells.filter((name) => !name.startsWith('Admin UI')));
    assert.ok(narrowed.filter((cell) => cell.name.startsWith('Staff UI')).every((cell) => cell.spec === 'cypress/e2e/ui/finance/a.spec.js'));
    assert.deepEqual(names(suites('pr', { staff: '', admin: '' })), ['API shard 0 (root, PHP 8.4)']);
});

test('specs that call live services run on the full tier only, at the root and under /churchcrm', () => {
    const live = (tier) => suites(tier).filter((cell) => cell.spec.includes('cypress/e2e/full/'));
    assert.deepEqual([...live('pr'), ...live('quick')], []);
    assert.deepEqual(live('full').map((cell) => [cell.config, cell.spec, cell.deployment]), [
        ['cypress/configs/docker-full.config.ts', 'cypress/e2e/full/**/*.spec.js', 'root'],
        ['cypress/configs/docker-full.config.ts', 'cypress/e2e/full/**/*.spec.js', 'subdir'],
    ]);
});

test('a pull request sizes its UI shards and can drop the API group', () => {
    const cells = suites('pr', { staff: 'cypress/e2e/ui/kiosk/a.spec.js', admin: '', api: false, shards: { staff: 1 } });
    assert.deepEqual(names(cells), ['Staff UI shard 0 (root, PHP 8.4)']);
    assert.equal(cells[0].total, 1);
    assert.deepEqual(names(suites('pr', { shards: { staff: 2, admin: 1 } })), [
        'API shard 0 (root, PHP 8.4)', 'Admin UI shard 0 (root, PHP 8.4)', 'Staff UI shard 0 (root, PHP 8.4)', 'Staff UI shard 1 (root, PHP 8.4)',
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

test('the workflow runs the tier plan as data: one Cypress matrix and one full-only job', () => {
    const entry = read('build-test-package.yml');
    const cypress = job(entry, 'cypress');
    assert.match(cypress, /uses: \.\/\.github\/workflows\/test-cypress\.yml/);
    assert.match(cypress, /suites: \$\{\{ needs\.changes\.outputs\.suites \}\}/);
    assert.match(cypress, /max-parallel: \$\{\{ fromJSON\(needs\.changes\.outputs\.max_parallel\) \}\}/);
    assert.match(cypress, /group: \$\{\{ needs\.changes\.outputs\.cypress_group \}\}/);
    const fullOnly = job(entry, 'full-only');
    assert.match(fullOnly, /if: \$\{\{ needs\.changes\.outputs\.run_full_only == 'true' \}\}/);
    assert.match(fullOnly, /uses: \.\/\.github\/workflows\/test-full-only\.yml/);
    assert.match(job(entry, 'build'), /IMAGES: \$\{\{ needs\.changes\.outputs\.images \}\}/);
    assert.match(job(entry, 'test-summary'), /REQUIRED_GROUPS: \$\{\{ needs\.changes\.outputs\.required_groups \}\}/);

    const groups = read('test-cypress.yml');
    const suite = job(groups, 'suite');
    assert.match(suite, /include: \$\{\{ fromJSON\(inputs\.suites\) \}\}/);
    assert.match(suite, /max-parallel: \$\{\{ inputs\.max-parallel \}\}/);
    assert.match(job(entry, 'smoke'), /php-version: '8\.4'\n\s+deployment: root/);

    const extras = read('test-full-only.yml');
    for (const id of ['test-new-system', 'test-new-system-subdir', 'test-locale-root', 'test-locale-subdir', 'upgrade-mysql', 'upgrade-mariadb', 'tier-journey-mysql', 'tier-journey-mariadb', 'smoke-mariadb-12']) {
        assert.ok(extras.includes(`\n  ${id}:\n`), id);
    }
    assert.doesNotMatch(extras, /full-build-/);
});
