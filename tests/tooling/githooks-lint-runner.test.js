const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const skip = process.platform === 'win32' && 'fake shell binaries need a POSIX shell';
const hooks = path.join(__dirname, '../../.githooks');

function runHook(hook, { npm = false, docker = false, mount = '' } = {}) {
    const dir = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-hooks-')));
    const bin = path.join(dir, 'bin');
    const log = path.join(dir, 'calls');
    fs.mkdirSync(bin);
    fs.mkdirSync(path.join(dir, 'node_modules'));
    fs.writeFileSync(path.join(dir, 'package.json'), '{}');
    const tool = (name, body) => fs.writeFileSync(path.join(bin, name), `#!/bin/bash\necho "${name} $*" >> "${log}"\n${body}\n`, { mode: 0o755 });
    for (const name of ['git', 'bash', 'dirname', 'id', 'mkdir', 'printf']) {
        const real = spawnSync('bash', ['-c', `command -v ${name}`], { encoding: 'utf8' }).stdout.trim();
        if (real) fs.symlinkSync(real, path.join(bin, name));
    }
    if (npm) tool('npm', 'exit 0');
    if (docker) {
        tool('docker', `case "$1" in
  compose) echo cid123 ;;
  inspect) echo "${mount === 'self' ? dir : mount}" ;;
esac
exit 0`);
    }
    try {
        const result = spawnSync('bash', [path.join(hooks, hook)], {
            cwd: dir,
            encoding: 'utf8',
            env: { PATH: bin, HOME: dir },
        });
        return { ...result, calls: fs.existsSync(log) ? fs.readFileSync(log, 'utf8') : '' };
    } finally {
        fs.rmSync(dir, { recursive: true, force: true });
    }
}

for (const hook of ['pre-commit', 'pre-push']) {
    test(`${hook} runs lint with the host npm when it has one`, { skip }, () => {
        const result = runHook(hook, { npm: true, docker: true, mount: 'self' });
        assert.equal(result.status, 0, result.stderr);
        assert.match(result.calls, /^npm run --silent lint$/m);
        assert.doesNotMatch(result.calls, /docker exec/);
    });

    test(`${hook} runs lint in the dev container that mounts this checkout`, { skip }, () => {
        const result = runHook(hook, { docker: true, mount: 'self' });
        assert.equal(result.status, 0, result.stderr);
        assert.match(result.calls, /^docker exec -u \d+:\d+ .* cid123 bash -c .*npm run --silent lint/m);
    });

    test(`${hook} skips instead of linting another checkout's container`, { skip }, () => {
        const result = runHook(hook, { docker: true, mount: '/elsewhere' });
        assert.equal(result.status, 0, result.stderr);
        assert.doesNotMatch(result.calls, /docker exec/);
        assert.match(result.stdout, /cannot run/);
    });

    test(`${hook} skips when the host has neither npm nor docker`, { skip }, () => {
        const result = runHook(hook);
        assert.equal(result.status, 0, result.stderr);
        assert.match(result.stdout, /cannot run/);
    });
}
