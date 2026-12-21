const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const skip = process.platform === 'win32' && 'fake shell binaries need a POSIX shell';
const hooks = path.join(__dirname, '../../.githooks');

function runHook(hook, { npm = false, docker = false, mount = '', args = [], setup, windowsNpm = false } = {}) {
    const dir = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-hooks-')));
    const bin = path.join(dir, 'bin');
    const log = path.join(dir, 'calls');
    fs.mkdirSync(bin);
    fs.mkdirSync(path.join(dir, 'node_modules'));
    fs.writeFileSync(path.join(dir, 'package.json'), '{}');
    const tool = (name, body) => fs.writeFileSync(path.join(bin, name), `#!/bin/bash\necho "${name} $*" >> "${log}"\n${body}\n`, { mode: 0o755 });
    for (const name of ['git', 'bash', 'dirname', 'id', 'mkdir', 'printf', 'cat', 'rm', 'grep']) {
        const real = spawnSync('bash', ['-c', `command -v ${name}`], { encoding: 'utf8' }).stdout.trim();
        if (real) fs.symlinkSync(real, path.join(bin, name));
    }
    if (npm) tool('npm', 'exit 0');
    if (docker) {
        tool('docker', `case "$1" in
  compose) echo cid123 ;;
  exec) [ "$3" = cat ] && ${mount === 'self' ? `cat "${dir}/\${4#/home/ChurchCRM/}"` : 'echo stale-nonce'} ;;
esac
exit 0`);
    }
    const env = { PATH: bin, HOME: dir, GIT_CONFIG_NOSYSTEM: '1' };
    if (windowsNpm) {
        // WSL puts the Windows npm on PATH; report it without needing a real
        // /mnt mount by answering `command -v npm` from a BASH_ENV stub.
        const stub = path.join(dir, 'command-stub.sh');
        fs.writeFileSync(stub, [
            'command() {',
            '    if [ "$1" = "-v" ] && [ "$2" = "npm" ]; then',
            '        printf \'%s\\n\' \'/mnt/c/Program Files/nodejs/npm\'',
            '        return 0',
            '    fi',
            '    builtin command "$@"',
            '}',
            '',
        ].join('\n'));
        env.BASH_ENV = stub;
    }
    try {
        const input = setup ? setup(dir) : '';
        const result = spawnSync('bash', [path.join(hooks, hook), ...args], {
            cwd: dir,
            encoding: 'utf8',
            input,
            env,
        });
        return {
            ...result,
            calls: fs.existsSync(log) ? fs.readFileSync(log, 'utf8') : '',
            probeLeft: fs.existsSync(path.join(dir, '.dev-container-probe')),
        };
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
        assert.equal(result.probeLeft, false);
    });

    test(`${hook} skips instead of linting another checkout's container`, { skip }, () => {
        const result = runHook(hook, { docker: true, mount: '/elsewhere' });
        assert.equal(result.status, 0, result.stderr);
        assert.doesNotMatch(result.calls, /docker exec -u/);
        assert.equal(result.probeLeft, false);
        assert.match(result.stdout, /cannot run/);
    });

    test(`${hook} ignores the Windows npm WSL puts on PATH`, { skip }, () => {
        const result = runHook(hook, { windowsNpm: true, docker: true, mount: 'self' });
        assert.equal(result.status, 0, result.stderr);
        assert.doesNotMatch(result.calls, /^npm run --silent lint$/m);
        assert.match(result.calls, /docker exec -u \d+:\d+ .* cid123 bash -c .*npm run --silent lint/m);
    });

    test(`${hook} skips when the host has neither npm nor docker`, { skip }, () => {
        const result = runHook(hook);
        assert.equal(result.status, 0, result.stderr);
        assert.match(result.stdout, /cannot run/);
    });
}

function gitRepoWithWorkflowCommit(dir) {
    const git = (...a) => spawnSync('git', a, { cwd: dir, encoding: 'utf8' });
    git('init', '-q');
    fs.mkdirSync(path.join(dir, '.github/workflows'), { recursive: true });
    fs.writeFileSync(path.join(dir, '.github/workflows/x.yml'), 'on: push\n');
    git('add', '.github/workflows/x.yml');
    git('-c', 'user.name=t', '-c', 'user.email=t@example.com', 'commit', '-qm', 'wf');
    return git('rev-parse', 'HEAD').stdout.trim();
}

function pushInput(dir) {
    const sha = gitRepoWithWorkflowCommit(dir);
    return `refs/heads/b ${sha} refs/heads/b ${'0'.repeat(40)}\n`;
}

test('pre-push tells a fork pusher to sync when the push carries workflow changes', { skip }, () => {
    const result = runHook('pre-push', {
        npm: true,
        args: ['fork', 'https://github.com/someone/ChurchCRM.git'],
        setup: pushInput,
    });
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /gh repo sync/);
});

test('pre-push gives no fork hint when pushing to ChurchCRM/CRM', { skip }, () => {
    const result = runHook('pre-push', {
        npm: true,
        args: ['origin', 'https://github.com/ChurchCRM/CRM.git'],
        setup: pushInput,
    });
    assert.equal(result.status, 0, result.stderr);
    assert.doesNotMatch(result.stdout, /gh repo sync/);
});
