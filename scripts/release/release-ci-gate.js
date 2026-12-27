#!/usr/bin/env node

// A release ships the ZIP of one green full-tier run of build-test-package.yml
// on the exact release commit. The full tier runs everything the quick tier
// runs, so the run itself is the gate: a completed run with conclusion
// "success" on that commit is the whole verdict, and the gate never inspects
// job names. The artifact lookup only finds the ZIP the release ships.

const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const { runTitlePrefix } = require('../ci/test-tiers');

const WORKFLOW = 'build-test-package.yml';

function apiPages(endpoint, key) {
    const pages = JSON.parse(execFileSync('gh', ['api', endpoint, '--paginate', '--slurp'], {
        encoding: 'utf8',
        maxBuffer: 32 * 1024 * 1024,
    }));
    return pages.flatMap(page => page[key]);
}

function findPassingRun(repo, sha, getPages) {
    const runs = getPages(`repos/${repo}/actions/workflows/${WORKFLOW}/runs?head_sha=${sha}&status=success&per_page=100`, 'workflow_runs');
    for (const run of runs) {
        if (run.head_sha !== sha || run.status !== 'completed' || run.conclusion !== 'success'
            || !['schedule', 'push', 'workflow_dispatch', 'release'].includes(run.event)
            || !(run.display_title ?? '').startsWith(runTitlePrefix('full'))) {
            continue;
        }
        const artifacts = getPages(`repos/${repo}/actions/runs/${run.id}/artifacts?per_page=100`, 'artifacts');
        const artifact = artifacts.find(item => item.name.startsWith('ChurchCRM-') && !item.expired);
        if (artifact) return { id: run.id, artifact: artifact.name };
    }
    throw new Error(`No completed, passing full-tier ${WORKFLOW} run with a valid release artifact for ${sha}. `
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

module.exports = { releaseGate };
