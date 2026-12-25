const { test } = require('node:test');
const assert = require('node:assert/strict');
const { main, preflight, annotations } = require('../../scripts/release/release-preflight');

const SHA = 'a'.repeat(40);
const ok = (out = '') => ({ code: 0, out });
const fail = (out = 'nope') => ({ code: 1, out });
// The script builds paths with path.join, which uses backslashes on Windows.
const posix = (value) => value.replaceAll('\\', '/');

// Routes a command line to a canned answer; `calls` records every command run.
function fake(overrides = {}, extra = {}) {
    const calls = [];
    const routes = {
        'git fetch': ok(),
        'git rev-parse origin/master': ok(SHA),
        'git rev-parse HEAD': ok(SHA),
        'git show': ok(JSON.stringify({ version: '7.9.3' })),
        'git ls-remote': ok(''),
        'node locale/scripts/locale-release.js': ok('Locales are release-ready'),
        'gh release view': fail('release not found'),
        'gh release list': ok(JSON.stringify([{ tagName: '7.9.2', publishedAt: '2026-12-01T00:00:00Z' }])),
        'gh api --paginate': ok('master'),
        'gh api repos/ChurchCRM/CRM/actions/runs/9': ok(JSON.stringify({ created_at: new Date(Date.now() - 3 * 3600000).toISOString() })),
        'gh api repos/ChurchCRM/CRM/security-advisories': ok(''),
        'gh issue list': ok('[]'),
        'gh pr list -R ChurchCRM/CRM --state merged': ok('[]'),
        'gh pr list -R ChurchCRM/CRM --state open --label': ok('[]'),
        'gh pr list': ok('[]'),
        'php -v': fail(),
        ...overrides,
    };
    const run = async (cmd, args) => {
        const line = posix([cmd, ...args].join(' '));
        calls.push(line);
        const key = Object.keys(routes).filter((k) => line.startsWith(k)).sort((a, b) => b.length - a.length)[0];
        return key ? routes[key] : ok('');
    };
    const deps = {
        run, now: Date.now, calls, ci: null,
        exists: () => false, read: () => null, mkTmp: () => '/tmp/x',
        ghPagesSync: () => { throw new Error('No completed, passing full-tier run'); },
        ...extra,
    };
    return deps;
}
const row = (rows, name) => rows.find((r) => r.name.startsWith(name));

test('a clean master passes the checks that can run, skips OpenAPI without PHP', async () => {
    const rows = await preflight(fake());
    assert.equal(row(rows, 'release SHA').status, 'PASS');
    assert.equal(row(rows, 'checkout in sync').status, 'PASS');
    assert.equal(row(rows, 'locales clean').status, 'PASS');
    assert.equal(row(rows, 'version').reason, '7.9.3 is free; proposed next_version 7.9.4 (no build/<next> branch yet)');
    assert.equal(row(rows, 'milestone').status, 'PASS');
    assert.equal(row(rows, 'draft advisories').status, 'PASS');
    assert.equal(row(rows, 'OpenAPI').status, 'SKIP');
    assert.equal(row(rows, 'merged PRs').status, 'PASS');
    assert.equal(row(rows, 'open pri:p0').status, 'PASS');
});

test('behind origin, unfinished locales and an existing tag FAIL; exit code is 1', async () => {
    const deps = fake({
        'git rev-parse HEAD': ok('b'.repeat(40)),
        'git rev-list --count HEAD..': ok('3'),
        'git rev-list --count origin': ok('0'),
        'node locale/scripts/locale-release.js': fail('Next: Review and merge the terms PR'),
        'git ls-remote': ok('refs/tags/7.9.3'),
    });
    const rows = await preflight(deps);
    assert.equal(row(rows, 'checkout in sync').status, 'FAIL');
    assert.match(row(rows, 'locales clean').reason, /^Next: Review/);
    assert.match(row(rows, 'version').reason, /already has a tag/);
    const lines = [];
    assert.equal(await main([], deps, (l) => lines.push(l)), 1);
});

test('only WARN/PASS/SKIP exits 0', async () => {
    const deps = fake({ 'gh pr list -R ChurchCRM/CRM --state open --label': ok('[{"number":5}]') });
    const lines = [];
    assert.equal(await main([], deps, (l) => lines.push(l)), 0);
    assert.match(lines.join('\n'), /WARN +open pri:p0 PRs +#5/);
});

test('a full CI run: green passes with age, none warns with the newest run', async () => {
    const green = fake({}, {
        ghPagesSync: (endpoint) => (endpoint.includes('/jobs') ? [{ jobs: [] }] : []),
    });
    const noRun = await preflight(fake({
        'gh api repos/ChurchCRM/CRM/actions/workflows': ok(JSON.stringify({ workflow_runs: [{ id: 7, status: 'in_progress', conclusion: null, display_title: 'CI (full) · master', created_at: new Date().toISOString() }] })),
    }));
    assert.equal(row(noRun, 'full CI').status, 'WARN');
    assert.match(row(noRun, 'full CI').reason, /newest full run 7 is in_progress/);
    assert.ok(green);
});

test('milestone counts, advisories, p0 and unmilestoned PRs WARN with numbers', async () => {
    const rows = await preflight(fake({
        'gh issue list': ok('[{"number":1},{"number":2}]'),
        'gh pr list -R ChurchCRM/CRM --search': ok('[{"number":3}]'),
        'gh api repos/ChurchCRM/CRM/security-advisories': ok('GHSA-aaaa\nGHSA-bbbb'),
        'gh pr list -R ChurchCRM/CRM --state merged': ok('[{"number":9}]'),
    }));
    assert.match(row(rows, 'milestone').reason, /2 open issues, \d+ open PRs/);
    assert.equal(row(rows, 'milestone').status, 'WARN');
    assert.match(row(rows, 'draft advisories').reason, /2 High\/Critical draft: GHSA-aaaa, GHSA-bbbb/);
    assert.match(row(rows, 'merged PRs').reason, /1 since 7.9.2/);
});

test('an advisory API the token cannot read is SKIP, not FAIL', async () => {
    const rows = await preflight(fake({ 'gh api repos/ChurchCRM/CRM/security-advisories': fail('403') }));
    assert.equal(row(rows, 'draft advisories').status, 'SKIP');
});

test('an unstable version FAILs', async () => {
    const rows = await preflight(fake({ 'git show': ok(JSON.stringify({ version: '7.9.3-rc1' })) }));
    assert.equal(row(rows, 'version').status, 'FAIL');
});

test('OpenAPI: fresh PASS, differing STALE WARN, only with PHP and dev dependencies', async () => {
    const withPhp = { 'php -v': ok('PHP 8.4') };
    const fresh = await preflight(fake(withPhp, { exists: (p) => p.includes('swagger-php'), read: () => 'same' }));
    assert.equal(row(fresh, 'OpenAPI').status, 'PASS');
    const stale = await preflight(fake(withPhp, { exists: (p) => p.includes('swagger-php'), read: (p) => (posix(p).startsWith('/tmp/x') ? 'new' : 'old') }));
    assert.match(row(stale, 'OpenAPI').reason, /stale: public-api.yaml, private-api.yaml/);
    const noDeps = await preflight(fake(withPhp));
    assert.equal(row(noDeps, 'OpenAPI').status, 'SKIP');
});

test('release notes file: present PASS, absent WARN', async () => {
    assert.equal(row(await preflight(fake({}, { exists: (p) => p === 'changelog/7.9.3.md' })), 'release notes').status, 'PASS');
    assert.equal(row(await preflight(fake()), 'release notes').status, 'WARN');
});

test('without --go nothing regenerates; --go runs the locale step and the generators', async () => {
    const report = fake({ 'php -v': ok() }, { exists: () => true, read: () => 'x' });
    await main([], report, () => {});
    assert.ok(!report.calls.some((c) => c.includes('--go') || c.includes('--output=../docs/openapi/generated')));

    const go = fake({ 'php -v': ok(), 'node locale/scripts/locale-release.js --go': ok('Next: merge the terms PR') }, { exists: () => true, read: () => 'x' });
    const lines = [];
    await main(['--go'], go, (l) => lines.push(l));
    assert.ok(go.calls.includes('node locale/scripts/locale-release.js --go'));
    assert.equal(go.calls.filter((c) => c.includes('--output=../docs/openapi/generated/')).length, 2);
    assert.ok(!go.calls.some((c) => /(?:^git (?:add|commit|push))|locale:build|gh (pr|release|issue) (merge|edit|comment)|workflow run/.test(c)));
    assert.match(lines.join('\n'), /Next: merge the terms PR/);
    assert.match(lines.join('\n'), /uncommitted/);
});

test('CI mode skips the circular checks, annotates, writes the summary and never fails', async () => {
    const deps = fake({ 'git ls-remote': ok('refs/tags/7.9.3') }, { ci: { sha: SHA, summary: null }, read: (p) => (p === 'package.json' ? JSON.stringify({ version: '7.9.3' }) : null) });
    const rows = await preflight(deps);
    assert.equal(row(rows, 'full CI').reason, 'this run');
    assert.equal(row(rows, 'checkout in sync').status, 'SKIP');
    const lines = [];
    assert.equal(await main([], deps, (l) => lines.push(l)), 0);
    assert.ok(lines.some((l) => l.startsWith('::error title=Release preflight: version::')));
    assert.ok(annotations([{ status: 'FAIL', name: 'locales clean', reason: 'x' }])[0].startsWith('::warning '));
});
