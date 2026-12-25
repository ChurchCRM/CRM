#!/usr/bin/env node

// A release ships the ZIP of one green full-tier run of build-test-package.yml
// on the exact release commit. The full tier runs everything the quick tier
// runs, so no other run is needed.

const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const { suites, runTitlePrefix } = require('../ci/test-tiers');

const WORKFLOW = 'build-test-package.yml';

const SMOKE_JOBS = [
    'Smoke (root, PHP 8.4)',
    'E2E testing / Smoke (root, PHP 8.4)',
];
const UPGRADE_JOBS = [
    'full-only / Upgrades on MySQL (8.0, 8.4; PHP 8.5)',
    'full-only / Upgrades on MariaDB (10.11, 11.4; PHP 8.5)',
];
const HISTORICAL_UPGRADE_PREFIXES = [
    'full-only / Upgrade ChurchInfo 1.3.1 (mysql:',
    'full-only / Upgrade ChurchCRM 2.10.4 (mysql:',
    'full-only / Upgrade ChurchInfo 1.3.1 (mariadb:',
    'full-only / Upgrade ChurchCRM 2.10.4 (mariadb:',
];

// Jobs of a called workflow read "caller job / job".
const REQUIRED_JOBS = [
    'test-summary',
    'build',
    'PHP 8.4 integration (MySQL 8.4, MariaDB 11.8)',
    SMOKE_JOBS[0],
    'E2E testing / Setup wizard (new system, PHP 8.4)',
    ...suites('full').map(cell => `E2E testing / ${cell.name}`),
    'full-only / Setup wizard (root, PHP 8.5)',
    'full-only / Setup wizard (subdir, PHP 8.5)',
    'full-only / Locale sweep (root, PHP 8.5)',
    'full-only / Locale sweep (subdir, PHP 8.5)',
    ...UPGRADE_JOBS,
    'full-only / Lint on Windows',
];
const VARIANT_JOBS = new Set([SMOKE_JOBS[0], ...UPGRADE_JOBS]);
const REQUIRED_PREFIXES = [
    'full-only / MySQL tier journey',
    'full-only / MariaDB tier journey',
];

function apiPages(endpoint, key) {
    const pages = JSON.parse(execFileSync('gh', ['api', endpoint, '--paginate', '--slurp'], {
        encoding: 'utf8',
        maxBuffer: 32 * 1024 * 1024,
    }));
    return pages.flatMap(page => page[key]);
}

function passedJobs(jobs) {
    // A job skipped by its condition (the PR-only smoke tripwire) is not a failure,
    // but every required job must have run and passed.
    const names = jobs.filter(job => job.conclusion === 'success').map(job => job.name);
    const fixedJobsOk = REQUIRED_JOBS
        .filter(name => !VARIANT_JOBS.has(name))
        .every(name => names.includes(name));
    const smokeOk = SMOKE_JOBS.some(name => names.includes(name));
    const upgradesOk = UPGRADE_JOBS.every(name => names.includes(name))
        || HISTORICAL_UPGRADE_PREFIXES.every(prefix => names.some(name => name.startsWith(prefix)));

    return jobs.every(job => ['success', 'skipped'].includes(job.conclusion))
        && fixedJobsOk
        && smokeOk
        && upgradesOk
        && REQUIRED_PREFIXES.every(prefix => names.some(name => name.startsWith(prefix)));
}

function findPassingRun(repo, sha, getPages) {
    const runs = getPages(`repos/${repo}/actions/workflows/${WORKFLOW}/runs?head_sha=${sha}&status=success&per_page=100`, 'workflow_runs');
    for (const run of runs) {
        if (run.head_sha !== sha || run.status !== 'completed' || run.conclusion !== 'success'
            || !['schedule', 'push', 'workflow_dispatch', 'release'].includes(run.event)
            || !(run.display_title ?? '').startsWith(runTitlePrefix('full'))) {
            continue;
        }
        const jobs = getPages(`repos/${repo}/actions/runs/${run.id}/jobs?per_page=100`, 'jobs');
        if (!passedJobs(jobs)) continue;
        const artifacts = getPages(`repos/${repo}/actions/runs/${run.id}/artifacts?per_page=100`, 'artifacts');
        const artifact = artifacts.find(item => item.name.startsWith('ChurchCRM-') && !item.expired);
        if (artifact) return { id: run.id, artifact: artifact.name };
    }
    throw new Error(`No completed, passing full-tier ${WORKFLOW} run with every required job and a valid release artifact for ${sha}. `
        + `Start one on this exact commit (docs/maintainers/release-process.md) and retry.`);
}

function releaseGate(repo, sha, getPages = apiPages) {
    if (!/^[a-f0-9]{40}$/i.test(sha)) {
        throw new Error('release_sha must be a full 40-character commit SHA');
    }
    sha = sha.toLowerCase();
    return { commit: sha, full: findPassingRun(repo, sha, getPages) };
}

if (require.main === module) {
    try {
        const { commit, full } = releaseGate(process.env.GH_REPO, process.env.COMMIT);
        const runUrl = `https://github.com/${process.env.GH_REPO}/actions/runs/${full.id}`;
        console.log(`Full CI #${full.id} passed on ${commit}.`);
        fs.appendFileSync(process.env.GITHUB_OUTPUT,
            `commit=${commit}\nrun_id=${full.id}\nartifact=${full.artifact}\nrun_url=${runUrl}\n`);
    } catch (error) {
        console.error(error.message);
        process.exitCode = 1;
    }
}

module.exports = {
    releaseGate,
    REQUIRED_JOBS,
    REQUIRED_PREFIXES,
    SMOKE_JOBS,
    UPGRADE_JOBS,
    HISTORICAL_UPGRADE_PREFIXES,
};
