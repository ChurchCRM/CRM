/**
 * What each CI tier runs (ADR 0026). test-pipeline.yml runs one tier; the
 * changes job (quick-changes.js) turns it into the Cypress matrix and the job
 * switches below.
 *
 *   pr     pull requests: smoke, the touched UI areas, API, setup wizard, PHP tests
 *   quick  master hourly, release branches, merge queue: the whole quick suite at the root
 *   full   master four times a day, releases: quick, plus PHP 8.5 under /churchcrm
 *          and the jobs in test-full-only.yml (setup locales, locale sweep,
 *          upgrades, database tier journeys)
 */

const ALL_STAFF = 'cypress/e2e/ui/**/*.spec.js';
const ALL_ADMIN = 'cypress/e2e/ui-admin/**/*.spec.js';

const GROUPS = [
    { key: 'smoke', label: 'Smoke', test: 'smoke', config: 'docker-smoke', spec: 'cypress/e2e/smoke/**/*.spec.js', shards: 1 },
    { key: 'api', label: 'API', test: 'api', config: 'docker-api', spec: 'cypress/e2e/api/**/*.spec.js', shards: 1 },
    { key: 'admin', label: 'Admin UI', test: 'admin-ui', config: 'docker-admin', spec: ALL_ADMIN, shards: 2 },
    { key: 'staff', label: 'Staff UI', test: 'ui', config: 'docker-ui', spec: ALL_STAFF, shards: 4 },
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
    full: { stacks: [BASE, ['8.5', 'subdir']], images: ['8.4', '8.5'], fullOnly: true, maxParallel: 6 },
};

function tierOf(name) {
    const tier = TIERS[name];
    if (!tier) throw new Error(`unknown CI tier "${name}"; expected ${Object.keys(TIERS).join(', ')}`);
    return tier;
}

/** Matrix cells for test-cypress.yml. An empty staff or admin selection drops that group. */
function suites(name, { staff = ALL_STAFF, admin = ALL_ADMIN } = {}) {
    const cells = [];
    for (const [php, deployment] of tierOf(name).stacks) {
        for (const group of GROUPS) {
            if (group.key === 'smoke' && php === BASE[0] && deployment === BASE[1]) continue;
            const spec = { staff, admin }[group.key] ?? group.spec;
            if (!spec) continue;
            for (let index = 0; index < group.shards; index += 1) {
                cells.push({
                    name: `${group.label} / ${deployment} / PHP ${php} / shard ${index}`,
                    test: group.key === 'smoke' ? 'smoke' : `${group.test}-shard-${index}`,
                    config: `cypress/configs/${group.config}.config.ts`,
                    spec,
                    total: group.shards,
                    index: String(index),
                    php,
                    deployment,
                });
            }
        }
    }
    return cells;
}

// Two lanes hold the Cypress phase of pull requests and non-master pushes;
// master's quick runs have their own. Expressions have no modulo, so the
// group is named here. A full run never waits for a lane.
function cypressGroup(name, { ref, runId, runNumber }) {
    tierOf(name);
    if (name === 'full') return `full-cypress-${runId}`;
    if (name === 'quick' && ref === 'refs/heads/master') return 'quick-cypress-master';
    return `quick-cypress-lane-${(Number(runNumber) || 0) % 2}`;
}

function requiredGroups(name) {
    return ['build', 'php-integration', 'cypress', ...(tierOf(name).fullOnly ? ['full-only'] : [])];
}

module.exports = { TIERS, ALL_STAFF, ALL_ADMIN, suites, cypressGroup, requiredGroups, tierOf };
