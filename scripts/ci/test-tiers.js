/**
 * What each CI tier runs (ADR 0026). build-test-package.yml runs one tier per
 * run; its changes job picks it (tierFor) and quick-changes.js turns it into
 * the Cypress matrix and the job switches below.
 *
 *   pr     pull requests: smoke, the touched UI areas on shards sized to them,
 *          API and setup wizard when the diff can reach them, PHP tests
 *   quick  master hourly and the merge queue: the whole quick suite at the root
 *   full   master four times a day, releases and release branches: quick, plus the PHP 8.5 suite at the root and under /churchcrm
 *          and the jobs in test-full-only.yml (setup locales, locale sweep,
 *          upgrades, database tier journeys, MariaDB 12.3 smoke)
 */

const ALL_STAFF = 'cypress/e2e/ui/**/*.spec.js';
const ALL_ADMIN = 'cypress/e2e/ui-admin/**/*.spec.js';

const GROUPS = [
    { key: 'smoke', label: 'Smoke', test: 'smoke', config: 'docker-smoke', spec: 'cypress/e2e/smoke/**/*.spec.js', shards: 1 },
    { key: 'api', label: 'API', test: 'api', config: 'docker-api', spec: 'cypress/e2e/api/**/*.spec.js', shards: 1 },
    { key: 'admin', label: 'Admin UI', test: 'admin-ui', config: 'docker-admin', spec: ALL_ADMIN, shards: 2 },
    { key: 'staff', label: 'Staff UI', test: 'ui', config: 'docker-ui', spec: ALL_STAFF, shards: 4 },
    // Specs that call live external services (geocoders, #14031): the full tier's PHP 8.5 stacks only.
    { key: 'live', label: 'Live services', test: 'live', config: 'docker-full', spec: 'cypress/e2e/full/**/*.spec.js', shards: 1 },
];

// Stacks are [PHP, install path]. PHP 8.4 at the root runs its smoke group as
// its own job in test-cypress.yml, so the pull request tripwire can watch it.
const BASE = ['8.4', 'root'];
const TIERS = {
    pr: { stacks: [BASE], images: ['8.4'], fullOnly: false, maxParallel: 7 },
    quick: { stacks: [BASE], images: ['8.4'], fullOnly: false, maxParallel: 7 },
    // PHP 8.5 runs once, under /churchcrm: a second 8.5 suite at the root would
    // repeat the same specs for 8 more runners. Six matrix cells beside the
    // full-only chains keep a full run near the 8 jobs it held before.
    full: { stacks: [BASE, ['8.5', 'root'], ['8.5', 'subdir']], images: ['8.4', '8.5'], fullOnly: true, maxParallel: 6 },
};

// The full tier's schedule in ci-schedule.yml; the hourly schedule is quick.
const FULL_CRON = '17 3,12,17,22 * * *';

/** The tier a build-test-package.yml run uses. The workflow's run-name and concurrency repeat this as an expression. */
function tierFor({ event, ref = '', input }) {
    if (event === 'pull_request') return 'pr';
    if (event === 'workflow_dispatch') {
        tierOf(input);
        return input;
    }
    if (event === 'release' || ref.startsWith('refs/heads/release/')) return 'full';
    return 'quick';
}

/** Every run's title starts with this, so the release gate and the schedule check can tell the tiers apart. */
const runTitlePrefix = (name) => `CI (${name})`;

function tierOf(name) {
    const tier = TIERS[name];
    if (!tier) throw new Error(`unknown CI tier "${name}"; expected ${Object.keys(TIERS).join(', ')}`);
    return tier;
}

// A pull request's UI group gets one shard per this many minutes of selected specs.
const SHARD_MINUTES = 20;

/** Shards for a spec list: ceil(minutes / SHARD_MINUTES), 1 to max. A spec with no timing counts as the average. */
function shardCount(specs, durations, max) {
    const known = new Map(durations.map(({ spec, duration }) => [spec, duration]));
    const average = durations.length ? durations.reduce((sum, { duration }) => sum + duration, 0) / durations.length : 0;
    const ms = specs.reduce((sum, spec) => sum + (known.get(spec) ?? average), 0);
    return Math.min(max, Math.max(1, Math.ceil(ms / 60000 / SHARD_MINUTES)));
}

/**
 * Matrix cells for test-cypress.yml. An empty staff or admin selection, or
 * api: false, drops that group; shards overrides a group's shard count.
 */
function suites(name, { staff = ALL_STAFF, admin = ALL_ADMIN, api = true, shards = {} } = {}) {
    const cells = [];
    for (const [php, deployment] of tierOf(name).stacks) {
        for (const group of GROUPS) {
            if (['smoke', 'live'].includes(group.key) && php === BASE[0] && deployment === BASE[1]) continue;
            if (group.key === 'api' && !api) continue;
            const spec = { staff, admin }[group.key] ?? group.spec;
            if (!spec) continue;
            const total = shards[group.key] ?? group.shards;
            for (let index = 0; index < total; index += 1) {
                cells.push({
                    name: `${group.label} shard ${index} (${deployment}, PHP ${php})`,
                    test: group.key === 'smoke' ? 'smoke' : `${group.test}-shard-${index}`,
                    config: `cypress/configs/${group.config}.config.ts`,
                    spec,
                    total,
                    index: String(index),
                    php,
                    deployment,
                });
            }
        }
    }
    return cells;
}

// Two lanes hold the Cypress phase of whole-suite pull requests and non-master
// pushes; master's quick runs have their own. A pull request that runs only
// some UI areas takes its own group, so it never waits behind a whole-suite
// run. Expressions have no modulo, so the group is named here. A full run
// never waits for a lane.
function cypressGroup(name, { ref, runId, runNumber, uiScope, prNumber }) {
    tierOf(name);
    if (name === 'full') return `full-cypress-${runId}`;
    if (name === 'quick' && ref === 'refs/heads/master') return 'quick-cypress-master';
    if (name === 'pr' && uiScope !== 'all' && prNumber) return `pr-cypress-${prNumber}`;
    return `quick-cypress-lane-${(Number(runNumber) || 0) % 2}`;
}

function requiredGroups(name) {
    return ['build', 'php-integration', 'smoke', 'cypress', ...(tierOf(name).fullOnly ? ['full-only'] : [])];
}

if (require.main === module) {
    const tier = tierFor({ event: process.env.EVENT, ref: process.env.REF, input: process.env.INPUT_TIER });
    console.log(`Tier: ${tier}`);
    if (process.env.GITHUB_OUTPUT) require('node:fs').appendFileSync(process.env.GITHUB_OUTPUT, `tier=${tier}\n`);
}

module.exports = { TIERS, GROUPS, ALL_STAFF, ALL_ADMIN, FULL_CRON, suites, shardCount, cypressGroup, requiredGroups, tierOf, tierFor, runTitlePrefix };
