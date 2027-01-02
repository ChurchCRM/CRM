#!/usr/bin/env node

/**
 * cypress/split-timings.json holds one duration per spec of the CI suites (api, ui, ui-admin, smoke). scripts/ci/shard-specs.js reads it
 * to give every shard about the same run time.
 *
 *   node scripts/ci/split-timings.js check
 *       Fails on a malformed file, a duplicate, an unsorted list, or an entry whose spec no
 *       longer exists. A spec missing from the file is fine: it gets the average duration.
 *
 *   node scripts/ci/split-timings.js update [--area api|ui|ui-admin|smoke] LOG...
 *       Rewrites the file from the "Run Finished" tables of Cypress job logs
 *       (gh run view --job <id> --log > job.log). Several logs of one spec are averaged.
 *       --area names the spec folder the following logs ran; it keeps a name that exists
 *       in two folders from being skipped as ambiguous.
 *
 *   node scripts/ci/split-timings.js update-run RUN_ID
 *       The same, from the passing root Cypress jobs of one Actions run (needs GH_TOKEN and GITHUB_REPOSITORY).
 *       Master CI runs it after each run and caches the file for later runs to shard by.
 *       The cache key carries the committed file's hash, so a committed correction wins:
 *       the next master quick run starts a fresh cache line from it.
 *
 *   node scripts/ci/split-timings.js shard-report RUN_ID
 *       Lists the run's Cypress shard durations against the 60-minute shard timeout in the
 *       step summary, slowest first.
 *
 *   node scripts/ci/split-timings.js shard-projection [--open-issue]
 *       Splits each whole-suite group by the recorded timings and reports every shard projected
 *       over 30 minutes. With --open-issue (needs GH_TOKEN and GITHUB_REPOSITORY) it opens one
 *       issue for the agent queue unless one is already open.
 */

const fs = require('fs');
const path = require('path');
const { GROUPS } = require('./test-tiers');
const { partition, readDurations } = require('./shard-specs');

const root = path.join(__dirname, '..', '..');
const timingsFile = path.join('cypress', 'split-timings.json');
const AREAS = ['api', 'ui', 'ui-admin', 'smoke'];
// Cypress spends about 2 s per spec file outside the spec: start-up and the row-count guard.
const PER_SPEC_OVERHEAD_MS = 2000;
// gh run view --log prints the escape byte as the two characters ^[.
const ANSI = /(?:\x1b|\^\[)\[[0-9;]*m/g;

function readIfPresent(read) {
    try {
        return read();
    } catch (error) {
        if (error.code === 'ENOENT') {
            return null;
        }
        throw error;
    }
}

function listSpecs(repo, area) {
    const dir = path.join(repo, 'cypress', 'e2e', area);
    const walk = (current) =>
        (readIfPresent(() => fs.readdirSync(current, { withFileTypes: true })) ?? []).flatMap((entry) => {
            const full = path.join(current, entry.name);
            if (entry.isDirectory()) {
                return walk(full);
            }
            return entry.name.endsWith('.spec.js') ? [path.relative(repo, full).split(path.sep).join('/')] : [];
        });
    return walk(dir);
}

function check(repo = root) {
    const file = path.join(repo, timingsFile);
    const problems = [];
    let parsed;
    try {
        parsed = JSON.parse(fs.readFileSync(file, 'utf8'));
    } catch (error) {
        return [`${timingsFile}: ${error.message}`];
    }
    if (!Array.isArray(parsed.durations)) {
        return [`${timingsFile}: "durations" must be an array`];
    }

    const seen = new Set();
    parsed.durations.forEach(({ spec, duration }, index) => {
        if (typeof spec !== 'string' || !Number.isInteger(duration) || duration <= 0) {
            problems.push(`${timingsFile}: entry ${index} needs a spec string and a positive integer duration (ms)`);
            return;
        }
        if (seen.has(spec)) {
            problems.push(`${timingsFile}: ${spec} is listed twice`);
        }
        seen.add(spec);
        if (!fs.existsSync(path.join(repo, spec))) {
            problems.push(`${timingsFile}: ${spec} does not exist; remove the entry`);
        }
        if (index > 0 && parsed.durations[index - 1].spec > spec) {
            problems.push(`${timingsFile}: ${spec} is out of order; keep the list sorted by spec`);
        }
    });
    return problems;
}

// Rows of the Cypress summary table. A long path wraps onto continuation lines.
function parseRunFinished(log) {
    const text = log
        .replace(ANSI, '')
        .replace(/^[^\t\n]*\t[^\t\n]*\t(?=\S+Z )/gm, '')
        .replace(/^\S+Z /gm, '');
    const start = text.indexOf('(Run Finished)');
    if (start === -1) {
        return [];
    }
    const rows = [];
    let current = null;
    text
        .slice(start)
        .split('\n')
        .filter((line) => line.includes('│'))
        .forEach((line) => {
            const body = line.trim().replace(/^│/, '').replace(/│$/, '').trimEnd();
            const match = /^\s*[✔✖!-]\s{1,3}(\S.*?)\s{2,}(?:(\d\d):(\d\d)|(\d+)ms)\s+(?:\d+|-)\s/.exec(`${body} `);
            if (match) {
                const seconds = match[4] === undefined ? Number(match[2]) * 60 + Number(match[3]) : Number(match[4]) / 1000;
                current = { name: match[1], seconds };
                rows.push(current);
            } else if (current && body.trim()) {
                current.name += body.trim();
            }
        });
    return rows;
}

// A log is a string, or { text, area } when the folder it ran is known.
function update(logs, repo = root) {
    const specs = AREAS.flatMap((area) => listSpecs(repo, area));
    const samples = {};
    logs.forEach((log) =>
        parseRunFinished(log.text ?? log).forEach(({ name, seconds }) => {
            const candidates = log.area ? specs.filter((spec) => spec.startsWith(`cypress/e2e/${log.area}/`)) : specs;
            const matches = candidates.filter((spec) => spec.endsWith(`/${name}`));
            if (matches.length === 1) {
                (samples[matches[0]] ||= []).push(seconds);
            }
        }),
    );

    const file = path.join(repo, timingsFile);
    const existing = readIfPresent(() => fs.readFileSync(file, 'utf8'));
    const previous = existing === null ? [] : JSON.parse(existing).durations;
    const merged = new Map(previous.filter(({ spec }) => specs.includes(spec)).map(({ spec, duration }) => [spec, duration]));
    Object.entries(samples).forEach(([spec, seconds]) => {
        const average = seconds.reduce((sum, value) => sum + value, 0) / seconds.length;
        merged.set(spec, Math.round(average * 1000) + PER_SPEC_OVERHEAD_MS);
    });

    const durations = [...merged].sort(([a], [b]) => (a < b ? -1 : 1)).map(([spec, duration]) => ({ spec, duration }));
    fs.writeFileSync(file, `${JSON.stringify({ durations }, null, 2)}\n`);
    return { updated: Object.keys(samples).length, total: durations.length };
}

// Smoke is a top-level job named "Smoke (root, PHP 8.4)"; other job names read "E2E testing / Staff UI shard 0 (root, PHP 8.4)"; runs before December 2026
// read "cypress / Staff UI / root / PHP 8.4 / shard 0".
const JOB_AREAS = { API: 'api', 'Admin UI': 'ui-admin', 'Staff UI': 'ui', Smoke: 'smoke' };

function jobArea(name) {
    const match = name.match(/^E2E testing \/ (.+?)(?: shard \d+)? \(root, /) ?? name.match(/\/ (API|Admin UI|Staff UI|Smoke) \/ root \//);
    if (name.startsWith('Smoke (root, ')) return 'smoke';
    return match ? JOB_AREAS[match[1]] ?? null : null;
}

// The cap is a hang guard; a balanced shard runs about 30 minutes.
const SHARD_CAP_MINUTES = 60;

// Markdown table of the Cypress shard jobs of a run, slowest first, against the
// shard timeout. Job names come from the API, so only plain characters reach the summary.
function shardReport(jobs, cap = SHARD_CAP_MINUTES) {
    const shards = jobs
        .filter(({ name, started_at: start, completed_at: end }) => /shard/i.test(name) && start && end)
        .map(({ name, conclusion, started_at: start, completed_at: end }) => ({
            name,
            conclusion,
            minutes: (Date.parse(end) - Date.parse(start)) / 60000,
        }))
        .sort((a, b) => b.minutes - a.minutes);
    if (!shards.length) {
        return '';
    }
    const rows = shards.map(
        ({ name, conclusion, minutes }) => `| ${name.replace(/[^\w ./()-]/g, '')} | ${conclusion} | ${minutes.toFixed(1)} | ${Math.round((minutes / cap) * 100)}% |`,
    );
    return [
        `### Cypress shard durations (timeout ${cap} min)`,
        '',
        '| Shard | Result | Minutes | Of timeout |',
        '| --- | --- | ---: | ---: |',
        ...rows,
        '',
    ].join('\n');
}

const GROUP_AREAS = { api: 'api', staff: 'ui', admin: 'ui-admin' };
const PROJECTION_LIMIT_MINUTES = 30;
const PROJECTION_ISSUE_TITLE = 'Rebalance Cypress shards: a projected shard runs over 30 minutes';

// Projected minutes of every shard of each whole-suite group, from the recorded timings.
function shardProjection(repo = root, limit = PROJECTION_LIMIT_MINUTES) {
    const durations = readDurations(path.join(repo, timingsFile));
    const over = [];
    for (const group of GROUPS) {
        const area = GROUP_AREAS[group.key];
        if (!area) continue;
        const specs = listSpecs(repo, area);
        for (let index = 0; index < group.shards; index += 1) {
            const { weight } = partition(specs, durations, group.shards, index);
            const minutes = weight / 60000;
            if (minutes > limit) over.push({ group: group.label, shard: index, minutes: Math.round(minutes * 10) / 10 });
        }
    }
    return over.sort((a, b) => b.minutes - a.minutes);
}

function projectionIssueBody(over, limit = PROJECTION_LIMIT_MINUTES) {
    return [
        `**BLUF:** the recorded spec timings project ${over.length} Cypress shard(s) over ${limit} minutes. Add shards or split the slowest specs so each shard is back under ${limit} minutes.`,
        '',
        '| Group | Shard | Projected minutes |',
        '| --- | ---: | ---: |',
        ...over.map(({ group, shard, minutes }) => `| ${group} | ${shard} | ${minutes} |`),
        '',
        'Opened by the master quick run (`split-timings.js shard-projection`). Shard counts live in `GROUPS` in `scripts/ci/test-tiers.js`.',
    ].join('\n');
}

async function openProjectionIssue(over, { repo = process.env.GITHUB_REPOSITORY, token = process.env.GH_TOKEN, fetchImpl = fetch } = {}) {
    const headers = { authorization: `Bearer ${token}`, accept: 'application/vnd.github+json' };
    const api = `https://api.github.com/repos/${repo}/issues`;
    let nextPage = `${api}?state=open&labels=build&per_page=100`;
    while (nextPage) {
        const existing = await fetchImpl(nextPage, { headers });
        if (!existing.ok) throw new Error(`GET issues: HTTP ${existing.status}`);
        if ((await existing.json()).some(({ title, pull_request }) => title === PROJECTION_ISSUE_TITLE && !pull_request)) return null;
        nextPage = existing.headers.get('link')?.match(/<([^>]+)>;\s*rel="next"/)?.[1];
    }
    const created = await fetchImpl(api, {
        method: 'POST',
        headers,
        body: JSON.stringify({ title: PROJECTION_ISSUE_TITLE, body: projectionIssueBody(over), labels: ['build', 'Performance'] }),
    });
    if (!created.ok) throw new Error(`POST issues: HTTP ${created.status}`);
    return (await created.json()).html_url;
}

function githubGet({ repo = process.env.GITHUB_REPOSITORY, token = process.env.GH_TOKEN, fetchImpl = fetch } = {}) {
    return async (url) => {
        const response = await fetchImpl(`https://api.github.com/repos/${repo}/actions/${url}`, {
            headers: { authorization: `Bearer ${token}`, accept: 'application/vnd.github+json' },
        });
        if (!response.ok) {
            throw new Error(`GET ${url}: HTTP ${response.status}`);
        }
        return response;
    };
}

async function runJobs(runId, options) {
    return (await (await githubGet(options)(`runs/${runId}/jobs?per_page=100`)).json()).jobs;
}

// Per-job log endpoints, because the run that calls this is still in progress and
// run-level logs (gh run view --log) exist only once the whole run ends.
async function runLogs(runId, options = {}) {
    const get = githubGet(options);
    const jobs = await runJobs(runId, options);
    const passed = jobs.filter(({ conclusion, name }) => conclusion === 'success' && jobArea(name));
    return Promise.all(passed.map(async ({ id, name }) => ({ text: await (await get(`jobs/${id}/logs`)).text(), area: jobArea(name) })));
}

if (require.main === module) {
    const [command = 'check', ...rest] = process.argv.slice(2);
    if (command === 'check') {
        const problems = check();
        problems.forEach((problem) => console.error(problem));
        process.exit(problems.length ? 1 : 0);
    } else if (command === 'update' && rest.length) {
        let area = null;
        const logs = [];
        for (let i = 0; i < rest.length; i += 1) {
            if (rest[i] === '--area') {
                area = rest[(i += 1)];
            } else {
                logs.push({ text: fs.readFileSync(rest[i], 'utf8'), area });
            }
        }
        const result = update(logs);
        console.log(`Updated ${result.updated} specs; ${result.total} in ${timingsFile}.`);
    } else if (command === 'update-run' && rest.length === 1) {
        runLogs(rest[0]).then((logs) => {
            if (!logs.length) {
                throw new Error(`Run ${rest[0]} has no passing root Cypress jobs to read.`);
            }
            const result = update(logs);
            console.log(`Read ${logs.length} job logs. Updated ${result.updated} specs; ${result.total} in ${timingsFile}.`);
        });
    } else if (command === 'shard-report' && rest.length === 1) {
        runJobs(rest[0]).then((jobs) => {
            const markdown = shardReport(jobs);
            console.log(markdown);
            if (process.env.GITHUB_STEP_SUMMARY && markdown) {
                fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY, `${markdown}\n`);
            }
        });
    } else if (command === 'shard-projection') {
        const over = shardProjection();
        if (!over.length) {
            console.log(`Every projected shard is under ${PROJECTION_LIMIT_MINUTES} minutes.`);
        } else {
            over.forEach(({ group, shard, minutes }) => console.log(`${group} shard ${shard}: ${minutes} min`));
            if (rest.includes('--open-issue')) {
                openProjectionIssue(over).then((url) => console.log(url ? `Opened ${url}` : 'An open issue already tracks this.'));
            }
        }
    } else {
        console.error('usage: split-timings.js check | update [--area NAME] LOG... | update-run RUN_ID | shard-report RUN_ID | shard-projection [--open-issue]');
        process.exit(2);
    }
}

module.exports = { check, jobArea, openProjectionIssue, parseRunFinished, projectionIssueBody, runLogs, shardProjection, shardReport, update };
