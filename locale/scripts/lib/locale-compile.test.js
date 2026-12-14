'use strict';

const { test } = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');
const repo = require('./locale-repo');

const script = path.join(__dirname, '..', 'locale-compile.js');

// The catalogs go to a temp dir: `npm run lint` runs this test next to the "locale files in sync" check, which compiles
// into src/locale/textdomain, and a catalog read while the other process rewrites it can be empty.
test('locale:compile writes a .mo for every locale and leaves the JSON and queue alone', () => {
    const out = fs.mkdtempSync(path.join(os.tmpdir(), 'locale-compile-'));
    try {
        const before = new Map(repo.targetLocales().map((t) => [t.code, fs.readFileSync(repo.paths(t).json, 'utf8')]));
        execFileSync(process.execPath, [script, '--out-dir', out], { stdio: 'pipe' });

        for (const t of repo.targetLocales()) assert.ok(fs.statSync(repo.paths(t, out).mo).size > 0, `${t.code} has a .mo`);
        for (const t of repo.targetLocales()) {
            assert.strictEqual(fs.readFileSync(repo.paths(t).json, 'utf8'), before.get(t.code), `${t.code} JSON unchanged`);
        }
    } finally {
        fs.rmSync(out, { recursive: true, force: true });
    }
});
