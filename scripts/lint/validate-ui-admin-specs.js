#!/usr/bin/env node

/**
 * Ensures specs under cypress/e2e/ui-admin/ use the `admin.` filename prefix
 * so area-based CI selection stays accurate (#14045).
 */

const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..', '..');
const dir = path.join(root, 'cypress', 'e2e', 'ui-admin');

// Specs tracked for relocation out of ui-admin/ in follow-up work for #14045.
const LEGACY_ALLOWLIST = new Set([
    'admin-page-load-health.spec.js',
    'event-editor.spec.js',
    'event-types.spec.js',
    'portal.e2e-staff.spec.js',
    'repeat-event-editor.spec.js',
]);

const invalid = fs
    .readdirSync(dir)
    .filter((name) => name.endsWith('.spec.js'))
    .filter((name) => !name.startsWith('admin.') && !LEGACY_ALLOWLIST.has(name));

if (invalid.length > 0) {
    console.error('✖ Specs in cypress/e2e/ui-admin/ must start with `admin.` (or belong in cypress/e2e/ui/):');
    for (const name of invalid) {
        console.error(`  - ${name}`);
    }
    process.exit(1);
}

console.log('✓ cypress/e2e/ui-admin/ spec naming check passed.');
