#!/usr/bin/env node

/**
 * Runs every lint check in parallel and prints a summary. Output of a passing
 * check is hidden; a failing check prints its full output. Used by
 * `npm run lint`, the pre-push hook, and CI.
 */

const { execFileSync, spawn } = require('child_process');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..', '..');
const isWindows = process.platform === 'win32';
const node = process.execPath;
const script = (name, ...args) => [node, [path.join(root, 'scripts', name), ...args]];
const npx = (...args) => [isWindows ? 'npx.cmd' : 'npx', ['--no-install', ...args]];
const localeTests = fs
    .readdirSync(path.join(root, 'locale', 'scripts', 'lib'))
    .filter((name) => name.endsWith('.test.js'))
    .map((name) => path.join('locale', 'scripts', 'lib', name));

const scriptTests = fs
    .readdirSync(path.join(root, 'tests', 'tooling'))
    .filter((name) => /\.test\.m?js$/.test(name))
    .map((name) => path.join('tests', 'tooling', name));
scriptTests.push('tests/docker/test-release-context.test.js', 'tests/docker/test-production-compose.test.js');

const checks = {
    'composer lock': script('lint/validate-composer-lock.js'),
    'admin api prefix': script('lint/validate-admin-api-prefix.js'),
    'PHP regression tests': [node, [path.join(root, 'tests', 'php', 'run.js'), 'unit', '--junit']],
    'biome lint': npx('biome', 'check', 'webpack/'),
    'biome format': npx('biome', 'format', '.'),
    typecheck: npx('tsc', '--noEmit', '--pretty'),
    'tabler icons': script('lint/validate-no-tabler-icons.js'),
    'namespace case': script('lint/validate-namespace-case.js'),
    'use-statement case': script('lint/validate-use-statement-case.js'),
    'inline class refs': script('lint/validate-inline-class-refs.js'),
    'orm base classes': script('lint/validate-orm-base-classes.js'),
    'font awesome icons': script('lint/validate-fa-icons-exist.js'),
    'native dialogs': script('lint/validate-native-dialogs.js'),
    'ui conventions': script('lint/validate-ui-conventions.js'),
    'pinned actions': script('lint/validate-actions-pinned.js'),
    'agent config secrets': npx('gglint', 'secrets'),
    'cypress api keys': script('lint/validate-cypress-api-keys.js'),
    'cypress commands': script('lint/validate-cypress-commands.js'),
    'cypress ui-admin naming': script('lint/validate-ui-admin-specs.js'),
    'api specs api-only': script('lint/validate-api-specs-api-only.js'),
    'cypress smoke budget': script('lint/validate-smoke-budget.js'),
    'cypress force true': script('lint/validate-cypress-force-true.js'),
    'cypress spec coverage': script('lint/validate-cypress-spec-coverage.js'),
    'subdir-safe urls': script('lint/validate-subdir-urls.js'),
    'pr gates': script('lint/validate-pr-gates.js'),
    'cypress split timings': script('ci/split-timings.js', 'check'),
    'ui area map': script('ci/quick-changes.js', 'check-area-map'),
    'custom field access': script('lint/validate-custom-field-access.js'),
    'select alias order': script('lint/validate-select-alias-order.js'),
    'legacy permission reads': script('lint/validate-legacy-permission-reads.js'),
    'telemetry logs': script('lint/validate-telemetry-logs.js'),
    'date input': script('lint/validate-date-input.js'),
    'cypress db access': script('lint/validate-cypress-db-access.js'),
    'capture used-in': script('lint/validate-capture-used-in.js'),
    'seed data only': script('lint/validate-seed-data-only.js'),
    'src references': script('lint/validate-src-references.js'),
    'mysql upgrade syntax': script('lint/validate-mysql-upgrade-syntax.js'),
    'mysql index length': script('lint/validate-mysql-index-length.js'),
    'upgrade handoff': script('lint/validate-upgrade-handoff.js'),
    'upgrade script version': script('lint/validate-upgrade-script-version.js'),
    'upgrade locale list': script('lint/validate-upgrade-locales.js'),
    'supported databases': script('ci/sync-supported-databases.js', '--check'),
    'locale script tests': [node, ['--test', ...localeTests]],
    'locale files in sync': [node, [path.join(root, 'locale', 'scripts', 'locale-compile.js')]],
    'locale terms extracted': script('lint/validate-locale-terms.js'),
    'tooling script tests': [node, ['--test', ...scriptTests]],
};

// The Windows CI job passes --node-only: these need Composer or the PHP build. The tooling script tests run there:
// the ones that need a POSIX shell skip themselves on Windows.
const beyondNode = ['composer lock', 'PHP regression tests'];
if (process.argv.includes('--node-only')) {
    for (const name of beyondNode) {
        delete checks[name];
    }
    console.log(`--node-only: not running ${beyondNode.join(', ')}.`);
}

function run(name, [command, args]) {
    const started = Date.now();
    return new Promise((resolve) => {
        // Only npx.cmd needs a shell on Windows; a shell would split node's path at "Program Files".
        const child = spawn(command, args, { cwd: root, shell: isWindows && command !== node });
        let output = '';
        child.stdout.on('data', (chunk) => {
            output += chunk;
        });
        child.stderr.on('data', (chunk) => {
            output += chunk;
        });
        child.on('error', (error) => {
            output += `${error.message}\n`;
            resolve({ name, ok: false, output, seconds: (Date.now() - started) / 1000 });
        });
        child.on('close', (code) => resolve({ name, ok: code === 0, output, seconds: (Date.now() - started) / 1000 }));
    });
}

(async () => {
    execFileSync(node, [path.join(__dirname, 'ensure-biome.js')], { cwd: root, stdio: 'inherit' });

    const failed = [];
    await Promise.all(
        Object.entries(checks).map(async ([name, command]) => {
            const result = await run(name, command);
            console.log(`${result.ok ? '✓' : '✖'} ${name} (${result.seconds.toFixed(1)}s)`);
            if (!result.ok) {
                failed.push(result);
            } else {
                const tips = result.output.split('\n').filter((line) => line.startsWith('  Tip:'));
                for (const tip of tips) console.log(tip);
            }
        }),
    );

    for (const result of failed) {
        console.error(`\n──── ${result.name} ────\n${result.output.trimEnd()}`);
    }
    const total = Object.keys(checks).length;
    console.log(failed.length ? `\n✖ ${failed.length} of ${total} checks failed.` : `\n✓ All ${total} checks passed.`);
    process.exit(failed.length ? 1 : 0);
})();
