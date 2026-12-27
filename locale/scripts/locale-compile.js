#!/usr/bin/env node
'use strict';

/**
 * Build-time catalogs: write every locale's .po/.mo from its JSON
 * (src/locale/i18n/<locale>.json, the source of truth) for PHP gettext.
 *
 * The generated files under src/locale/textdomain are gitignored. This is the
 * step that produces them: `npm run build` runs it (so the release ZIP and the
 * Docker images carry the catalogs), CI runs it in the lint suite and the
 * locale gate, and a developer runs it after a fresh checkout. It reads the
 * JSON and writes only .po/.mo: no queue batch is consumed and no JSON is
 * rewritten. A locale that ends without a non-empty .mo fails the run, so a
 * missed compile cannot ship as a silent English fallback.
 *
 * --out-dir <dir> writes the catalogs under <dir> instead. The catalog test
 * uses it, so it never reads a catalog that the parallel "locale files in
 * sync" lint check is rewriting.
 */

const fs = require('fs');
const path = require('path');
const repo = require('./lib/locale-repo');

const outIndex = process.argv.indexOf('--out-dir');
if (outIndex !== -1 && !process.argv[outIndex + 1]) {
    console.error('❌ --out-dir needs a directory');
    process.exit(1);
}
const textdomain = outIndex === -1 ? undefined : path.resolve(process.argv[outIndex + 1]);

try {
    require.resolve('gettext-parser');
} catch {
    console.error('❌ Missing dependency: gettext-parser. Run `npm ci` first — no files were changed.');
    process.exit(1);
}
const entries = repo.loadSource();
if (entries.length === 0) {
    console.error('❌ locale/messages.po has no terms; refusing to compile catalogs');
    process.exit(1);
}

const targets = repo.targetLocales();
const missing = [];
for (const target of targets) {
    repo.writeCatalogs(repo.loadLocale(target, entries, textdomain), entries);
    const mo = repo.paths(target, textdomain).mo;
    if (!fs.existsSync(mo) || fs.statSync(mo).size === 0) missing.push(target.code);
}
if (missing.length) {
    console.error(`❌ locale:compile — no .mo produced for: ${missing.join(', ')}`);
    process.exit(1);
}
console.log(`✅ locale:compile — .po/.mo written for ${targets.length} locales`);
