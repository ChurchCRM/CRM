#!/usr/bin/env node

const fs = require('fs');
const path = require('path');
const { execFileSync, execSync, spawnSync } = require('child_process');

const fullScan = process.argv.includes('--all');

console.log('🔍 PHP Syntax Validation');
console.log('========================\n');

const root = path.join(__dirname, '../..');
const srcDir = path.join(root, 'src');
const isCheckedPhp = (f) => f.endsWith('.php') && !f.split('/').includes('vendor');

// CI (--all): every file the release signs, plus the PHP tests.
function allFiles() {
    const signaturesPath = path.join(srcDir, 'admin/data/signatures.json');
    if (!fs.existsSync(signaturesPath)) {
        console.log('ℹ️  signatures.json not found — generating now...\n');
        execSync(`node "${path.join(root, 'scripts/build/generate-signatures-node.js')}"`, { stdio: 'inherit' });
    }
    const signed = JSON.parse(fs.readFileSync(signaturesPath, 'utf8'))
        .files.map((f) => (typeof f === 'string' ? f : f.filename))
        .filter(isCheckedPhp)
        .map((f) => path.join(srcDir, f));
    return [...signed, ...testFiles(path.join(root, 'tests/php'))];
}

function testFiles(directory) {
    if (!fs.existsSync(directory)) return [];
    return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const file = path.join(directory, entry.name);
        if (entry.isDirectory()) return entry.name === 'vendor' ? [] : testFiles(file);
        return entry.name.endsWith('.php') ? [file] : [];
    });
}

// Local default: only files that changed (staged, unstaged, untracked, or committed but
// unmerged). Read from git, not signatures.json, which is stale for newly added files.
function changedFiles() {
    const runGit = (args) => {
        try {
            return execFileSync('git', args, { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] })
                .split('\n')
                .map((l) => l.trim())
                .filter(Boolean);
        } catch {
            return null;
        }
    };

    const mergeBase = runGit(['merge-base', 'HEAD', 'origin/master'])?.[0] || runGit(['merge-base', 'HEAD', 'master'])?.[0] || null;
    const lists = [
        mergeBase ? runGit(['diff', '--name-only', mergeBase, 'HEAD']) : null,
        runGit(['diff', '--name-only', 'HEAD']),
        runGit(['ls-files', '--others', '--exclude-standard']),
    ];
    if (lists.every((l) => l === null)) return null;

    return [...new Set(lists.flatMap((l) => l || []))]
        .filter((f) => /^(src|tests\/php)\//.test(f) && isCheckedPhp(f))
        .map((f) => path.join(root, f));
}

let phpFiles = fullScan ? null : changedFiles();
if (phpFiles) {
    console.log(`🔎 Scoped run: checking ${phpFiles.length} changed PHP file(s) (use --all for a full scan)\n`);
} else {
    phpFiles = allFiles();
}
// Deleted files stay in the diff.
phpFiles = phpFiles.filter((f) => fs.existsSync(f));

if (phpFiles.length === 0) {
    console.log('✨ No changed PHP files to validate.');
    process.exit(0);
}

// `php -l` takes many files since PHP 8.3, which skips one process start per file.
// The batch also keeps the command line under the Windows limit. An older PHP lints
// only the first file, so require one success line per file.
const BATCH = 50;
let failed = false;
for (let i = 0; i < phpFiles.length; i += BATCH) {
    const batch = phpFiles.slice(i, i + BATCH);
    const result = spawnSync('php', ['-l', ...batch], { encoding: 'utf8' });
    const passed = (result.stdout || '').match(/^No syntax errors detected in /gm)?.length || 0;
    if (result.status !== 0 || passed !== batch.length) {
        failed = true;
        console.log(`${result.stdout || ''}${result.stderr || result.error?.message || ''}`.replace(/^No syntax errors detected in .*\n/gm, ''));
    }
}

if (failed) {
    console.log('❌ PHP syntax validation failed (PHP 8.4 or newer is required).');
    process.exit(1);
}
console.log(`✨ ${phpFiles.length} PHP files passed syntax validation.`);
