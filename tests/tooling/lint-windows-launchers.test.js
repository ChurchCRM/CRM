const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { validateComposerLock } = require('../../scripts/lint/validate-composer-lock');

const root = path.join(__dirname, '..', '..');
const isWindows = process.platform === 'win32';

// npm and Composer are npm.cmd and composer.bat on Windows; the stub takes the same form.
function stub(t, name, windowsExtension) {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), `fake-${name}-`));
    t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
    const log = path.join(dir, 'calls');
    if (isWindows) {
        fs.writeFileSync(path.join(dir, `${name}${windowsExtension}`), `@echo %*> "${log}"\r\n`);
    } else {
        fs.writeFileSync(path.join(dir, name), `#!/bin/sh\necho "$*" > "${log}"\n`, { mode: 0o755 });
    }
    const calls = () => (fs.existsSync(log) ? fs.readFileSync(log, 'utf8').trim() : '');
    return { path: `${dir}${path.delimiter}${process.env.PATH}`, calls, dir };
}

test('ensure-biome installs the missing platform package through npm', (t) => {
    const npm = stub(t, 'npm', '.cmd');
    const checkout = path.join(npm.dir, 'checkout');
    fs.mkdirSync(path.join(checkout, 'node_modules', '@biomejs', 'biome'), { recursive: true });
    fs.writeFileSync(path.join(checkout, 'node_modules', '@biomejs', 'biome', 'package.json'), '{"version":"9.9.9"}');
    const script = path.join(checkout, 'ensure-biome.js');
    fs.copyFileSync(path.join(root, 'scripts/lint/ensure-biome.js'), script);

    const result = spawnSync(process.execPath, [script], { encoding: 'utf8', env: { ...process.env, PATH: npm.path } });

    assert.equal(result.status, 0, result.stderr);
    assert.match(npm.calls(), /^install @biomejs\/cli-[a-z0-9-]+@9\.9\.9 --no-save --no-audit --no-fund$/);
});

test('the composer lock check starts Composer', (t) => {
    const composer = stub(t, 'composer', '.bat');
    const repo = path.join(composer.dir, 'repo');
    fs.mkdirSync(path.join(repo, 'src'), { recursive: true });
    for (const file of ['composer.json', 'composer.lock']) fs.writeFileSync(path.join(repo, 'src', file), '{}');
    const original = process.env.PATH;
    t.after(() => {
        process.env.PATH = original;
    });
    process.env.PATH = composer.path;

    assert.equal(validateComposerLock(repo), 0);
    assert.match(composer.calls(), /validate --strict .*--check-lock$/);
});
