#!/usr/bin/env node

/**
 * Ensures specs under cypress/e2e/ui-admin/ use the `admin.` filename prefix
 * so area-based CI selection stays accurate (#14045).
 */

const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..', '..');
const dir = path.join(root, 'cypress', 'e2e', 'ui-admin');

const ADMIN_PAGE_REF = /(?:\/?admin\/|\/plugins\/management|runPageGates\s*\([^)]*["']admin["']|ADMIN_HEALTH_PAGES|visitPeopleImport)/;

const specs = fs.readdirSync(dir).filter((name) => name.endsWith('.spec.js'));

const invalid = specs.filter((name) => !name.startsWith('admin.'));
const missingAdminRef = specs.filter((name) => {
    const content = fs.readFileSync(path.join(dir, name), 'utf8');
    return !ADMIN_PAGE_REF.test(content);
});

if (invalid.length > 0 || missingAdminRef.length > 0) {
    if (invalid.length > 0) {
        console.error('✖ Specs in cypress/e2e/ui-admin/ must start with `admin.` (or belong in cypress/e2e/ui/):');
        for (const name of invalid) {
            console.error(`  - ${name}`);
        }
    }
    if (missingAdminRef.length > 0) {
        console.error('✖ Specs in cypress/e2e/ui-admin/ must open at least one admin page (/admin/ or /plugins/management):');
        for (const name of missingAdminRef) {
            console.error(`  - ${name}`);
        }
    }
    process.exit(1);
}

console.log('✓ cypress/e2e/ui-admin/ spec naming and admin-page check passed.');
