#!/usr/bin/env node

const fs = require('node:fs');
const { execFileSync } = require('node:child_process');

const QUICK = 'build-test-package.yml';
const FULL = 'build-test-full.yml';

function apiPages(endpoint, key) {
    const pages = JSON.parse(execFileSync('gh', ['api', endpoint, '--paginate', '--slurp'], {
        encoding: 'utf8',
        maxBuffer: 32 * 1024 * 1024,
    }));
    return pages.flatMap(page => page[key]);
}

function passedJobs(jobs, workflow) {
    // A job skipped by its condition (the PR-only smoke tripwire) is not a failure,
    // but every required job must have run and passed.
    const names = jobs.filter(job => job.conclusion === 'success').map(job => job.name);
    const required = workflow === QUICK
        ? ['build', 'test-summary', 'PHP 8.4 integration (MySQL 8.4, MariaDB 11.8)']
        : ['PHP 8.4 and 8.5 images', 'full-summary'];
    const quickSuites = ['API /', 'Admin UI /', 'Staff UI /', 'Setup wizard /'];
    return jobs.every(job => ['success', 'skipped'].includes(job.conclusion))
        && required.every(name => names.includes(name))
        && (workflow !== QUICK || quickSuites.every(suite => names.some(name => name.startsWith('cypress / ' + suite))));
}

function findPassingRun(repo, sha, workflow, getPages = apiPages) {
    const runs = getPages(`repos/${repo}/actions/workflows/${workflow}/runs?head_sha=${sha}&status=success&per_page=100`, 'workflow_runs');
    for (const run of runs) {
        if (run.head_sha !== sha || run.status !== 'completed' || run.conclusion !== 'success'
            || !['schedule', 'push', 'workflow_dispatch', 'release'].includes(run.event)) {
            continue;
        }
        const jobs = getPages(`repos/${repo}/actions/runs/${run.id}/jobs?per_page=100`, 'jobs');
        if (!passedJobs(jobs, workflow)) continue;
        if (workflow === FULL) return { id: run.id };

        const artifacts = getPages(`repos/${repo}/actions/runs/${run.id}/artifacts?per_page=100`, 'artifacts');
        const artifact = artifacts.find(item => item.name.startsWith('ChurchCRM-') && !item.expired);
        if (artifact) return { id: run.id, artifact: artifact.name };
    }
    throw new Error(`No completed, passing ${workflow} run with required jobs${workflow === QUICK ? ' and a valid release artifact' : ''} for ${sha}. Run CI on this exact commit and retry.`);
}

function releaseGate(repo, sha, getPages = apiPages) {
    if (!/^[a-f0-9]{40}$/i.test(sha)) {
        throw new Error('release_sha must be a full 40-character commit SHA');
    }
    sha = sha.toLowerCase();
    const quick = findPassingRun(repo, sha, QUICK, getPages);
    const full = findPassingRun(repo, sha, FULL, getPages);
    return { commit: sha, quick, full };
}

if (require.main === module) {
    try {
        const { commit, quick, full } = releaseGate(process.env.GH_REPO, process.env.COMMIT);
        const runUrl = `https://github.com/${process.env.GH_REPO}/actions/runs/${quick.id}`;
        console.log(`Quick CI #${quick.id} and full CI #${full.id} passed on ${commit}.`);
        fs.appendFileSync(process.env.GITHUB_OUTPUT,
            `commit=${commit}\nrun_id=${quick.id}\nfull_id=${full.id}\nartifact=${quick.artifact}\nrun_url=${runUrl}\n`);
    } catch (error) {
        console.error(error.message);
        process.exitCode = 1;
    }
}

module.exports = { releaseGate };
