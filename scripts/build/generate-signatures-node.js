#!/usr/bin/env node
// scripts/build/generate-signatures-node.js
// Reproduces the Grunt generateSignatures output deterministically
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const repoRoot = path.resolve(__dirname, '..', '..');
const srcDir = path.join(repoRoot, 'src');
const outFile = path.join(srcDir, 'admin/data/signatures.json');
const pkgPath = path.join(repoRoot, 'package.json');
let version = null;
try {
  version = require(pkgPath).version;
} catch (e) {
  // ignore
}

const excludes = [
  /^\.htaccess$/,
  /^\.gitignore$/,
  /^composer\.lock$/,
  /^Include\/Config\.php$/,
  /^Include\/SystemID\.php$/,
  /^Include\/SetupOwner\.php$/,
  /^Include\/TelemetryMilestones\.php$/,
  /^propel\/propel\.php$/,
  /^integrityCheck\.json$/,
  /^Images\/Person\/thumbnails\//,
  // Uploaded church logo — runtime data, must never be signed or reported as an orphan.
  // Keep in sync with AppIntegrityService::isExcludedFromOrphanDetection().
  /^Images\/church-logo\.png$/,
  /^vendor\/.*\/example\//,
  /^vendor\/.*\/tests\//,
  /^vendor\/.*\/_test\//,
  /^vendor\/.*\/docs\//,
  // Community plugins are installed at runtime and must never be shipped in
  // signatures.json (they'd otherwise be reported as orphans on every install).
  // Keep this in sync with AppIntegrityService::isExcludedFromOrphanDetection().
  /^plugins\/community\//,
  // Church-supplied Member Portal themes and, later, other church-supplied
  // module types (member-portal-design.md §3.8). They are uploaded by the
  // church's administrator and survive every upgrade, so they are never part of
  // a release. The `default` theme is the exception: it ships with the release
  // and keeps its signatures, which is why the lookahead is here and the PHP
  // side exempts the whole of Include/themes/ from ORPHAN detection only.
  /^Include\/themes\/(?!default\/)/,
  /^Include\/modules\//,
  // Twig's compile cache for the portal — generated at runtime.
  /^Include\/cache\//
];

function isExcluded(rel) {
  for (const ex of excludes) {
    if (ex instanceof RegExp) {
      if (ex.test(rel)) return true;
    } else if (typeof ex === 'string') {
      if (rel.indexOf(ex) === 0) return true;
    }
  }
  return false;
}

function walkDir(dir, base) {
  const entries = fs.readdirSync(dir, { withFileTypes: true });
  let out = [];
  for (const e of entries) {
    const full = path.join(dir, e.name);
    const rel = path.join(base, e.name).replace(/\\/g, '/');
    if (e.isDirectory()) {
      // skip vendor examples/tests/docs quickly by pattern
      if (isExcluded(rel + '/')) continue;
      out = out.concat(walkDir(full, rel));
    } else if (e.isFile()) {
      const ext = path.extname(e.name).toLowerCase();
      if (ext !== '.php' && ext !== '.js' && rel !== 'Include/Config.php.example' && rel !== 'locale/locales.json') continue;
      if (isExcluded(rel)) continue;
      out.push(rel);
    }
  }
  return out;
}

const files = walkDir(srcDir, '');
files.sort();

const filesArray = files.map((rel) => {
  const full = path.join(srcDir, rel);
  const buf = fs.readFileSync(full);
  const sha1 = crypto.createHash('sha1').update(buf).digest('hex');
  return { filename: rel, sha1 };
});

const aggregate = crypto.createHash('sha1').update(JSON.stringify(filesArray)).digest('hex');

const signatures = { version: version || null, files: filesArray, sha1: aggregate };

const outDir = path.dirname(outFile);
if (!fs.existsSync(outDir)) {
  fs.mkdirSync(outDir, { recursive: true });
}
fs.writeFileSync(outFile, JSON.stringify(signatures));
console.log('Wrote', outFile, 'checked=', filesArray.length);
