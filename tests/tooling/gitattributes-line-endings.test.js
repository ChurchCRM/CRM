const { test } = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const root = path.join(__dirname, '../..');
// The file types biome formats, in the folders biome.json includes.
const formatted = /\.(?:[cm]?[jt]sx?|jsonc?|css)$/;

test('every file biome formats is checked out with LF line endings', () => {
    // biome.json sets lineEnding "lf". Without an eol=lf rule, git checks a file out
    // with CRLF where core.autocrlf is true (the Windows default) and biome fails on it.
    // --eol prints "i/<index> w/<worktree> attr/<attributes>\t<path>". The attributes
    // come from .gitattributes, so they read the same on every platform.
    const listing = execFileSync('git', ['ls-files', '--eol', '--', 'src', 'webpack'], {
        cwd: root,
        encoding: 'utf8',
        maxBuffer: 64 * 1024 * 1024,
    });
    const unpinned = listing
        .split('\n')
        .map((line) => line.split('\t'))
        .filter(([info, file]) => file && formatted.test(file) && !/attr\/.*\beol=lf\b/.test(info))
        .map(([, file]) => file);

    assert.deepEqual(unpinned, [], 'add an eol=lf rule for these files to .gitattributes');
});
