const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test } = require('node:test');
const { check, jobArea, parseRunFinished, runLogs, shardReport, update } = require('../../scripts/ci/split-timings');

function repoWith(specs, durations) {
    const repo = fs.mkdtempSync(path.join(os.tmpdir(), 'split-timings-'));
    specs.forEach((spec) => {
        fs.mkdirSync(path.dirname(path.join(repo, spec)), { recursive: true });
        fs.writeFileSync(path.join(repo, spec), '');
    });
    fs.mkdirSync(path.join(repo, 'cypress'), { recursive: true });
    if (durations) {
        fs.writeFileSync(path.join(repo, 'cypress', 'split-timings.json'), JSON.stringify({ durations }));
    }
    return repo;
}

const LOG = [
    '2026-10-22T09:31:04.7Z   (\u001b[4m\u001b[1mRun Finished\u001b[22m\u001b[24m)',
    '2026-10-22T09:31:04.8Z   │ ✔  avatar-click.spec.js                     00:13       13       13        -        -        - │',
    '2026-10-22T09:31:04.8Z   │ ✔  communication/communication.admin-m      01:04        2        2        -        -        - │',
    '2026-10-22T09:31:04.8Z   │    enu.spec.js                                                                                 │',
    '2026-10-22T09:31:04.8Z   │ ✔  public/public.calendar.spec.js           963ms        5        5        -        -        - │',
].join('\n');

test('parseRunFinished joins a wrapped path and reads minutes, seconds and milliseconds', () => {
    assert.deepEqual(parseRunFinished(LOG), [
        { name: 'avatar-click.spec.js', seconds: 13 },
        { name: 'communication/communication.admin-menu.spec.js', seconds: 64 },
        { name: 'public/public.calendar.spec.js', seconds: 0.963 },
    ]);
});

test('parseRunFinished reads the job and step prefix that gh run view --log adds', () => {
    const log = [
        'test-root\tRun Cypress\t2026-10-22T09:31:04.7Z   (Run Finished)',
        'test-root\tRun Cypress\t2026-10-22T09:31:04.8Z   │ ✔  avatar-click.spec.js                     00:13       13       13        -        -        - │',
    ].join('\n');
    assert.deepEqual(parseRunFinished(log), [{ name: 'avatar-click.spec.js', seconds: 13 }]);
});

test('check passes a sorted file of existing specs', () => {
    const repo = repoWith(['cypress/e2e/ui/a.spec.js', 'cypress/e2e/ui/b.spec.js'], [
        { spec: 'cypress/e2e/ui/a.spec.js', duration: 1000 },
        { spec: 'cypress/e2e/ui/b.spec.js', duration: 2000 },
    ]);
    assert.deepEqual(check(repo), []);
});

test('check reports a deleted spec, a duplicate, a bad duration and a wrong order', () => {
    const repo = repoWith(['cypress/e2e/ui/a.spec.js', 'cypress/e2e/ui/b.spec.js'], [
        { spec: 'cypress/e2e/ui/b.spec.js', duration: 2000 },
        { spec: 'cypress/e2e/ui/a.spec.js', duration: 1000 },
        { spec: 'cypress/e2e/ui/a.spec.js', duration: 1000 },
        { spec: 'cypress/e2e/ui/gone.spec.js', duration: 1000 },
        { spec: 'cypress/e2e/ui/c.spec.js', duration: 0 },
    ]);
    const problems = check(repo).join('\n');
    assert.match(problems, /listed twice/);
    assert.match(problems, /does not exist/);
    assert.match(problems, /positive integer duration/);
    assert.match(problems, /out of order/);
});

test('check reports a missing file', () => {
    assert.equal(check(repoWith([], null)).length, 1);
});

test('update averages samples, keeps other entries and drops deleted specs', () => {
    const repo = repoWith(['cypress/e2e/ui/a.spec.js', 'cypress/e2e/ui-admin/b.spec.js', 'cypress/e2e/ui/c.spec.js'], [
        { spec: 'cypress/e2e/ui/c.spec.js', duration: 5000 },
        { spec: 'cypress/e2e/ui/gone.spec.js', duration: 9000 },
    ]);
    const row = (name, time) => `│ ✔  ${name}   ${time}   1   1   -   -   - │`;
    const logs = [
        `(Run Finished)\n${row('a.spec.js', '00:10')}\n${row('b.spec.js', '00:30')}`,
        `(Run Finished)\n${row('a.spec.js', '00:20')}`,
    ];
    assert.deepEqual(update(logs, repo), { updated: 2, total: 3 });
    const written = JSON.parse(fs.readFileSync(path.join(repo, 'cypress', 'split-timings.json'), 'utf8')).durations;
    assert.deepEqual(written, [
        { spec: 'cypress/e2e/ui-admin/b.spec.js', duration: 32000 },
        { spec: 'cypress/e2e/ui/a.spec.js', duration: 17000 },
        { spec: 'cypress/e2e/ui/c.spec.js', duration: 5000 },
    ]);
});

test('update reads a name that exists in two folders when the folder is given', () => {
    const repo = repoWith(['cypress/e2e/api/people/a.spec.js', 'cypress/e2e/ui/people/a.spec.js'], null);
    const log = '(Run Finished)\n│ ✔  people/a.spec.js   00:10   1   1   -   -   - │';
    assert.deepEqual(update([{ text: log, area: 'api' }], repo), { updated: 1, total: 1 });
    assert.deepEqual(update([log], repo), { updated: 0, total: 1 });
    const written = JSON.parse(fs.readFileSync(path.join(repo, 'cypress', 'split-timings.json'), 'utf8')).durations;
    assert.deepEqual(written, [{ spec: 'cypress/e2e/api/people/a.spec.js', duration: 12000 }]);
});

test('parseRunFinished reads the ^[ escapes that gh run view --log prints', () => {
    const log = 'job\tUNKNOWN STEP\t2026-12-22T03:20:00.8Z   (^[[4m^[[1mRun Finished^[[22m^[[24m)\n'
        + 'job\tUNKNOWN STEP\t2026-12-22T03:20:00.9Z ^[[90m  │^[[39m ^[[32m✔^[[39m  ^[[0madmin.sidebar-nav.spec.js^[[0m                ^[[90m09:13^[[39m        ^[[0m2^[[0m        ^[[32m2^[[39m        ^[[90m-^[[39m        ^[[90m-^[[39m        ^[[90m-^[[39m ^[[90m│^[[39m';
    assert.deepEqual(parseRunFinished(log), [{ name: 'admin.sidebar-nav.spec.js', seconds: 553 }]);
});

test('jobArea maps the quick CI root Cypress jobs to their spec folder', () => {
    assert.equal(jobArea('cypress / API / root / PHP 8.4 / shard 0 / Cypress'), 'api');
    assert.equal(jobArea('cypress / Admin UI / root / PHP 8.4 / shard 1 / Cypress'), 'ui-admin');
    assert.equal(jobArea('cypress / Smoke / root / PHP 8.4 / shard 0 / Cypress smoke (root, PHP 8.4)'), 'smoke');
    assert.equal(jobArea('Smoke (root, PHP 8.4)'), 'smoke');
    assert.equal(jobArea('cypress / Staff UI / root / PHP 8.4 / shard 2 / Cypress'), 'ui');
    assert.equal(jobArea('cypress / Admin UI / root / PHP 8.4 / shard 0 / Cypress admin-ui-shard-0 (root, PHP 8.4)'), 'ui-admin');
    assert.equal(jobArea('cypress / test-new-system (8.4)'), null);
    assert.equal(jobArea('build'), null);
});

test('runLogs reads each passing job log while its own run is still in progress', async () => {
    const requested = [];
    const fetchImpl = async (url) => {
        requested.push(url.replace('https://api.github.com/repos/o/r/actions/', ''));
        if (url.endsWith('/jobs?per_page=100')) {
            const jobs = [
                { id: 1, conclusion: 'success', name: 'cypress / API / root / PHP 8.4 / shard 0 / Cypress' },
                { id: 2, conclusion: 'failure', name: 'cypress / Staff UI / root / PHP 8.4 / shard 0 / Cypress' },
                { id: 3, conclusion: null, name: 'split-timings' },
            ];
            return { ok: true, json: async () => ({ status: 'in_progress', jobs }) };
        }
        return { ok: true, text: async () => `log of ${url.split('/').at(-2)}` };
    };
    const logs = await runLogs('42', { repo: 'o/r', token: 't', fetchImpl });
    assert.deepEqual(logs, [{ text: 'log of 1', area: 'api' }]);
    assert.deepEqual(requested, ['runs/42/jobs?per_page=100', 'jobs/1/logs']);
});

test('runLogs fails on an HTTP error instead of saving partial timings', async () => {
    const fetchImpl = async () => ({ ok: false, status: 403 });
    await assert.rejects(runLogs('42', { repo: 'o/r', token: 't', fetchImpl }), /HTTP 403/);
});

test('shardReport lists shards slowest first with plain-character names', () => {
    const job = (name, minutes, conclusion = 'success') => ({
        name,
        conclusion,
        started_at: '2026-12-22T05:00:00Z',
        completed_at: new Date(Date.parse('2026-12-22T05:00:00Z') + minutes * 60000).toISOString(),
    });
    const jobs = [job('cypress / API / root / PHP 8.4 / shard 0 / Cypress', 25), job('PHP 8.5 / root / admin-ui-shard-1\n::error::|x', 45.3, 'cancelled'), job('build', 6)];
    const markdown = shardReport(jobs);
    const rows = markdown.split('\n').filter((line) => line.startsWith('| ') && !line.startsWith('| Shard') && !line.startsWith('| ---'));
    assert.deepEqual(rows, ['| PHP 8.5 / root / admin-ui-shard-1errorx | cancelled | 45.3 | 76% |', '| cypress / API / root / PHP 8.4 / shard 0 / Cypress | success | 25.0 | 42% |']);
    assert.equal(shardReport([job('build', 6), { name: 'shard 9', started_at: '2026-12-22T05:00:00Z', completed_at: null }]), '');
});

test('CI runs PHP integration on every push and folds the timing refresh into test-summary', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/build-test-package.yml'), 'utf8');
    const job = (id) => workflow.split(`\n  ${id}:\n`)[1].split(/\n  \S/)[0];
    assert.match(job('php-integration'), /if: \$\{\{ github\.event_name == 'push' \|\| needs\.changes\.outputs\.run_integration == 'true' \}\}/);
    // The refresh is steps of the summary job, never a standalone job, and
    // the gate's needs list must not grow it back.
    assert.doesNotMatch(workflow, /\n  split-timings:\n/);
    const summary = job('test-summary');
    assert.doesNotMatch(summary.split('\n')[0], /split-timings/);
    const fold = summary.slice(summary.indexOf('- name: Restore shard timings'), summary.indexOf('- name: Check required test groups'));
    // Every fold step runs only on master quick runs after a green Cypress run
    // (the full tier's PHP 8.5 shards would skew the root timings) and can
    // never fail the gate: the condition and continue-on-error ride along.
    const condition = /if: \$\{\{ needs\.changes\.outputs\.tier == 'quick' && github\.ref == 'refs\/heads\/master' && needs\.cypress\.result == 'success'/g;
    assert.equal([...fold.matchAll(condition)].length, 3);
    assert.equal([...fold.matchAll(/continue-on-error: true/g)].length, 3);
    assert.match(fold, /actions\/cache\/restore@/);
    assert.match(fold, /update-run "\$RUN_ID"/);
    assert.match(fold, /actions\/cache\/save@/);
    assert.match(fold, /key: \$\{\{ steps\.timings\.outputs\.cache-primary-key \}\}/);
});


test('shardProjection lists shards projected over 30 minutes and ignores balanced ones', () => {
    const { shardProjection } = require('../../scripts/ci/split-timings');
    const specs = ['cypress/e2e/ui/a.spec.js', 'cypress/e2e/ui/b.spec.js'];
    const slow = repoWith(specs, specs.map((spec) => ({ spec, duration: 60 * 60000 })));
    const over = shardProjection(slow);
    assert.ok(over.length > 0);
    assert.equal(over[0].group, 'Staff UI');
    const fast = repoWith(specs, specs.map((spec) => ({ spec, duration: 1000 })));
    assert.deepEqual(shardProjection(fast), []);
});

test('two serialized projection attempts leave one open alert', async () => {
    const { openProjectionIssue, shardProjection } = require('../../scripts/ci/split-timings');
    const spec = 'cypress/e2e/ui/slow.spec.js';
    const over = shardProjection(repoWith([spec], [{ spec, duration: 41.2 * 60000 }]));
    const issues = [];
    const fetchImpl = async (_url, { method, body }) => {
        if (method === 'POST') {
            const issue = { ...JSON.parse(body), html_url: 'https://example.test/1' };
            issues.push(issue);
            return Response.json(issue, { status: 201 });
        }
        return Response.json(issues);
    };
    const opts = { repo: 'o/r', token: 't', fetchImpl };
    assert.equal(await openProjectionIssue(over, opts), 'https://example.test/1');
    assert.equal(await openProjectionIssue(over, opts), null);
    assert.equal(issues.length, 1);
    assert.equal(issues[0].title, 'Rebalance Cypress shards: a projected shard runs over 30 minutes');
    assert.match(issues[0].body, /Staff UI \| 0 \| 41\.2/);
});

test('an open alert on a later issues page suppresses creation', async () => {
    const { openProjectionIssue } = require('../../scripts/ci/split-timings');
    const over = [{ group: 'Staff UI', shard: 0, minutes: 41.2 }];
    const title = 'Rebalance Cypress shards: a projected shard runs over 30 minutes';
    const first = 'https://api.github.com/repos/o/r/issues?state=open&labels=build&per_page=100';
    const second = 'https://api.github.com/repositories/42/issues?state=open&labels=build&per_page=100&page=2';
    const calls = [];
    const fetchImpl = async (url, { method }) => {
        assert.equal(method ?? 'GET', 'GET');
        calls.push(url);
        if (url === first) {
            const unrelatedIssues = Array.from({ length: 99 }, (_, index) => ({ title: `Build issue ${index + 1}` }));
            return Response.json([...unrelatedIssues, { title, pull_request: {} }], {
                headers: { link: `<${second}>; rel="next", <${second}>; rel="last"` },
            });
        }
        assert.equal(url, second);
        return Response.json([{ title }], { headers: { link: `<${first}>; rel="prev"` } });
    };
    assert.equal(await openProjectionIssue(over, { repo: 'o/r', token: 't', fetchImpl }), null);
    assert.deepEqual(calls, [first, second]);
});
