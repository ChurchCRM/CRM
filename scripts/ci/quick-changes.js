#!/usr/bin/env node

/**
 * The changes job of build-test-package.yml runs this. It lists the files the run
 * changes and classifies them so the expensive groups only run when the change
 * can affect them, then writes the tier plan (test-tiers.js) as job outputs:
 *
 *   full       an app file, a Cypress spec, CI machinery or anything the
 *              classifier does not recognise changed: every group runs.
 *   php-tests  only PHP test files (plus files CI never exercises)
 *              changed: the Cypress groups and Semgrep skip; the MariaDB
 *              integration group runs only when an integration test changed.
 *   none       only files the suite neither runs nor ships (docs, agent
 *              files, hooks, translations, generated locale data) changed:
 *              the build and every test group skip.
 *
 * Anything the classifier cannot list or
 * does not recognise falls back to full — skipping is only ever by proof.
 * Manual dispatches and the full tier always run full. A scheduled run is full too, unless
 * full-suite-needed.js found master already tested (SCHEDULE_RUN=false): then it is none.
 *
 * On pull requests that run Cypress, selectUiSpecs() narrows the UI groups to
 * the areas the change touches, using the checked-in map ui-area-map.json
 * (#14197, part of #14012). When it does, selectServiceGroups() runs the API
 * and setup wizard groups only when the diff matches the map's apiPaths or
 * setupPaths, prShards() sizes the UI shards to the selected specs, and the
 * run takes its own Cypress group instead of a lane. Push, schedule,
 * merge_group and dispatch runs keep the whole suite.
 */

const fs = require('node:fs');
const { execFileSync } = require('node:child_process');

// Files CI neither runs nor ships, mirroring the push paths: list in
// build-test-package.yml, plus the generated locale data files.
const NO_APP = [
    '**/*.md',
    'docs/**',
    'LICENSE',
    'CODEOWNERS',
    '.gitignore',
    '.gitattributes',
    '.editorconfig',
    '.codespellrc',
    '.devskim.json',
    '.coderabbit.yaml',
    '.githooks/**',
    '.agents/**',
    '.claude/**',
    '.claudecode/**',
    '.cursor/**',
    '.github/PULL_REQUEST_TEMPLATE.md',
    '.github/FUNDING.yml',
    '.github/release.yml',
    '.github/dependabot.yml',
    '.github/ISSUE_TEMPLATE/**',
    '.github/issue-comments/**',
    'playwright/**',
    'locale/terms/**',
    'locale/scripts/**',
    'locale/messages.po',
    'locale/messages.json',
    'src/locale/i18n/**',
    'src/locale/locale-stats.json',
    'tests/docker/**',
];

// Workflow files other than the test workflows themselves: editing one
// cannot change what CI runs or what the app does.
const OTHER_WORKFLOW = '.github/workflows/**';
const TEST_WORKFLOWS = [
    '.github/workflows/build-test-package.yml',
    '.github/workflows/test-cypress.yml',
    '.github/workflows/test-full-only.yml',
    '.github/workflows/ci-schedule.yml',
];

// PHP test files: the build job's fast regressions and the tooling tests in
// lint cover them; they cannot change the app the Cypress groups exercise.
const PHP_TEST = [
    'tests/php/unit/**',
    'tests/php/benchmark/**',
    'tests/php/bootstrap.php',
    'tests/php/composer.json',
    'tests/php/composer.lock',
    'tests/php/run.js',
    'tests/tooling/**',
];
const PHP_INTEGRATION = ['tests/php/integration/**'];

const CYPRESS_GROUPS = ['smoke', 'cypress'];

const path = require('node:path');
const { GROUPS, ALL_STAFF, ALL_ADMIN, suites, shardCount, cypressGroup, requiredGroups, tierOf } = require('./test-tiers');
const ROOT = path.join(__dirname, '..', '..');
const UI_ROOTS = ['cypress/e2e/ui', 'cypress/e2e/ui-admin'];

function globToRegExp(glob) {
    let source = '';
    for (let i = 0; i < glob.length; i += 1) {
        if (glob.startsWith('**/', i)) {
            source += '(?:.*/)?';
            i += 2;
        } else if (glob.startsWith('**', i)) {
            source += '.*';
            i += 1;
        } else if (glob[i] === '*') {
            source += '[^/]*';
        } else {
            source += glob[i].replace(/[.+^${}()|[\]\\?]/g, '\\$&');
        }
    }
    return new RegExp(`^${source}$`);
}

const matchesAny = (file, globs) => globs.some((glob) => globToRegExp(glob).test(file));

function isNoApp(file) {
    if (TEST_WORKFLOWS.includes(file)) return false;
    if (globToRegExp(OTHER_WORKFLOW).test(file)) return true;
    return matchesAny(file, NO_APP);
}

function classify(files) {
    if (!files || files.length === 0) {
        return { class: 'full', reason: 'the changed files could not be listed', runCypress: true, runIntegration: true, runSemgrep: true };
    }
    let sawPhpTest = false;
    let integration = false;
    for (const file of files) {
        if (isNoApp(file)) continue;
        if (matchesAny(file, PHP_INTEGRATION)) {
            sawPhpTest = true;
            integration = true;
            continue;
        }
        if (matchesAny(file, PHP_TEST)) {
            sawPhpTest = true;
            continue;
        }
        return { class: 'full', reason: `${file} can affect the app or the suites`, runCypress: true, runIntegration: true, runSemgrep: true };
    }
    if (sawPhpTest) {
        return {
            class: 'php-tests',
            reason: integration ? 'only PHP test files changed, including an integration test' : 'only PHP test files changed',
            runCypress: false,
            runIntegration: integration,
            runSemgrep: false,
        };
    }
    return { class: 'none', reason: 'only files the suite neither runs nor ships changed', runCypress: false, runIntegration: false, runSemgrep: false };
}

// CodeQL analyses JavaScript and TypeScript only; a pull request that touches
// none of them skips it. Every other tier runs it with Semgrep.
const CODEQL_RELEVANT = [
    '**/*.js', '**/*.jsx', '**/*.ts', '**/*.tsx', '**/*.mjs', '**/*.cjs',
    'package.json', 'package-lock.json', '.github/codeql-config.yml',
    '.github/workflows/build-test-package.yml',
];

function runCodeql(result, tier, files) {
    if (!result.runSemgrep) return false;
    return tier !== 'pr' || !files || files.some((file) => matchesAny(file, CODEQL_RELEVANT));
}

function skipGroups(result, tier = 'quick') {
    const groups = result.class === 'none' ? ['build'] : [];
    if (!result.runIntegration) groups.push('php-integration');
    if (!result.runCypress) groups.push(...CYPRESS_GROUPS);
    if (result.class === 'none' && requiredGroups(tier).includes('full-only')) groups.push('full-only');
    return groups;
}


function loadAreaMap(file = path.join(__dirname, 'ui-area-map.json')) {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
}

// Literal characters in a pattern: the more literal pattern is the more specific.
const specificity = (glob) => glob.replace(/^[!]/, '').replace(/\*/g, '').length;

function classifyPath(file, map) {
    let shared = -1;
    let excluded = -1;
    for (const glob of map.shared) {
        if (glob.startsWith('!')) {
            if (globToRegExp(glob.slice(1)).test(file)) excluded = Math.max(excluded, specificity(glob));
        } else if (globToRegExp(glob).test(file)) {
            shared = Math.max(shared, specificity(glob));
        }
    }
    if (shared >= 0 && shared >= excluded) return { kind: 'shared' };

    const hits = [];
    for (const [area, def] of Object.entries(map.areas)) {
        for (const side of ['staff', 'admin']) {
            const globs = def[side] ?? [];
            // A '!pattern' in an area excludes the path from that area only.
            if (globs.some((glob) => glob.startsWith('!') && globToRegExp(glob.slice(1)).test(file))) continue;
            for (const glob of globs) {
                if (!glob.startsWith('!') && globToRegExp(glob).test(file)) hits.push({ area, side, score: specificity(glob) });
            }
        }
    }
    if (!hits.length) return excluded >= 0 ? { kind: 'shared' } : { kind: 'unmapped' };
    const best = Math.max(...hits.map((hit) => hit.score));
    return { kind: 'areas', areas: hits.filter((hit) => hit.score === best).map(({ area, side }) => ({ area, side })) };
}

function listSpecs(root = ROOT) {
    const found = [];
    const walk = (dir) => {
        for (const entry of fs.readdirSync(path.join(root, dir), { withFileTypes: true })) {
            const rel = `${dir}/${entry.name}`;
            if (entry.isDirectory()) walk(rel);
            else if (entry.name.endsWith('.spec.js')) found.push(rel);
        }
    };
    for (const dir of UI_ROOTS) if (fs.existsSync(path.join(root, dir))) walk(dir);
    return found.sort();
}

const specMatches = (spec, patterns) => patterns.some((pattern) => globToRegExp(pattern).test(spec));

function areaSpecs(def, side) {
    // Admin source paths run the area's admin UI specs; staff paths run all of the area's UI specs.
    if (side === 'staff') return def.specs;
    return def.specs.filter((pattern) => pattern.startsWith('cypress/e2e/ui-admin/'));
}

/**
 * Chooses the UI specs a pull request runs.
 * Returns { scope: 'all' | 'areas' | 'none', staff, admin, areas, reason }.
 * staff/admin are comma-separated spec patterns ('' when that group has none).
 */
function selectUiSpecs(files, { event = 'pull_request', map = loadAreaMap(), root = ROOT } = {}) {
    const all = (reason) => ({ scope: 'all', staff: ALL_STAFF, admin: ALL_ADMIN, areas: [], reason });
    if (event !== 'pull_request') return all(`${event || 'unknown'} runs the whole quick suite`);
    if (!files || files.length === 0) return all('the changed files could not be listed');

    const specs = listSpecs(root);
    if (!specs.length) return all('no Cypress specs were found to select from');
    const staff = new Set();
    const admin = new Set();
    const areas = new Set();
    const add = (patterns) => {
        for (const spec of specs) {
            if (!specMatches(spec, patterns)) continue;
            (spec.startsWith('cypress/e2e/ui-admin/') ? admin : staff).add(spec);
        }
    };

    for (const file of files) {
        if (isNoApp(file) || matchesAny(file, PHP_TEST) || matchesAny(file, PHP_INTEGRATION)) continue;
        // API, smoke, setup-wizard, upgrade and locale specs are not UI specs; the API,
        // smoke and setup wizard groups always run in full.
        if (/^cypress\/e2e\/(api|smoke|new-system|upgrade|locale)\//.test(file)) continue;
        const uiRoot = UI_ROOTS.find((dir) => file.startsWith(`${dir}/`));
        if (uiRoot) {
            // A changed UI spec always runs, plus the specs of its area.
            if (specs.includes(file)) (uiRoot.endsWith('ui-admin') ? admin : staff).add(file);
            if (specMatches(file, map.cypressShared ?? [])) return all(`${file} is a shared UI spec`);
            const owners = Object.entries(map.areas).filter(([, def]) => specMatches(file, def.specs));
            if (owners.length) {
                for (const [area, def] of owners) {
                    areas.add(area);
                    add(def.specs);
                }
                continue;
            }
            const folder = file.slice(0, file.lastIndexOf('/'));
            const fullOnly = (map.fullSuiteOnly ?? []).some((dir) => folder === dir || (dir !== 'cypress/e2e/ui' && folder.startsWith(`${dir}/`)));
            if (fullOnly) {
                if (!specs.includes(file)) return all(`${file} is a broad UI spec folder`);
                continue;
            }
            return all(`${file} is not mapped to an area`);
        }
        const hit = classifyPath(file, map);
        if (hit.kind !== 'areas') return all(`${file} is ${hit.kind === 'shared' ? 'shared' : 'not mapped to an area'}`);
        for (const { area, side } of hit.areas) {
            areas.add(area);
            add(areaSpecs(map.areas[area], side));
        }
    }
    const list = (set) => [...set].sort().join(',');
    return {
        scope: staff.size || admin.size ? 'areas' : 'none',
        staff: list(staff),
        admin: list(admin),
        areas: [...areas].sort(),
        reason: areas.size ? `areas: ${[...areas].sort().join(', ')}` : 'no UI area touched',
    };
}

/**
 * Whether a run starts the API and setup wizard groups. Only a pull request
 * that runs some UI areas can skip one, and only when no changed file matches
 * the group's paths in the area map.
 */
function selectServiceGroups(files, { tier, uiScope, map = loadAreaMap() }) {
    if (tier !== 'pr' || uiScope === 'all' || !files || !files.length) return { api: true, setup: true };
    const touches = (globs) => files.some((file) => matchesAny(file, globs ?? ['**']));
    // With no UI specs the API group is the matrix's only cell, and an empty matrix fails the run.
    return { api: uiScope === 'none' || touches(map.apiPaths), setup: touches(map.setupPaths) };
}

function loadDurations(file = path.join(ROOT, 'cypress', 'split-timings.json')) {
    return JSON.parse(fs.readFileSync(file, 'utf8')).durations;
}

/** UI shard counts for a pull request that runs some UI areas; {} keeps each group's own count. */
function prShards(ui, { tier, durations }) {
    if (tier !== 'pr' || ui.scope === 'all') return {};
    durations ??= loadDurations();
    const max = Object.fromEntries(GROUPS.map((group) => [group.key, group.shards]));
    const list = (value) => (value ? value.split(',') : []);
    return { staff: shardCount(list(ui.staff), durations, max.staff), admin: shardCount(list(ui.admin), durations, max.admin) };
}

// Every folder under cypress/e2e/ui* must belong to an area or be full-suite only.
function unmappedUiFolders(map = loadAreaMap(), root = ROOT) {
    const folders = [];
    const walk = (dir) => {
        folders.push(dir);
        for (const entry of fs.readdirSync(path.join(root, dir), { withFileTypes: true })) {
            if (entry.isDirectory()) walk(`${dir}/${entry.name}`);
        }
    };
    for (const entry of fs.readdirSync(path.join(root, 'cypress', 'e2e'), { withFileTypes: true })) {
        if (entry.isDirectory() && entry.name.startsWith('ui')) walk(`cypress/e2e/${entry.name}`);
    }
    const areaPatterns = Object.values(map.areas).flatMap((def) => def.specs);
    return folders.filter((folder) => {
        if ((map.fullSuiteOnly ?? []).some((dir) => folder === dir || (dir !== 'cypress/e2e/ui' && folder.startsWith(`${dir}/`)))) return false;
        if (folder === 'cypress/e2e/ui-admin' && areaPatterns.some((p) => p.startsWith('cypress/e2e/ui-admin/'))) return false;
        // A folder is mapped when an area pattern covers specs inside it.
        return !areaPatterns.some((pattern) => pattern.startsWith(`${folder}/`) || globToRegExp(pattern).test(`${folder}/x.spec.js`));
    });
}

function checkAreaMap() {
    const missing = unmappedUiFolders();
    if (missing.length) {
        console.error('✖ UI spec folders not mapped in scripts/ci/ui-area-map.json:');
        for (const folder of missing) console.error(`  - ${folder}`);
        console.error('Add each folder to an area, or to fullSuiteOnly if it should run only with the whole UI suite.');
        return false;
    }
    console.log('✓ Every cypress/e2e/ui* folder is mapped in scripts/ci/ui-area-map.json.');
    return true;
}

function gh(args) {
    return JSON.parse(execFileSync('gh', ['api', ...args], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 }));
}

function changedFiles({ event, repo, prNumber, before, after }) {
    // Manual dispatches always run the full suite: a dispatch is a
    // deliberate full run. Returning null makes classify() fall back to
    // full.
    if (event === 'workflow_dispatch') return null;
    if (event === 'pull_request') {
        const pages = gh([`repos/${repo}/pulls/${prNumber}/files?per_page=100`, '--paginate', '--slurp']);
        const files = pages.flatMap((page) => page.flatMap((file) => [file.filename, file.previous_filename].filter(Boolean)));
        return files.length > 2000 ? null : files;
    }
    if (event === 'push') {
        if (!before || /^0+$/.test(before)) return null;
        const files = gh([`repos/${repo}/compare/${before}...${after}`]).files ?? [];
        // The compare API returns at most 300 files; a list that long cannot
        // prove the change is test-free.
        return files.length >= 300 ? null : files.map((file) => file.filename);
    }
    return null;
}

function main() {
    if (process.argv[2] === 'check-area-map') {
        process.exitCode = checkAreaMap() ? 0 : 1;
        return;
    }
    const tier = process.env.TIER || 'quick';
    tierOf(tier);
    let result;
    let files = null;
    let ui;
    try {
        if (process.env.EVENT === 'schedule' && process.env.SCHEDULE_RUN === 'false') {
            result = { class: 'none', reason: process.env.SCHEDULE_REASON, runCypress: false, runIntegration: false, runSemgrep: false };
        } else if (tier === 'full') {
            result = { class: 'full', reason: 'the full tier runs every group', runCypress: true, runIntegration: true, runSemgrep: true };
        } else {
            files = changedFiles({
                event: process.env.EVENT,
                repo: process.env.REPO,
                prNumber: process.env.PR_NUMBER,
                before: process.env.BEFORE,
                after: process.env.AFTER,
            });
            result = classify(files);
        }
    } catch (error) {
        files = null;
        result = { class: 'full', reason: `classification failed (${error.message}); running full`, runCypress: true, runIntegration: true, runSemgrep: true };
    }
    let groups;
    let shards;
    try {
        ui = result.runCypress ? selectUiSpecs(files, { event: process.env.EVENT }) : { scope: 'none', staff: '', admin: '', reason: 'Cypress skipped' };
        groups = selectServiceGroups(files, { tier, uiScope: ui.scope });
        shards = prShards(ui, { tier });
    } catch (error) {
        ui = { scope: 'all', staff: ALL_STAFF, admin: ALL_ADMIN, reason: `UI selection failed (${error.message}); running the whole UI suite` };
        groups = { api: true, setup: true };
        shards = {};
    }
    const unselected = result.runCypress ? [...(groups.api ? [] : ['API']), ...(groups.setup ? [] : ['Setup wizard'])] : [];
    console.log(`UI specs ${ui.scope}: ${ui.reason}`);
    console.log(`Shards: ${JSON.stringify(shards)}; not touched by this diff: ${unselected.join(', ') || 'none'}`);
    console.log(`Change class ${result.class}: ${result.reason}`);
    if (process.env.GITHUB_OUTPUT) {
        const out = [
            `class=${result.class}`,
            `run_cypress=${result.runCypress}`,
            `run_integration=${result.runIntegration}`,
            `run_semgrep=${result.runSemgrep}`,
            `run_codeql=${runCodeql(result, tier, files)}`,
            `run_full_only=${tierOf(tier).fullOnly && result.class !== 'none'}`,
            `skip_groups=${skipGroups(result, tier).join(',')}`,
            `required_groups=${requiredGroups(tier).join(',')}`,
            `reason=${result.reason}`,
            `cypress_group=${cypressGroup(tier, { ref: process.env.GITHUB_REF, runId: process.env.GITHUB_RUN_ID, runNumber: process.env.GITHUB_RUN_NUMBER, uiScope: ui.scope, prNumber: process.env.PR_NUMBER })}`,
            `images=${tierOf(tier).images.join(' ')}`,
            `max_parallel=${tierOf(tier).maxParallel}`,
            `suites=${JSON.stringify(suites(tier, { staff: ui.staff, admin: ui.admin, api: groups.api, shards }))}`,
            `run_setup=${groups.setup}`,
            `unselected_groups=${unselected.join(',')}`,
            `ui_scope=${ui.scope}`,
        ];
        fs.appendFileSync(process.env.GITHUB_OUTPUT, `${out.join('\n')}\n`);
    }
}

if (require.main === module) main();
module.exports = { classify, runCodeql, skipGroups, isNoApp, selectUiSpecs, selectServiceGroups, prShards, classifyPath, loadAreaMap, unmappedUiFolders, listSpecs };
