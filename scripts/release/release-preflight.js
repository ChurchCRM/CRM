#!/usr/bin/env node
'use strict';

/**
 * Release pre-flight: one table of what stands between master and a release (docs/maintainers/release-process.md).
 *
 *   npm run release:preflight                          report only; changes nothing
 *   node scripts/release/release-preflight.js --go     regenerate first (locale extraction, OpenAPI specs), then report
 *
 * --go dispatches `Locale: extract terms` (via locale-release.js --go) and rewrites docs/openapi/generated in the
 * working tree. It never commits, pushes, merges, approves or labels. Exit code 1 only when a check FAILs. Under GITHUB_ACTIONS it
 * skips the checks that would see the running CI, writes the table to the step summary, annotates WARN/FAIL lines and
 * always exits 0 (test-full-only.yml: findings never fail the run).
 */

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { execFile } = require('node:child_process');
const { releaseGate } = require('./release-ci-gate');
const { pickNextVersion } = require('./next-version');

const ROOT = path.join(__dirname, '..', '..');
const REPO = process.env.GH_REPO || 'ChurchCRM/CRM';
const STABLE = /^\d+\.\d+\.\d+$/;

const OPENAPI = [
    ['public-api.yaml', 'openapi-public-info.php', ['api/routes/public/']],
    ['private-api.yaml', 'openapi-private-info.php', ['--exclude=api/routes/public', 'api/routes/', 'admin/routes/api/', 'finance/routes/api/', 'finance/routes/money-in-out.php', 'kiosk/routes/api/', 'plugins/routes/api/']],
];

/** Never rejects: { code, out } so a failing command is data. */
function run(cmd, args, options = {}) {
    return new Promise((resolve) => {
        execFile(cmd, args, { cwd: ROOT, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024, ...options }, (error, stdout, stderr) => {
            resolve({ code: error ? (typeof error.code === 'number' ? error.code : 1) : 0, out: `${stdout || ''}${error ? stderr || '' : ''}`.trim() });
        });
    });
}

const result = (status, name, reason) => ({ status, name, reason });
const gh = (deps, ...args) => deps.run('gh', args);
const ghJson = async (deps, ...args) => {
    const r = await gh(deps, ...args);
    if (r.code !== 0) throw new Error(r.out.split('\n')[0] || 'gh failed');
    return JSON.parse(r.out || 'null');
};
const age = (iso, now) => {
    const hours = Math.round((now - Date.parse(iso)) / 3600000);
    return hours < 48 ? `${hours}h old` : `${Math.round(hours / 24)}d old`;
};

async function checkSync(deps, sha) {
    const head = (await deps.run('git', ['rev-parse', 'HEAD'])).out;
    if (head === sha) return result('PASS', 'checkout in sync', 'HEAD is origin/master');
    const behind = (await deps.run('git', ['rev-list', '--count', 'HEAD..origin/master'])).out;
    const ahead = (await deps.run('git', ['rev-list', '--count', 'origin/master..HEAD'])).out;
    return result('FAIL', 'checkout in sync', `HEAD ${head.slice(0, 10)} is ${behind} behind, ${ahead} ahead of origin/master; git pull --ff-only`);
}

async function checkLocales(deps) {
    const r = await deps.run('node', ['locale/scripts/locale-release.js']);
    if (r.code === 0) return result('PASS', 'locales clean', 'nothing untranslated, no terms PR open');
    const next = r.out.split('\n').find((line) => line.startsWith('Next:'));
    return result('FAIL', 'locales clean', next ?? 'npm run locale:release reports work left');
}

async function checkFullCi(deps, sha) {
    const getPages = (endpoint, key) => {
        const pages = deps.ghPagesSync(endpoint);
        return pages.flatMap((page) => page[key]);
    };
    try {
        const { full } = releaseGate(REPO, sha, getPages);
        const info = await ghJson(deps, 'api', `repos/${REPO}/actions/runs/${full.id}`);
        return result('PASS', 'full CI + ZIP', `run ${full.id} green, ${full.artifact}, ${age(info.created_at, deps.now())}`);
    } catch {
        const runs = await ghJson(deps, 'api', `repos/${REPO}/actions/workflows/build-test-package.yml/runs?head_sha=${sha}&per_page=50`).catch(() => null);
        const newest = (runs?.workflow_runs ?? []).find((item) => (item.display_title ?? '').includes('(full)'));
        const seen = newest ? `newest full run ${newest.id} is ${newest.status}/${newest.conclusion ?? 'pending'}, ${age(newest.created_at, deps.now())}` : 'no full run on this SHA';
        return result('WARN', 'full CI + ZIP', `${seen}`);
    }
}

async function checkVersion(deps) {
    const pkg = deps.ci ? { out: deps.read('package.json') } : await deps.run('git', ['show', 'origin/master:package.json']);
    const version = JSON.parse(pkg.out).version;
    if (!STABLE.test(version)) return { version, results: [result('FAIL', 'version', `${version} is not a stable X.Y.Z`)] };
    const release = await gh(deps, 'release', 'view', version, '-R', REPO);
    const tag = await deps.run('git', ['ls-remote', '--tags', 'origin', version]);
    if (release.code === 0 || tag.out) return { version, results: [result('FAIL', 'version', `${version} already has a ${release.code === 0 ? 'release' : 'tag'}`)] };
    const branches = (await gh(deps, 'api', '--paginate', `repos/${REPO}/branches?per_page=100`, '--jq', '.[].name')).out.split('\n');
    const next = pickNextVersion(version, version, branches) ?? `${version.replace(/\d+$/, (n) => Number(n) + 1)} (no build/<next> branch yet)`;
    return { version, results: [result('PASS', 'version', `${version} is free; proposed next_version ${next}`)] };
}

async function checkMilestone(deps, version) {
    const open = async (kind) => (await ghJson(deps, kind, 'list', '-R', REPO, '--search', `milestone:"${version}"`, '--state', 'open', '--limit', '200', '--json', 'number')).length;
    try {
        const [issues, prs] = await Promise.all([open('issue'), open('pr')]);
        return result(issues + prs ? 'WARN' : 'PASS', `milestone ${version}`, `${issues} open issues, ${prs} open PRs`);
    } catch (error) {
        return result('WARN', `milestone ${version}`, `no milestone or unreadable: ${error.message}`);
    }
}

async function checkAdvisories(deps) {
    const r = await gh(deps, 'api', `repos/${REPO}/security-advisories?state=draft`, '--paginate', '--jq', '.[] | select(.severity=="high" or .severity=="critical") | .ghsa_id');
    if (r.code !== 0) return result('SKIP', 'draft advisories', 'token cannot read advisories');
    const ids = r.out.split('\n').filter(Boolean);
    return result(ids.length ? 'WARN' : 'PASS', 'draft advisories', ids.length ? `${ids.length} High/Critical draft: ${ids.join(', ')}` : 'no High/Critical drafts');
}

function openapiCommands(outDir) {
    return OPENAPI.map(([file, info, scan]) => ['php', ['../docs/openapi/generate.php', `--output=${path.join(outDir, file)}`, '--format=yaml', ...scan.filter((a) => a.startsWith('--')), `../docs/openapi/${info}`, ...scan.filter((a) => !a.startsWith('--'))]]);
}

async function openapiReady(deps) {
    return (await deps.run('php', ['-v'])).code === 0 && deps.exists('src/vendor/zircote/swagger-php');
}

async function checkOpenApi(deps) {
    if (!(await openapiReady(deps))) return result('SKIP', 'OpenAPI specs fresh', 'needs PHP and composer dev dependencies in src/');
    const tmp = deps.mkTmp();
    for (const [cmd, args] of openapiCommands(tmp)) {
        const r = await deps.run(cmd, args, { cwd: path.join(ROOT, 'src') });
        if (r.code !== 0) return result('WARN', 'OpenAPI specs fresh', `generator failed: ${r.out.split('\n')[0]}`);
    }
    const stale = OPENAPI.map(([file]) => file).filter((file) => deps.read(path.join(tmp, file)) !== deps.read(path.join('docs/openapi/generated', file)));
    return result(stale.length ? 'WARN' : 'PASS', 'OpenAPI specs fresh', stale.length ? `stale: ${stale.join(', ')} (--go regenerates)` : 'generated specs match the routes');
}

async function checkChangelog(deps, version) {
    return deps.exists(`changelog/${version}.md`)
        ? result('PASS', 'release notes file', `changelog/${version}.md present`)
        : result('WARN', 'release notes file', `changelog/${version}.md not written yet (written after Phase 2)`);
}

async function checkUnmilestoned(deps) {
    const last = await ghJson(deps, 'release', 'list', '-R', REPO, '--exclude-drafts', '--exclude-pre-releases', '--limit', '1', '--json', 'tagName,publishedAt');
    if (!last?.[0]) return result('SKIP', 'merged PRs w/o milestone', 'no published release found');
    const prs = await ghJson(deps, 'pr', 'list', '-R', REPO, '--state', 'merged', '--search', `merged:>${last[0].publishedAt} no:milestone -label:Localization`, '--limit', '200', '--json', 'number');
    return result(prs.length ? 'WARN' : 'PASS', 'merged PRs w/o milestone', `${prs.length} since ${last[0].tagName} (2.5 audit)`);
}

async function checkP0(deps) {
    const prs = await ghJson(deps, 'pr', 'list', '-R', REPO, '--state', 'open', '--label', 'pri:p0', '--json', 'number');
    return result(prs.length ? 'WARN' : 'PASS', 'open pri:p0 PRs', prs.length ? prs.map((p) => `#${p.number}`).join(' ') : 'none');
}

const guarded = (name, fn) => fn().catch((error) => result('WARN', name, `check failed: ${String(error.message).split('\n')[0]}`));

async function preflight(deps) {
    await deps.run('git', ['fetch', '--quiet', 'origin', 'master']);
    const sha = deps.ci ? deps.ci.sha : (await deps.run('git', ['rev-parse', 'origin/master'])).out;
    const versionInfo = await guarded('version', () => checkVersion(deps));
    const { version, results: versionResults } = versionInfo.results ? versionInfo : { version: null, results: [versionInfo] };
    const rows = await Promise.all([
        deps.ci ? result('SKIP', 'checkout in sync', 'CI checkout') : guarded('checkout in sync', () => checkSync(deps, sha)),
        guarded('locales clean', () => checkLocales(deps)),
        deps.ci ? result('SKIP', 'full CI + ZIP', 'this run') : guarded('full CI + ZIP', () => checkFullCi(deps, sha)),
        Promise.resolve(versionResults[0]),
        version && STABLE.test(version) ? guarded('milestone', () => checkMilestone(deps, version)) : result('SKIP', 'milestone', 'no stable version'),
        guarded('draft advisories', () => checkAdvisories(deps)),
        guarded('OpenAPI specs fresh', () => checkOpenApi(deps)),
        version ? guarded('release notes file', () => checkChangelog(deps, version)) : result('SKIP', 'release notes file', 'no version'),
        guarded('merged PRs w/o milestone', () => checkUnmilestoned(deps)),
        guarded('open pri:p0 PRs', () => checkP0(deps)),
    ]);
    return [result('PASS', 'release SHA', sha.slice(0, 10) + ' (origin/master HEAD)'), ...rows];
}

/** The regeneration steps; each returns what it started and what the human must do next. */
async function regenerate(deps) {
    const notes = [];
    const locale = await deps.run('node', ['locale/scripts/locale-release.js', '--go']);
    notes.push(`locale: ran locale:release --go (extract terms dispatched). ${locale.out.split('\n').find((l) => l.startsWith('Next:')) ?? 'Locales are release-ready.'}`);
    if (await openapiReady(deps)) {
        for (const [cmd, args] of openapiCommands('../docs/openapi/generated')) {
            const r = await deps.run(cmd, args, { cwd: path.join(ROOT, 'src') });
            if (r.code !== 0) notes.push(`openapi: generator failed: ${r.out.split('\n')[0]}`);
        }
        notes.push('openapi: docs/openapi/generated rewritten in the working tree, uncommitted. Review `git diff docs/openapi/generated`; it lands through the bot PR or the release PR.');
    } else {
        notes.push('openapi: skipped, needs PHP and composer dev dependencies in src/ (composer install).');
    }
    return notes;
}

/** Only a wrong version or an existing tag blocks a release; every other finding is a warning. */
const blocker = (row) => row.status === 'FAIL' && row.name === 'version';

function annotations(rows) {
    return rows.filter((r) => r.status === 'WARN' || r.status === 'FAIL')
        .map((r) => `::${blocker(r) ? 'error' : 'warning'} title=Release preflight: ${r.name}::${r.reason}`);
}

const format = (rows) => rows.map((r) => `${r.status.padEnd(4)}  ${r.name.padEnd(26)}  ${r.reason}`).join('\n');

function realDeps() {
    return {
        run,
        now: Date.now,
        exists: (p) => fs.existsSync(path.join(ROOT, p)),
        read: (p) => { try { return fs.readFileSync(path.isAbsolute(p) ? p : path.join(ROOT, p), 'utf8'); } catch { return null; } },
        mkTmp: () => fs.mkdtempSync(path.join(os.tmpdir(), 'openapi-')),
        ci: process.env.GITHUB_ACTIONS ? { sha: process.env.GITHUB_SHA, summary: process.env.GITHUB_STEP_SUMMARY } : null,
        ghPagesSync: (endpoint) => JSON.parse(require('node:child_process').execFileSync('gh', ['api', endpoint, '--paginate', '--slurp'], { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 })),
    };
}

async function main(argv = process.argv.slice(2), deps = realDeps(), out = console.log) {
    if (argv.includes('--go')) {
        for (const note of await regenerate(deps)) out(`- ${note}`);
        out('Re-checking...\n');
    }
    const rows = await preflight(deps);
    out(format(rows));
    if (deps.ci) {
        for (const line of annotations(rows)) out(line);
        if (deps.ci.summary) fs.appendFileSync(deps.ci.summary, `## Release preflight\n\n\`\`\`\n${format(rows)}\n\`\`\`\n`);
        return 0;
    }
    return rows.some((r) => r.status === 'FAIL') ? 1 : 0;
}

if (require.main === module) main().then((code) => { process.exitCode = code; });

module.exports = { main, preflight, regenerate, format, annotations };
