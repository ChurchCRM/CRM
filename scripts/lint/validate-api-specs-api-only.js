#!/usr/bin/env node

/**
 * API specs under cypress/e2e/api/ test the API: no page visits, no sign-in through the login page.
 * Page and HTML checks belong in cypress/e2e/ui/ or cypress/e2e/ui-admin/. A cookie session in an
 * API spec comes from cy.setup*ApiSession() or cy.freshAdminApiLogin() (a form POST).
 */

const fs = require('fs');
const path = require('path');

const root = process.argv[2] || path.join(__dirname, '..', '..', 'cypress', 'e2e', 'api');
const forbidden = [
    { pattern: /\bcy\.visit\(/, why: 'cy.visit() loads a page; move the check to cypress/e2e/ui or ui-admin' },
    { pattern: /\bcy\.setup(?!\w*ApiSession)\w*Session\(/, why: 'UI login helper; use the matching cy.setup*ApiSession()' },
    { pattern: /\bcy\.(freshAdminFormLogin|loginWithCredentials)\(/, why: 'UI login helper; use cy.freshAdminApiLogin()' },
];

const specs = (dir) =>
    fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) return specs(full);
        return entry.name.endsWith('.spec.js') ? [full] : [];
    });

const findings = specs(root).flatMap((file) =>
    fs
        .readFileSync(file, 'utf8')
        .split('\n')
        .flatMap((line, index) =>
            forbidden.filter(({ pattern }) => pattern.test(line)).map(({ why }) => `${path.relative(process.cwd(), file)}:${index + 1}: ${why}`),
        ),
);

if (findings.length > 0) {
    console.error('✖ API specs must not drive the UI:');
    findings.forEach((finding) => console.error(`  ${finding}`));
    process.exit(1);
}
console.log('✓ API specs use no page visits or UI login helpers.');
