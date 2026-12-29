const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

function cell(value) {
    return String(value ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/\|/g, '&#124;').replace(/[\r\n]/g, ' ');
}

function seconds(start, end) {
    const duration = (Date.parse(end) - Date.parse(start)) / 1000;
    return Number.isFinite(duration) && duration >= 0 ? duration : null;
}

function duration(value) {
    return value === null ? '—' : `${Math.floor(value / 60)}m ${Math.floor(value % 60)}s`;
}

function render(jobs, artifacts, runUrl, cypressFailures = null, flakyTests = []) {
    const visible = jobs.filter(job => job.name !== 'test-summary');
    const lines = [
        '## Test overview', '',
        'Open a job for failed tests and logs. JUnit artifacts contain test results; debug artifacts contain screenshots and Docker/PHP logs.', '',
        '| Job | Result | Duration | Failed step |',
        '|-----|--------|---------:|-------------|',
    ];
    for (const job of visible) {
        const failures = (job.steps ?? []).filter(step => ['failure', 'cancelled', 'timed_out'].includes(step.conclusion));
        lines.push(`| [${cell(job.name)}](${job.html_url}) | ${cell(job.conclusion ?? job.status)} | ${duration(seconds(job.started_at, job.completed_at))} | ${failures.map(step => cell(step.name)).join('; ') || '—'} |`);
    }
    const steps = visible.flatMap(job => (job.steps ?? [])
        .filter(step => step.conclusion === 'success' && !/^(Post |Set up job$|Complete job$)/.test(step.name))
        .map(step => ({ job, step, seconds: seconds(step.started_at, step.completed_at) })))
        .filter(step => step.seconds > 0).sort((a, b) => b.seconds - a.seconds).slice(0, 10);
    lines.push('', '### Slowest completed steps', '', '| Job | Step | Duration |', '|-----|------|---------:|');
    for (const item of steps) {
        lines.push(`| [${cell(item.job.name)}](${item.job.html_url}) | ${cell(item.step.name)} | ${duration(item.seconds)} |`);
    }
    lines.push('', '### Cypress artifacts', '', '| Artifact | Size | Availability |', '|----------|-----:|--------------|');
    for (const artifact of artifacts.filter(item => item.name.startsWith('cypress-'))) {
        const label = cell(artifact.name);
        lines.push(`| ${artifact.expired ? label : `[${label}](${runUrl}/artifacts/${artifact.id})`} | ${(artifact.size_in_bytes / 1024 / 1024).toFixed(1)} MiB | ${artifact.expired ? 'Expired' : `Expires ${cell(artifact.expires_at)}`} |`);
    }
    if (cypressFailures !== null) lines.push('', ...renderCypressFailures(cypressFailures));
    if (flakyTests.length) {
        lines.push('', '### Passed only on retry', '', 'These tests failed once and passed on the retry. Fix them before they fail twice.', '', '| Spec | Test |', '|------|------|');
        for (const flaky of flakyTests) lines.push(`| ${cell(flaky.spec)} | ${cell(flaky.test)} |`);
    }
    return `${lines.join('\n')}\n`;
}

function renderCypressFailures(failures) {
    const lines = ['### Failing Cypress tests', ''];
    if (failures.length) {
        lines.push('| Spec | Test | Failure |', '|------|------|---------|');
        for (const failure of failures) {
            lines.push(`| ${cell(failure.spec)} | ${cell(failure.test)} | ${cell(failure.error || '—')} |`);
        }
    } else {
        lines.push('No failing Cypress tests were reported.');
    }
    return lines;
}

function xmlAttributes(tag) {
    const attributes = {};
    for (const match of tag.matchAll(/([\w:-]+)="([^"]*)"/g)) attributes[match[1]] = match[2];
    return attributes;
}

function decodeXml(value) {
    return value.replace(/&quot;/g, '"').replace(/&apos;|&#39;/g, "'")
        .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
}

function parseJUnitFailures(xml) {
    const failures = [];
    const suites = [];
    const tags = /<\/?(?:testsuite|testcase)\b[^>]*>/g;
    let match;
    while ((match = tags.exec(xml)) !== null) {
        const tag = match[0];
        if (tag.startsWith('</testsuite')) {
            suites.pop();
            continue;
        }
        if (tag.startsWith('<testsuite')) {
            const attributes = xmlAttributes(tag);
            suites.push(attributes.file || suites.at(-1) || '');
            if (tag.endsWith('/>')) suites.pop();
            continue;
        }

        const testCase = xmlAttributes(tag);
        if (tag.endsWith('/>')) continue;
        const close = xml.indexOf('</testcase>', tags.lastIndex);
        const body = close < 0 ? '' : xml.slice(tags.lastIndex, close);
        if (/<(?:failure|error)\b/.test(body)) {
            const message = body.match(/<(?:failure|error)\b[^>]*\bmessage="([^"]*)"/);
            const test = [testCase.classname, testCase.name].filter((value, index, all) => value && (!index || value !== all[0])).join(' › ');
            failures.push({
                spec: [...suites].reverse().find(Boolean) || '(spec path missing from JUnit)',
                test: decodeXml(test),
                error: message ? decodeXml(message[1]) : '',
            });
        }
        if (close >= 0) tags.lastIndex = close + '</testcase>'.length;
    }
    return failures;
}

function readFlakyTests(directory) {
    const flaky = [];
    const visit = current => {
        for (const entry of fs.readdirSync(current, { withFileTypes: true })) {
            const file = path.join(current, entry.name);
            if (entry.isDirectory()) visit(file);
            else if (entry.name === 'flaky.jsonl') flaky.push(...fs.readFileSync(file, 'utf8').split('\n').filter(Boolean).map(line => JSON.parse(line)));
        }
    };
    visit(directory);
    return flaky.sort((a, b) => `${a.spec} ${a.test}`.localeCompare(`${b.spec} ${b.test}`));
}

function readCypressFailures(directory) {
    const failures = [];
    const visit = current => {
        for (const entry of fs.readdirSync(current, { withFileTypes: true })) {
            const file = path.join(current, entry.name);
            if (entry.isDirectory()) visit(file);
            else if (entry.isFile() && entry.name.endsWith('.xml')) failures.push(...parseJUnitFailures(fs.readFileSync(file, 'utf8')));
        }
    };
    visit(directory);
    return failures.sort((a, b) => `${a.spec} ${a.test}`.localeCompare(`${b.spec} ${b.test}`));
}

const required = ['build', 'php-integration', 'smoke', 'cypress'];
const cypressGroups = ['smoke', 'cypress'];

function check(needs, skipGroups = [], draftPR = false, requiredGroups = required, unselected = []) {
    const gated = name => needs[name]?.result === 'skipped' && skipGroups.includes(name);
    // A draft PR never starts the Cypress groups, so a skipped Cypress group
    // is the expected state there, not a failure. Marking the PR ready starts
    // a fresh full run where the groups are required again. Only 'skipped' is
    // excused: a Cypress group that ran and failed still fails a draft.
    const draftSkipped = name => draftPR && cypressGroups.includes(name) && needs[name]?.result === 'skipped';
    const bad = requiredGroups.filter(name => needs[name]?.result !== 'success' && !gated(name) && !draftSkipped(name));
    if (!bad.length) {
        const skipped = requiredGroups.filter(gated);
        const note = skipped.length ? ` Groups skipped by the change filter: ${skipped.join(', ')}.` : '';
        const draftNote = requiredGroups.some(draftSkipped) ? ' Cypress groups skipped: draft PR (they run when the PR is marked ready).' : '';
        const selectionNote = unselected.length ? ` Cypress groups this diff cannot reach, not run: ${unselected.join(', ')}.` : '';
        return { ok: true, summary: `**Overall: ✅ PASSED**${note}${draftNote}${selectionNote}\n` };
    }
    return { ok: false, summary: `**Overall: ❌ FAILED**\nRequired groups did not pass: ${bad.map(name => `${name} (${cell(needs[name]?.result ?? 'missing')})`).join(', ')}.\n` };
}

function sleep(ms) {
    Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, ms);
}

// The overview is informational, but its GitHub API reads run in the gating
// summary job: one transient 5xx from `gh api` failed master run 47235608098
// even though every required test group had passed. Retry a failed read with
// backoff before giving up; a persistent failure still throws.
function retrySync(fn, attempts = 3, delayMs = 5000, sleepFn = sleep) {
    let lastError;
    for (let attempt = 1; attempt <= attempts; attempt++) {
        try {
            return fn();
        } catch (err) {
            lastError = err;
            if (attempt < attempts) sleepFn(delayMs * attempt);
        }
    }
    throw lastError;
}

function main() {
    const command = process.argv[2];
    if (command === 'junit' || command === 'junit-log') {
        const files = fs.globSync(process.argv[3]);
        const failures = files.flatMap(file => parseJUnitFailures(fs.readFileSync(file, 'utf8')));
        if (command === 'junit-log') {
            for (const failure of failures) {
                console.log('Cypress failure %j', failure);
            }
            if (!failures.length) console.log('No failing Cypress tests were reported in JUnit.');
            return;
        }
        const lines = files.length
            ? renderCypressFailures(failures)
            : ['No Cypress JUnit report files were found.'];
        fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY, `\n## ${cell(process.argv[4])}\n\n${lines.join('\n')}\n`);
        return;
    }
    if (process.argv[2] === 'check') {
        const list = value => (value || '').split(',').filter(Boolean);
        const requiredGroups = list(process.env.REQUIRED_GROUPS);
        const result = check(JSON.parse(process.env.NEEDS_JSON), list(process.env.SKIP_GROUPS), process.env.DRAFT_PR === 'true', requiredGroups.length ? requiredGroups : required, list(process.env.UNSELECTED_GROUPS));
        fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY, `\n${result.summary}`);
        process.exitCode = result.ok ? 0 : 1;
        return;
    }
    const repo = `/repos/${process.env.GITHUB_REPOSITORY}/actions/runs/${process.env.GITHUB_RUN_ID}`;
    const read = (endpoint, key) => retrySync(() => JSON.parse(execFileSync('gh', ['api', '--paginate', '--slurp', `${repo}${endpoint}`], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 })).flatMap(page => page[key]));
    const jobs = read(`/attempts/${process.env.GITHUB_RUN_ATTEMPT}/jobs?per_page=100`, 'jobs');
    const artifacts = read('/artifacts?per_page=100', 'artifacts');
    const runUrl = `${process.env.GITHUB_SERVER_URL}/${process.env.GITHUB_REPOSITORY}/actions/runs/${process.env.GITHUB_RUN_ID}`;
    const junitArtifacts = artifacts.filter(item => /^cypress-(junit|flaky)-/.test(item.name) && !item.expired);
    let cypressFailures = null;
    let flakyTests = [];
    if (junitArtifacts.length) {
        const directory = fs.mkdtempSync(path.join(require('node:os').tmpdir(), 'churchcrm-cypress-results-'));
        try {
            execFileSync('gh', ['run', 'download', process.env.GITHUB_RUN_ID, '--pattern', 'cypress-junit-*', '--pattern', 'cypress-flaky-*', '--dir', directory], { encoding: 'utf8' });
            cypressFailures = readCypressFailures(directory);
            flakyTests = readFlakyTests(directory);
        } finally {
            fs.rmSync(directory, { recursive: true, force: true });
        }
    }
    fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY, render(jobs, artifacts, runUrl, cypressFailures, flakyTests));
}

if (require.main === module) main();
module.exports = { render, check, retrySync, parseJUnitFailures, readCypressFailures, readFlakyTests };
