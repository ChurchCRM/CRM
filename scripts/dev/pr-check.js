#!/usr/bin/env node
// Runs what a PR needs before review and prints the validation block for the
// PR body: lint, the Cypress specs this branch changes (plus any named), and
// screenshots of the named pages in light and dark at three widths. A console
// error, horizontal scroll or a page that does not load fails the run.
//
//   node scripts/dev/pr-check.js [--spec <file>]... [--page </path>]... [--base <ref>]
//   bash scripts/dev/pr-check.sh ...   # same, on a Linux or macOS host with only Docker
//
// Specs and screenshots run against the stack at http://localhost/ (or
// CYPRESS_BASE_URL) from the Cypress and Playwright images that match
// node_modules, so the host needs Docker and nothing else.
'use strict';

const { spawn, spawnSync } = require('node:child_process');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '../..');
const OUT_DIR = 'pr-screenshots';

function parseArgs(argv) {
    const opts = { specs: [], pages: [], base: 'origin/master' };
    for (let i = 0; i < argv.length; i++) {
        const flag = argv[i];
        const value = argv[i + 1];
        if (!['--spec', '--page', '--base'].includes(flag) || value === undefined) {
            throw new Error(`Unknown or incomplete option: ${flag}\nUsage: pr-check [--spec <file>]... [--page </path>]... [--base <ref>]`);
        }
        i++;
        if (flag === '--spec') opts.specs.push(...value.split(',').filter(Boolean));
        if (flag === '--page') opts.pages.push(value);
        if (flag === '--base') opts.base = value;
    }
    return opts;
}

function git(args) {
    const result = spawnSync('git', args, { cwd: ROOT, encoding: 'utf8' });
    return result.status === 0 ? result.stdout.trim() : '';
}

function isSpec(file) {
    return /^cypress\/e2e\/.*\.spec\.(js|ts)$/.test(file);
}

// The dev stack serves the seeded app that these configs test. Other suites
// (new-system, upgrade, locale) need their own stack and run in CI.
const SUITES = [
    { dir: 'cypress/e2e/ui-admin/', config: 'cypress/configs/docker-admin.config.ts', label: 'Cypress (admin UI)' },
    { dir: 'cypress/e2e/api/', config: 'cypress/configs/docker.config.ts', label: 'Cypress' },
    { dir: 'cypress/e2e/ui/', config: 'cypress/configs/docker.config.ts', label: 'Cypress' },
];

function groupSpecs(specs) {
    const runs = [];
    const other = [];
    for (const spec of specs) {
        const suite = SUITES.find((s) => spec.startsWith(s.dir));
        if (!suite) {
            other.push(spec);
            continue;
        }
        const run = runs.find((r) => r.config === suite.config);
        if (run) run.specs.push(spec);
        else runs.push({ config: suite.config, label: suite.label, specs: [spec] });
    }
    return { runs, other };
}

function changedSpecs(base) {
    const mergeBase = git(['merge-base', 'HEAD', base]);
    const changed = mergeBase ? git(['diff', '--name-only', '--diff-filter=AMR', mergeBase, '--', 'cypress/e2e']) : '';
    const untracked = git(['ls-files', '--others', '--exclude-standard', '--', 'cypress/e2e']);
    return [...changed.split('\n'), ...untracked.split('\n')].filter(isSpec);
}

function userArgs() {
    // Windows has no uid; Docker Desktop maps file ownership itself.
    return process.getuid ? ['-u', `${process.getuid()}:${process.getgid()}`] : [];
}

// The dev webserver container, when it mounts this checkout. A marker file
// proves it on any OS, where host mount paths are reported in other formats.
function devContainer() {
    const ps = spawnSync('docker', ['compose', '-f', 'docker/docker-compose.dev.yaml', 'ps', '-q', 'webserver'], { cwd: ROOT, encoding: 'utf8' });
    const cid = ps.status === 0 ? ps.stdout.trim() : '';
    if (!cid) return null;
    const probe = path.join(ROOT, '.dev-container-probe');
    const nonce = crypto.randomUUID();
    fs.writeFileSync(probe, nonce);
    try {
        const seen = spawnSync('docker', ['exec', cid, 'cat', '/home/ChurchCRM/.dev-container-probe'], { encoding: 'utf8' });
        return seen.stdout === nonce ? cid : null;
    } finally {
        fs.rmSync(probe, { force: true });
    }
}

function lintCommand(cid, hasNpm) {
    if (cid) {
        return {
            where: 'dev container',
            cmd: 'docker',
            args: ['exec', ...userArgs(), '-e', 'HOME=/tmp/host-user', '-e', 'TMPDIR=/tmp/host-user/tmp', cid, 'bash', '-c',
                'mkdir -p "$TMPDIR" && cd /home/ChurchCRM && npm run --silent lint'],
        };
    }
    if (hasNpm) return { where: 'host', cmd: 'npm', args: ['run', '--silent', 'lint'] };
    return null;
}

function packageVersion(name) {
    const file = path.join(ROOT, 'node_modules', name, 'package.json');
    if (!fs.existsSync(file)) throw new Error(`${name} is not installed. Run setup first: bash scripts/dev/setup-dev.sh --docker`);
    return JSON.parse(fs.readFileSync(file, 'utf8')).version;
}

// The database settings cypress/configs/row-count-guard.ts reads from the
// environment. `-e NAME` passes the host's value, and nothing when it is unset,
// so the default port is unaffected and no value is written into the command.
const CYPRESS_DB_ENV = ['ROW_GUARD_DB_HOST', 'ROW_GUARD_DB_PORT', 'DATABASE_PORT', 'MYSQL_USER', 'MYSQL_PASSWORD', 'MYSQL_DATABASE'];

function cypressCommand(specs, version, baseUrl, config = 'cypress/configs/docker.config.ts') {
    return {
        cmd: 'docker',
        args: ['run', '--rm', '--network', 'host', ...userArgs(), '-e', 'HOME=/tmp', '-e', `CYPRESS_BASE_URL=${baseUrl}`,
            ...CYPRESS_DB_ENV.flatMap((name) => ['-e', name]),
            '-v', `${ROOT}:/e2e`, '-w', '/e2e', `cypress/included:${version}`,
            'run', '--config-file', config, '--spec', specs.join(',')],
    };
}

function screenshotCommand(pages, version, baseUrl) {
    return {
        cmd: 'docker',
        args: ['run', '--rm', '--network', 'host', '--ipc', 'host', ...userArgs(), '-e', 'HOME=/tmp',
            '-v', `${ROOT}:/work`, '-w', '/work', `mcr.microsoft.com/playwright:v${version}-noble`,
            'node', 'scripts/dev/pr-screenshots.mjs', baseUrl, OUT_DIR, ...pages],
    };
}

// Streams output live and keeps a copy for the summary.
function run({ cmd, args }) {
    return new Promise((resolve) => {
        const child = spawn(cmd, args, { cwd: ROOT, stdio: ['ignore', 'pipe', 'pipe'] });
        let out = '';
        child.stdout.on('data', (d) => {
            out += d;
            process.stdout.write(d);
        });
        child.stderr.on('data', (d) => process.stderr.write(d));
        child.on('error', (err) => resolve({ status: 1, out: `${out}\n${err.message}` }));
        child.on('close', (status) => resolve({ status: status ?? 1, out }));
    });
}

// biome-ignore lint/suspicious/noControlCharactersInRegex: strips ANSI colors
const plain = (text) => text.replace(/\x1b\[[0-9;]*m/g, '');

function lintLine(result, where) {
    const summary = plain(result.out).match(/All \d+ checks passed/);
    return result.status === 0
        ? `- Lint: passed${summary ? `, ${summary[0].toLowerCase()}` : ''} (${where}).`
        : `- Lint: **failed** (${where}). Fix it before pushing.`;
}

function cypressLine(result, specs, label = 'Cypress') {
    const row = plain(result.out)
        .split('\n')
        .find((l) => /All specs passed!|\d+ of \d+ failed/.test(l));
    const cols = row?.match(/(\d+:\d+)\s+(\d+)\s+(\d+|-)\s+(\d+|-)/);
    const count = cols ? ` (${cols[3] === '-' ? 0 : cols[3]}/${cols[2]} tests passed in ${cols[1]})` : '';
    const list = specs.map((s) => `\`${s}\``).join(', ');
    return result.status === 0 ? `- ${label}: passed${count}: ${list}.` : `- ${label}: **failed**${count}: ${list}.`;
}

function parseShots(result) {
    return plain(result.out)
        .split('\n')
        .filter((l) => l.startsWith('{'))
        .map((l) => JSON.parse(l));
}

const where = (s) => `${s.page} (${s.viewport}, ${s.scheme})`;

function screenshotLines(result) {
    const shots = parseShots(result);
    if (result.status !== 0 || shots.length === 0) return ['- Screenshots: **failed**. See the output above.'];
    const lines = [
        `- Screenshots: ${shots.length} images in \`${OUT_DIR}/\`, light and dark at desktop (1280), tablet (820) and phone (375). Attach the important ones.`,
    ];
    for (const s of shots) {
        if (s.status !== 200) lines.push(`  - **HTTP ${s.status}**: ${where(s)}`);
        if (s.redirected) lines.push(`  - **Redirected** to ${s.redirected}: ${where(s)}`);
        for (const error of s.errors) lines.push(`  - **Console error**: ${where(s)}: ${error.split('\n')[0]}`);
    }
    const scroll = shots.filter((s) => s.hscroll);
    lines.push(
        scroll.length
            ? `  - **Horizontal scroll**: ${scroll.map(where).join(', ')}`
            : '  - No horizontal scroll at any width.',
    );
    return lines;
}

// The block the UI validation sweep looks for in a PR body.
function uiValidation(result, pages) {
    const shots = parseShots(result);
    const complete = result.status === 0 && shots.length === pages.length * 6;
    const errors = shots.filter((s) => s.errors.length > 0);
    const scroll = shots.filter((s) => s.hscroll);
    const unloaded = shots.filter((s) => s.status !== 200 || s.redirected);
    const passed = complete && errors.length + scroll.length + unloaded.length === 0;
    const summary = (found) => {
        if (found.length > 0) return `${found.length}: ${found.map(where).join(', ')}`;
        return complete ? 'none' : 'unavailable';
    };
    return {
        passed,
        lines: [
            '## UI validation',
            `- Verdict: ${passed ? 'PASS' : 'FAIL'}`,
            `- Pages checked: ${pages.join(', ')}`,
            '- Widths: 1280, 820, 375',
            '- Themes: light, dark',
            `- Console errors: ${summary(errors)}`,
            `- Horizontal scroll: ${summary(scroll)}`,
        ],
    };
}

async function appResponds(baseUrl) {
    try {
        const res = await fetch(new URL('session/begin', baseUrl), { redirect: 'manual' });
        return res.status === 200;
    } catch {
        return false;
    }
}

async function main(argv) {
    const opts = parseArgs(argv);
    const baseUrl = process.env.CYPRESS_BASE_URL || 'http://localhost/';
    const specs = [...new Set([...changedSpecs(opts.base), ...opts.specs])];
    const report = ['## Validation', '', `Run with \`scripts/dev/pr-check.js\` against ${baseUrl}.`, ''];
    let failed = false;
    let ui = null;

    const hasNpm = spawnSync('npm', ['--version'], { stdio: 'ignore' }).status === 0;
    const lint = lintCommand(devContainer(), hasNpm);
    if (lint) {
        console.log(`→ lint (${lint.where})`);
        const result = await run(lint);
        failed ||= result.status !== 0;
        report.push(lintLine(result, lint.where));
    } else {
        report.push('- Lint: not run: no npm on this host and no dev container mounts this checkout.');
    }

    const needsApp = specs.length > 0 || opts.pages.length > 0;
    const appUp = needsApp && (await appResponds(baseUrl));
    if (needsApp && !appUp) {
        report.push(`- Cypress and screenshots: not run: ${baseUrl} is not answering. Start it with bash scripts/dev/setup-dev.sh --docker; on Docker Desktop, also turn on host networking (Settings → Resources → Network).`);
        failed = true;
    }

    if (specs.length === 0) {
        report.push('- Cypress: no spec changed in this branch. Name the specs this change touches with --spec.');
    } else {
        const { runs, other } = groupSpecs(specs);
        for (const r of appUp ? runs : []) {
            console.log(`→ cypress (${r.config}): ${r.specs.join(', ')}`);
            const result = await run(cypressCommand(r.specs, packageVersion('cypress'), baseUrl, r.config));
            failed ||= result.status !== 0;
            report.push(cypressLine(result, r.specs, r.label));
        }
        if (other.length > 0) {
            report.push(`- Cypress: not run here, needs its own stack (CI runs it): ${other.map((s) => `\`${s}\``).join(', ')}.`);
        }
    }

    if (opts.pages.length === 0) {
        report.push('- Screenshots: none taken. For a UI change, name the pages with --page /path.');
    } else if (appUp) {
        console.log(`→ screenshots: ${opts.pages.join(', ')}`);
        const result = await run(screenshotCommand(opts.pages, packageVersion('@playwright/test'), baseUrl));
        ui = uiValidation(result, opts.pages);
        failed ||= !ui.passed;
        report.push(...screenshotLines(result));
    }

    if (ui) report.push('', ...ui.lines);
    console.log(`\n${report.join('\n')}\n`);
    return failed ? 1 : 0;
}

if (require.main === module) {
    main(process.argv.slice(2)).then(
        (code) => process.exit(code),
        (err) => {
            console.error(err.message);
            process.exit(2);
        },
    );
}

module.exports = { parseArgs, isSpec, groupSpecs, lintCommand, cypressCommand, screenshotCommand, lintLine, cypressLine, screenshotLines, uiValidation };
