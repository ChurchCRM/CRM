const { test } = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const script = path.join(__dirname, '../../scripts/build/generate-signatures-node.js');
const sha1 = (text) => crypto.createHash('sha1').update(text).digest('hex');

// The generator signs the src/ next to its own scripts/build/, so a copy of it in a temp tree
// signs a fixture and leaves the checkout's src/admin/data/signatures.json alone.
function sign(files) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'signatures-test-'));
    try {
        fs.mkdirSync(path.join(root, 'scripts', 'build'), { recursive: true });
        fs.copyFileSync(script, path.join(root, 'scripts', 'build', 'generate-signatures-node.js'));
        fs.writeFileSync(path.join(root, 'package.json'), JSON.stringify({ version: '1.2.3' }));
        for (const [file, content] of Object.entries(files)) {
            fs.mkdirSync(path.dirname(path.join(root, 'src', file)), { recursive: true });
            fs.writeFileSync(path.join(root, 'src', file), content);
        }
        execFileSync(process.execPath, [path.join(root, 'scripts', 'build', 'generate-signatures-node.js')], { stdio: 'pipe' });
        return JSON.parse(fs.readFileSync(path.join(root, 'src', 'admin', 'data', 'signatures.json'), 'utf8'));
    } finally {
        fs.rmSync(root, { recursive: true, force: true });
    }
}

test('the release manifest signs the locale catalog with the sha1 of its content', () => {
    const catalog = '{"en_US":{"name":"English"}}';
    const manifest = sign({
        'locale/locales.json': catalog,
        'locale/locale-stats.json': '{}',
        'index.php': '<?php',
    });

    assert.deepEqual(manifest.files.find((entry) => entry.filename === 'locale/locales.json'), {
        filename: 'locale/locales.json',
        sha1: sha1(catalog),
    });
    // The catalog is the one JSON file the generator signs: other JSON under src/ stays out.
    assert.deepEqual(manifest.files.map((entry) => entry.filename), ['index.php', 'locale/locales.json']);
    assert.equal(manifest.version, '1.2.3');
    assert.equal(manifest.sha1, sha1(JSON.stringify(manifest.files)));
});
