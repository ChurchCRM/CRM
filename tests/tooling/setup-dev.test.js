const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const skip = process.platform === 'win32' && 'fake shell binaries need a POSIX shell';
const setup = path.join(__dirname, '../../scripts/dev/setup-dev.sh');

function simulate(args, failTool = '', omit = [], port = '1') {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-setup-'));
    const log = path.join(dir, 'calls');
    const mock = `#!/bin/bash
name=\"\${0##*/}\"
echo \"$name $* CYPRESS_INSTALL_BINARY=\${CYPRESS_INSTALL_BINARY:-}\" >> \"$SETUP_TEST_LOG\"
[ \"$name\" != \"$SETUP_TEST_FAIL_TOOL\" ] || exit 1
if [ \"$SETUP_TEST_FAIL_TOOL\" = verify ] && [ \"$name\" = npx ] && [ \"$*\" = '--no-install cypress verify' ]; then exit 1; fi
if [ \"$name\" = npx ] && [ \"$*\" = '--no-install cypress install' ]; then exit 1; fi
exit 0
`;
    try {
        for (const tool of ['node', 'npm', 'php', 'composer', 'git', 'docker', 'npx', 'curl'].filter((name) => !omit.includes(name))) {
            fs.writeFileSync(path.join(dir, tool), mock, { mode: 0o755 });
        }
        const result = spawnSync('bash', [setup, ...args], {
            encoding: 'utf8',
            env: { ...process.env, PATH: `${dir}:/usr/bin:/bin`, SETUP_TEST_LOG: log, SETUP_TEST_FAIL_TOOL: failTool, WEBSERVER_PORT: port },
        });
        return { ...result, calls: fs.existsSync(log) ? fs.readFileSync(log, 'utf8') : '' };
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
}

test('invalid setup options fail before invoking installers', { skip }, () => {
    const result = simulate(['--bad-option']);
    assert.equal(result.status, 2);
    assert.equal(result.calls, '');
});

test('unsupported PHP stops setup before dependency installation', { skip }, () => {
    const result = simulate([], 'php');
    assert.equal(result.status, 1);
    assert.match(result.stderr, /PHP 8.4/);
    assert.doesNotMatch(result.calls, /npm ci/);
});

test('native setup defers Cypress and stops when dependency install fails', { skip }, () => {
    const result = simulate([], 'npm');
    assert.equal(result.status, 1);
    assert.match(result.calls, /npm ci CYPRESS_INSTALL_BINARY=0/);
    assert.doesNotMatch(result.calls, /run build/);
});

test('integration retries a failed Cypress download once, verifies it, then starts services', { skip }, () => {
    const result = simulate(['--integration']);
    assert.equal(result.status, 0, result.stderr);
    const calls = result.calls;
    assert.equal((calls.match(/npx --no-install cypress install/g) || []).length, 2);
    assert.ok(calls.indexOf('cypress install --force') < calls.indexOf('cypress verify'));
    assert.ok(calls.indexOf('cypress verify') < calls.indexOf('npm run docker:test:start'));
    assert.match(calls, /check-environment.js integration --services/);
});

test('browser verification failure stops before services start', { skip }, () => {
    const result = simulate(['--integration'], 'verify');
    assert.equal(result.status, 1);
    assert.doesNotMatch(result.calls, /npm run docker:test:start/);
});

test('native setup installs locked PHP test tooling before readiness and lint', { skip }, () => {
    const result = simulate([]);
    assert.equal(result.status, 0, result.stderr);
    assert.ok(result.calls.indexOf('npm run build') < result.calls.indexOf('npm run test:php:install'));
    assert.ok(result.calls.indexOf('npm run test:php:install') < result.calls.indexOf('check-environment.js php'));
    assert.ok(result.calls.indexOf('check-environment.js php') < result.calls.indexOf('npm run lint'));
});


test('container setup uses the existing image and runs shared setup inside it', { skip }, () => {
    const result = simulate(['--docker'], 'php');
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.calls, /docker compose -f docker\/docker-compose.dev.yaml up -d --build/);
    assert.match(result.calls, /bash scripts\/dev\/setup-dev.sh/);
    assert.doesNotMatch(result.calls, /php -r/);
});

test('container setup needs no host Node and runs as the host user', { skip }, () => {
    const result = simulate(['--docker'], '', ['node']);
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.calls, /exec -T --user \d+:\d+ -e HOME=\/tmp/);
    assert.match(result.calls, /node scripts\/ci\/docker-config.js docker\/Config.php/);
    assert.doesNotMatch(result.calls, /^node /m);
    assert.doesNotMatch(result.calls, /\/root\/\.nvm/);
});

test('container setup stops early when another stack holds the web port', { skip }, () => {
    const server = require('node:net').createServer().listen(0, '127.0.0.1');
    return new Promise((resolve) => server.once('listening', resolve)).then(() => {
        try {
            const result = simulate(['--docker'], '', ['node'], String(server.address().port));
            assert.equal(result.status, 1);
            assert.match(result.stderr, /already in use/);
            assert.doesNotMatch(result.calls, /up -d/);
        } finally {
            server.close();
        }
    });
});

test('container setup waits for healthy services and prints the login', { skip }, () => {
    const result = simulate(['--docker'], '', ['node']);
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.calls, /up -d --build --wait/);
    assert.match(result.stdout, /admin \/ changeme/);
});

test('prebuilt container setup pulls and tags the GHCR dev image without rebuilding', { skip }, () => {
    const result = simulate(['--docker-prebuilt'], '', ['node']);
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.calls, /docker pull ghcr.io\/churchcrm\/crm-dev:latest/);
    assert.match(result.calls, /docker tag ghcr.io\/churchcrm\/crm-dev:latest churchcrm\/crm:php8-debian-dev/);
    assert.match(result.calls, /up -d --no-build --wait/);
    assert.doesNotMatch(result.calls, /up -d --build/);
    assert.match(result.calls, /bash scripts\/dev\/setup-dev.sh/);
});
