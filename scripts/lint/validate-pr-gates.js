#!/usr/bin/env node

/**
 * Local copy of the PR gates that CodeRabbit and the maintainer review enforce, so a
 * contributor learns about them before the push instead of from a review thread.
 *
 * Fails (exit 1):
 *   - the Propel schema or Install.sql changed without a src/mysql/upgrade/ script that upgrade.json lists
 *     (a schema.xml change to lazyLoad, phpName or description alone is not a schema change, nor is an
 *     Install.sql change that only rewrites values in existing seed rows, keeping their ids;
 *     foreign keys for new installs only pass with a `-- install-only: #<follow-up issue>` line
 *     in Install.sql, as long as no table or column is added or dropped)
 *   - a workflow or action passes untrusted GitHub context straight into a `run:` script
 *   - a removed element id is still a Playwright selector (`#id` under playwright/) and is no longer rendered
 * Warns (exit 0, printed): route, page, template or webpack changes without a Cypress spec
 * (a PHP test does not cover those), other behavior changes without any test, a changed
 * workflow without a script test, and UI files that need the light/dark, tablet/phone pass.
 *
 * Mark a deliberate `run:` interpolation with  # inject-ok: <reason>
 * The diff is taken against origin/master (or master); without either ref only the
 * workflow scan runs.
 */

const { execFileSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..', '..');

const UNTRUSTED =
    /\$\{\{\s*(?:github\.head_ref|github\.event\.(?:pull_request\.(?:title|body|head\.(?:ref|label))|issue\.(?:title|body)|comment\.body|review\.body|head_commit\.(?:message|author\.(?:name|email))|commits\[[^\]]*\]\.(?:message|author\.(?:name|email)))|github\.event\.workflow_run\.head_branch)/;

const isSchema = (file) => file === 'orm/schema.xml' || file === 'src/mysql/install/Install.sql';
const isUpgrade = (file) => file.startsWith('src/mysql/upgrade/') || file === 'src/mysql/upgrade.json';
const isWorkflow = (file) => /^\.github\/(workflows|actions)\//.test(file);
const isCypress = (file) => file.startsWith('cypress/');
const isTest = (file) => file.startsWith('cypress/') || /^tests\/php\/(unit|integration)\/.*Test\.php$/.test(file) || /^tests\/tooling\/.*\.test\.m?js$/.test(file) || /^locale\/scripts\/.*\.test\.js$/.test(file);
const isBehavior = (file) =>
    (/^src\/.*\.(php|twig)$/.test(file) && !/^src\/(vendor|mysql|locale)\//.test(file)) ||
    (/^webpack\/.*\.(js|ts|tsx)$/.test(file) && !file.endsWith('.test.js'));
const isUi = (file) => /^src\/skin\/|^webpack\/|\.(twig)$/.test(file) || /^src\/.*\/(views|templates)\//.test(file);
/** Behavior a person reaches through the browser: a route, a page, a template or a webpack bundle. Only a Cypress spec covers it; a PHP test does not. */
const isWebBehavior = (file) =>
    isBehavior(file) &&
    (/^webpack\//.test(file) || /\.twig$/.test(file) || /^src\/[^/]+\.php$/.test(file) || /^src\/.*\/(routes|views|templates|controllers)\//.test(file));

function injections(source) {
    let runIndent = -1;
    return source.split('\n').flatMap((line, index) => {
        const indent = line.length - line.trimStart().length;
        if (runIndent >= 0 && line.trim() && indent <= runIndent) {
            runIndent = -1;
        }
        const starts = /^\s*(?:-\s+)?run:\s*(.*)$/.exec(line);
        const inRun = runIndent >= 0 || (starts && starts[1] !== '');
        if (starts && /^[|>][-+]?\s*$/.test(starts[1])) {
            runIndent = indent + (/^\s*-\s/.test(line) ? 2 : 0);
        }
        return inRun && UNTRUSTED.test(line) && !/inject-ok:/.test(line) ? [{ line: index + 1, text: line.trim() }] : [];
    });
}

const upgradeJsonLists = (script) => {
    try {
        return fs.readFileSync(path.join(root, 'src/mysql/upgrade.json'), 'utf8').includes(`/${script.replace(/^src\//, '')}"`);
    } catch {
        return false;
    }
};

const PROPEL_ONLY = /\s(?:lazyLoad|phpName|description)="[^"]*"/g;

/** True when the changed schema.xml lines differ only in attributes Propel reads to generate PHP, never DDL. */
function propelOnlyChange(diffLines) {
    const side = (sign) =>
        diffLines
            .filter((line) => line.startsWith(sign) && !line.startsWith(sign.repeat(3)))
            .map((line) => line.slice(1).replace(PROPEL_ONLY, '').trim())
            .sort();
    const removed = side('-');
    const added = side('+');
    return removed.length > 0 && removed.join('\n') === added.join('\n');
}

const SEED_ROW = /^\s*\((\d+)\s*,.*\)\s*([,;])\s*$/;

/** True when the changed Install.sql lines are only existing seed rows with new values: same ids, same row ends, no DDL. */
function seedValuesOnlyChange(diffLines) {
    const side = (sign) => {
        const rows = diffLines.filter((line) => line.startsWith(sign) && !line.startsWith(sign.repeat(3))).map((line) => SEED_ROW.exec(line.slice(1)));
        return rows.every(Boolean) ? rows.map((match) => `${match[1]}${match[2]}`).sort() : null;
    };
    const removed = side('-');
    const added = side('+');
    return removed !== null && added !== null && removed.length > 0 && removed.join('\n') === added.join('\n');
}

/** True when Install.sql names the follow-up issue for existing installs and both schemas keep the same tables and columns. */
function installOnlyChange(diffLines) {
    const added = diffLines.filter((line) => line.startsWith('+') && !line.startsWith('+++')).map((line) => line.slice(1));
    const removed = diffLines.filter((line) => line.startsWith('-') && !line.startsWith('---')).map((line) => line.slice(1));
    const columns = (lines) =>
        lines
            .flatMap((line) => /^\s*`(\w+)`\s/.exec(line)?.[1] ?? [])
            .sort()
            .join();
    return (
        added.some((line) => /^\s*-- install-only: #\d+\b/.test(line)) &&
        ![...added, ...removed].some((line) => /^\s*(?:CREATE|DROP|ALTER)\b/i.test(line)) &&
        columns(added) === columns(removed)
    );
}

function gates(files, isListed = upgradeJsonLists, installOnly = false) {
    const fail = [];
    const warn = [];
    const scripts = files.filter((f) => f.startsWith('src/mysql/upgrade/'));
    const hasEntry = files.includes('src/mysql/upgrade.json') || scripts.some(isListed);
    if (files.some(isSchema) && !installOnly && !(scripts.length && hasEntry)) {
        fail.push('Schema changed without a src/mysql/upgrade/ script and an upgrade.json entry.');
    }
    const behavior = files.filter(isBehavior);
    const web = behavior.filter(isWebBehavior);
    if (web.length && !files.some(isCypress)) {
        warn.push(
            `Behavior changed (${web[0]}${web.length > 1 ? ` +${web.length - 1}` : ''}) on a route, page, template or webpack file with no Cypress spec. A PHP test does not cover it; add the spec in this PR.`,
        );
    }
    const inner = behavior.filter((file) => !isWebBehavior(file));
    if (inner.length && !files.some(isTest)) {
        warn.push(`Behavior changed (${inner[0]}${inner.length > 1 ? ` +${inner.length - 1}` : ''}) with no PHP, Cypress or script test. Name the test that covers it in the PR body.`);
    }
    const workflows = files.filter(isWorkflow);
    if (workflows.length && !files.some((f) => /^tests\/tooling\/.*\.test\.m?js$/.test(f))) {
        warn.push(`Workflow or action changed (${workflows[0]}) with no tests/tooling test. Assert job dependencies, refs and failure handling.`);
    }
    if (files.some(isUi)) {
        warn.push('UI files changed. Check light and dark at desktop, ~820px and phone width, then state the pass in the PR body.');
    }
    return { fail, warn };
}

function workflowFiles() {
    return ['workflows', 'actions'].flatMap((dir) => {
        const walk = (d) =>
            fs.existsSync(d)
                ? fs.readdirSync(d, { withFileTypes: true }).flatMap((e) => {
                      const p = path.join(d, e.name);
                      return e.isDirectory() ? walk(p) : /\.ya?ml$/.test(e.name) ? [p] : [];
                  })
                : [];
        return walk(path.join(root, '.github', dir));
    });
}

function orphanedCaptureIds(removedLines, stillRendered, playwrightHas) {
    const removed = new Set();
    for (const line of removedLines) {
        for (const match of line.matchAll(/\bid\s*=\s*["']([A-Za-z][\w:-]*)["']/g)) {
            removed.add(match[1]);
        }
    }
    return [...removed].filter((id) => !stillRendered(id) && playwrightHas(id));
}

function gitOk(args) {
    try {
        execFileSync('git', args, { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] });
        return true;
    } catch {
        return false;
    }
}

function removedIdLines(base) {
    const diff = execFileSync('git', ['diff', '-U0', base, '--', '.', ':(exclude)playwright'], {
        cwd: root,
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'ignore'],
    });
    return diff.split('\n').filter((line) => line.startsWith('-') && !line.startsWith('---'));
}

function schemaDiffLines(file) {
    try {
        const base = execFileSync('git', ['merge-base', 'HEAD', 'origin/master'], { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
        return execFileSync('git', ['diff', '-U0', base, '--', file], { cwd: root, encoding: 'utf8' }).split('\n');
    } catch {
        return [];
    }
}

function changedFiles() {
    const git = (...args) => execFileSync('git', args, { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
    for (const ref of ['origin/master', 'master']) {
        try {
            const base = git('merge-base', 'HEAD', ref);
            return [...git('diff', '--name-only', base).split('\n'), ...git('ls-files', '--others', '--exclude-standard').split('\n')].filter(Boolean);
        } catch {
            // try the next ref
        }
    }
    return null;
}

if (require.main === module) {
    const problems = workflowFiles().flatMap((file) =>
        injections(fs.readFileSync(file, 'utf8')).map((hit) => `${path.relative(root, file)}:${hit.line}  untrusted context in run: ${hit.text}`),
    );
    const files = changedFiles()?.filter(
        (file) =>
            !(file === 'orm/schema.xml' && propelOnlyChange(schemaDiffLines(file))) &&
            !(file === 'src/mysql/install/Install.sql' && seedValuesOnlyChange(schemaDiffLines(file))),
    );
    const { fail, warn } = files ? gates(files, upgradeJsonLists, installOnlyChange(schemaDiffLines('src/mysql/install/Install.sql'))) : { fail: [], warn: [] };
    problems.push(...fail);
    if (files) {
        try {
            const base = execFileSync('git', ['merge-base', 'HEAD', 'origin/master'], {
                cwd: root,
                encoding: 'utf8',
                stdio: ['ignore', 'pipe', 'ignore'],
            }).trim();
            const stuck = orphanedCaptureIds(
                removedIdLines(base),
                (id) => gitOk(['grep', '-F', '-q', '-e', `id="${id}"`, '-e', `id='${id}'`, '--', 'src', 'webpack']),
                (id) => gitOk(['grep', '-E', '-q', `#${id}([^A-Za-z0-9_-]|$)`, '--', 'playwright']),
            );
            stuck.forEach((id) => problems.push(`#${id} was removed and playwright/ still selects it. Update the capture in this PR.`));
        } catch {
            // no merge base: the selector scan needs a master ref
        }
    }
    warn.forEach((message) => console.log(`note: ${message}`));
    problems.forEach((message) => console.error(message));
    if (problems.some((message) => message.includes('untrusted') || message.startsWith('Schema'))) {
        console.error('\nPass untrusted values through env: and quote "$VAR"; mark a safe case with # inject-ok: <reason>.');
    }
    process.exit(problems.length ? 1 : 0);
}

module.exports = { gates, injections, installOnlyChange, orphanedCaptureIds, propelOnlyChange, seedValuesOnlyChange };
