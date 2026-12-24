#!/usr/bin/env node

/**
 * A scheduled CI run starts with this check. It runs the suite only when something the suite tests
 * or ships changed since the last successful run of the same tier (TIER) on the branch; a full run
 * also counts as a quick baseline, since it runs the quick suite. Otherwise the run ends green
 * without starting the test jobs.
 *
 * "Tested or shipped" is the push `paths:` list of build-test-package.yml. Translations count:
 * full CI runs the locale sweep.
 *
 * Skipping is safe because the baseline is the last successful run, and a run succeeds without
 * testing only when every file changed since that baseline is ignorable. A failed run is never the
 * baseline, so a failed commit keeps getting retried.
 *
 * A scheduled quick run also skips while a full run on the branch is queued or in progress: the
 * full run covers it, and the next quick run compares against the full run's SHA.
 *
 * Pull request runs never count as a baseline. Manual, release and release-branch runs always run.
 */

const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const { runTitlePrefix } = require('./test-tiers');

const WORKFLOW = 'build-test-package.yml';
const PACKAGE_WORKFLOW = path.join(__dirname, '..', '..', '.github', 'workflows', 'build-test-package.yml');
// The compare API returns at most 300 files; a bigger change is treated as testable.
const MAX_COMPARE_FILES = 300;

function pushPatterns(workflowText) {
    const block = workflowText.match(/\n {2}push:[\s\S]*?\n {4}paths:\n((?: {6}- [^\n]*\n)+)/);
    if (!block) {
        throw new Error('push paths: not found in build-test-package.yml');
    }
    return [...block[1].matchAll(/^\s+- '([^']+)'/gm)].map((match) => match[1]);
}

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

// GitHub applies the patterns in order: a later match overrides an earlier one.
function isTestable(file, patterns) {
    let testable = false;
    for (const pattern of patterns) {
        const negated = pattern.startsWith('!');
        if (globToRegExp(negated ? pattern.slice(1) : pattern).test(file)) {
            testable = !negated;
        }
    }
    return testable;
}

// A baseline run: not a pull request, and of this tier (a full run also covers quick).
function isBaseline(run, tier) {
    const tiers = tier === 'quick' ? ['quick', 'full'] : [tier];
    return run.event !== 'pull_request' && tiers.some((name) => (run.display_title ?? '').startsWith(runTitlePrefix(name)));
}

// A queued or running full run on the branch: it covers a quick run, which would only compete for runners.
function isActiveFull(run) {
    return run.event !== 'pull_request' && (run.display_title ?? '').startsWith(runTitlePrefix('full'));
}

function decide({ event, sha, lastSha, changedFiles, patterns, tier = 'full', fullActive = false }) {
    if (event !== 'schedule') {
        return { run: true, reason: `${event} runs always run` };
    }
    if (tier === 'quick' && fullActive) {
        return { run: false, reason: 'a full run is queued or in progress and covers quick' };
    }
    if (!lastSha) {
        return { run: true, reason: 'no earlier successful run to compare with' };
    }
    if (lastSha === sha) {
        return { run: false, reason: `${sha.slice(0, 12)} already passed` };
    }
    if (changedFiles === null || changedFiles.length >= MAX_COMPARE_FILES) {
        return { run: true, reason: 'the change since the last green run could not be listed' };
    }
    const testable = changedFiles.find((file) => isTestable(file, patterns));
    if (testable) {
        return { run: true, reason: `${testable} changed since ${lastSha.slice(0, 12)}` };
    }
    return { run: false, reason: `only files the suite ignores changed since ${lastSha.slice(0, 12)}` };
}

function gh(args) {
    return JSON.parse(execFileSync('gh', ['api', ...args], { encoding: 'utf8' }));
}

function main() {
    const { EVENT, SHA, BRANCH, REPO, TIER } = process.env;
    let decision;
    try {
        const patterns = pushPatterns(fs.readFileSync(PACKAGE_WORKFLOW, 'utf8'));
        let lastSha = null;
        let changedFiles = null;
        let fullActive = false;
        if (EVENT === 'schedule') {
            if (TIER === 'quick') {
                fullActive = ['in_progress', 'queued'].some((status) =>
                    gh([`repos/${REPO}/actions/workflows/${WORKFLOW}/runs?branch=${BRANCH}&status=${status}&per_page=50`]).workflow_runs.some(isActiveFull)
                );
            }
            const runs = gh([`repos/${REPO}/actions/workflows/${WORKFLOW}/runs?branch=${BRANCH}&status=success&per_page=50`]);
            lastSha = runs.workflow_runs.find((run) => isBaseline(run, TIER))?.head_sha ?? null;
            if (lastSha && lastSha !== SHA) {
                try {
                    changedFiles = gh([`repos/${REPO}/compare/${lastSha}...${SHA}`]).files.map((file) => file.filename);
                } catch {
                    changedFiles = null;
                }
            }
        }
        decision = decide({ event: EVENT, sha: SHA, lastSha, changedFiles, patterns, tier: TIER, fullActive });
    } catch (error) {
        decision = { run: true, reason: `check failed (${error.message}); running` };
    }

    console.log(`${decision.run ? 'Run' : 'Skip'}: ${decision.reason}`);
    if (process.env.GITHUB_OUTPUT) {
        fs.appendFileSync(process.env.GITHUB_OUTPUT, `run=${decision.run}\nreason=${decision.reason}\n`);
    }
}

if (require.main === module) {
    main();
}

module.exports = { decide, isActiveFull, globToRegExp, isBaseline, isTestable, pushPatterns };
