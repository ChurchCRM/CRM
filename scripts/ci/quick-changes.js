#!/usr/bin/env node

/**
 * Quick CI starts with this check on push and pull_request runs. It lists the
 * files the run changes and classifies them so the expensive groups only run
 * when the change can affect them:
 *
 *   full       an app file, a Cypress spec, CI machinery or anything the
 *              classifier does not recognise changed: every group runs.
 *   php-tests  only PHP test files (plus files quick CI never exercises)
 *              changed: the Cypress groups and Semgrep skip; the MariaDB
 *              integration group runs only when an integration test changed.
 *   none       only files the suite neither runs nor ships (docs, agent
 *              files, translations, generated locale data) changed: every
 *              test group skips and the build alone carries the run.
 *
 * The build job always runs: lint, the fast PHP regressions and packaging
 * are the floor for every change. Anything the classifier cannot list or
 * does not recognise falls back to full — skipping is only ever by proof.
 * Manual dispatches always run full. Merge queue builds run the slim
 * subset instead (class merge-queue below): the build, the MariaDB
 * integration group and the workflow's targeted merge-queue Cypress jobs,
 * never the four full Cypress groups or Semgrep — the full suite has
 * already passed on the pull request before it queued, and runs again on
 * master after the merge.
 */

const fs = require('node:fs');
const { execFileSync } = require('node:child_process');

// Files quick CI neither runs nor ships, mirroring the pull_request paths:
// list in build-test-package.yml, plus the generated locale data files.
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
// cannot change what quick CI runs or what the app does.
const OTHER_WORKFLOW = '.github/workflows/**';
const TEST_WORKFLOWS = [
    '.github/workflows/build-test-package.yml',
    '.github/workflows/build-test-full.yml',
    '.github/workflows/test-root-suite.yml',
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

const CYPRESS_GROUPS = ['test-api-root', 'test-admin-ui-root', 'test-staff-ui-root', 'test-new-system'];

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

function skipGroups(result) {
    const groups = [];
    if (!result.runIntegration) groups.push('php-integration-mariadb');
    if (!result.runCypress) groups.push(...CYPRESS_GROUPS);
    return groups;
}

function gh(args) {
    return JSON.parse(execFileSync('gh', ['api', ...args], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 }));
}

// Merge queue builds run the slim subset: the build job (lint, the fast
// PHP regressions, the MySQL integration suite, packaging), the MariaDB
// integration group, and the workflow's two targeted merge-queue Cypress
// jobs (sign-in/session, the people and family editors, CSV import — the
// areas where pull requests collide on a combined tree). The four full
// Cypress groups and Semgrep do not run: the full suite gates the pull
// request before it queues and runs on master after the merge.
function mergeQueueClassification() {
    return {
        class: 'merge-queue',
        reason: 'merge queue build: slim subset (build, MariaDB integration, targeted Cypress) instead of the full groups',
        runCypress: false,
        runIntegration: true,
        runSemgrep: false,
    };
}

function changedFiles({ event, repo, prNumber, before, after }) {
    // Manual dispatches always run the full suite: a dispatch is a
    // deliberate full run. Returning null makes classify() fall back to
    // full. Merge queue builds never reach this function (main() answers
    // them with mergeQueueClassification()).
    if (event === 'workflow_dispatch') return null;
    if (event === 'pull_request') {
        const pages = gh([`repos/${repo}/pulls/${prNumber}/files?per_page=100`, '--paginate', '--slurp']);
        const files = pages.flatMap((page) => page.map((file) => file.filename));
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
    let result;
    if (process.env.EVENT === 'merge_group') {
        result = mergeQueueClassification();
    } else try {
        const files = changedFiles({
            event: process.env.EVENT,
            repo: process.env.REPO,
            prNumber: process.env.PR_NUMBER,
            before: process.env.BEFORE,
            after: process.env.AFTER,
        });
        result = classify(files);
    } catch (error) {
        result = { class: 'full', reason: `classification failed (${error.message}); running full`, runCypress: true, runIntegration: true, runSemgrep: true };
    }
    console.log(`Change class ${result.class}: ${result.reason}`);
    if (process.env.GITHUB_OUTPUT) {
        const out = [
            `class=${result.class}`,
            `run_cypress=${result.runCypress}`,
            `run_integration=${result.runIntegration}`,
            `run_semgrep=${result.runSemgrep}`,
            `skip_groups=${skipGroups(result).join(',')}`,
            `reason=${result.reason}`,
        ];
        fs.appendFileSync(process.env.GITHUB_OUTPUT, `${out.join('\n')}\n`);
    }
}

if (require.main === module) main();
module.exports = { classify, skipGroups, isNoApp, mergeQueueClassification };
