const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const bootstrap = path.join(__dirname, '../../scripts/dev/pr-check.sh');

const skip = process.platform === 'win32' && 'fake shell binaries need a POSIX shell';

// Runs the bootstrap with only stub tools on PATH (no node), as uname reports `osName`.
function simulate(osName, { imageHasDocker = true } = {}) {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-pr-check-'));
    const log = path.join(dir, 'calls');
    const stubs = {
        uname: `echo ${osName}`,
        id: '[ "$1" = -u ] && echo 1234 || echo 5678',
        stat: 'echo 999',
        git: `echo ${dir}/.git`,
        docker: `echo "docker $*" >> "${log}"; case "$*" in *"command -v docker"*) exit ${imageHasDocker ? 0 : 1} ;; esac; exit 0`,
    };
    try {
        for (const [name, body] of Object.entries(stubs)) {
            fs.writeFileSync(path.join(dir, name), `#!/bin/bash\n${body}\n`, { mode: 0o755 });
        }
        fs.symlinkSync(spawnSync('/bin/bash', ['-c', 'command -v dirname'], { encoding: 'utf8' }).stdout.trim(), path.join(dir, 'dirname'));
        const result = spawnSync('/bin/bash', [bootstrap, '--page', '/x'], { encoding: 'utf8', env: { PATH: dir } });
        const calls = fs.existsSync(log) ? fs.readFileSync(log, 'utf8').trim().split('\n') : [];
        return { ...result, calls };
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
}

test('Linux runs pr-check in the dev image as the host user with the socket group', { skip }, () => {
    const { status, stderr, calls } = simulate('Linux');
    assert.equal(status, 0, stderr);
    const run = calls.at(-1);
    assert.match(run, /--entrypoint node -u 1234:5678 --group-add 999 /);
    assert.match(run, /-v \/var\/run\/docker.sock:\/var\/run\/docker.sock /);
    assert.doesNotMatch(run, /\/usr\/local\/bin\/docker/);
    assert.match(run, /churchcrm\/crm:php8-debian-dev scripts\/dev\/pr-check.js --page \/x$/);
});

test('macOS runs pr-check in the dev image through Docker Desktop', { skip }, () => {
    const { status, stderr, calls } = simulate('Darwin');
    assert.equal(status, 0, stderr);
    const run = calls.at(-1);
    assert.doesNotMatch(run, / -u |--group-add/);
    assert.match(run, /-v \/var\/run\/docker.sock:\/var\/run\/docker.sock /);
    assert.match(run, /scripts\/dev\/pr-check.js --page \/x$/);
});

test('an old dev image without the docker CLI asks for a rebuild', { skip }, () => {
    const { status, stderr, calls } = simulate('Darwin', { imageHasDocker: false });
    assert.equal(status, 1);
    assert.match(stderr, /setup-dev.sh --docker/);
    assert.equal(calls.length, 1);
});

test('Windows shells point to WSL 2 or Node', { skip }, () => {
    const { status, stderr, calls } = simulate('MINGW64_NT-10.0');
    assert.equal(status, 1);
    assert.match(stderr, /WSL 2/);
    assert.deepEqual(calls, []);
});
