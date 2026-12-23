const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test } = require('node:test');

const { countForceTrueOptions, countInRoot } = require('./validate-cypress-force-true');
const SCRIPT = path.join(__dirname, 'validate-cypress-force-true.js');

test('counts actual force: true option properties including quoted keys', () => {
    const sample = `
        cy.get('#a').click({ force: true });
        cy.get('#b').click({ 'force': true });
        cy.get('#c').click({ "force": true });
        cy.get('#d').click({ force /* reason */ : true });
    `;
    assert.equal(countForceTrueOptions(sample), 4);
});

test('ignores force: true inside comments, strings, templates, and non-matching identifiers', () => {
    const sample = `
        // Necessary because force: true bypasses overlay
        /* Avoid force: true unless justified */
        const msg = "do not use force: true here";
        const msg2 = 'also force: true';
        const tmpl = \`template force: true\`;
        const obj = { myforce: true, force: trueish, force: false };
    `;
    assert.equal(countForceTrueOptions(sample), 0);
});

test('handles nested JS/TS files and exit codes below, at, and above cap', () => {
    const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'force-true-lint-'));
    try {
        const nestedJs = path.join(tmp, 'cypress', 'e2e', 'nested', 'a.spec.js');
        const nestedTs = path.join(tmp, 'cypress', 'support', 'deep', 'b.ts');
        fs.mkdirSync(path.dirname(nestedJs), { recursive: true });
        fs.mkdirSync(path.dirname(nestedTs), { recursive: true });
        fs.writeFileSync(nestedJs, 'cy.get("x").click({ force: true });\n');
        fs.writeFileSync(nestedTs, 'cy.get("y").click({ "force": true });\n// force: true\n');

        assert.equal(countInRoot(tmp), 2);

        const below = spawnSync(process.execPath, [SCRIPT, '--root', tmp, '--max', '3'], { encoding: 'utf8' });
        assert.equal(below.status, 0);
        assert.match(below.stdout, /lower MAX_FORCE_TRUE to 2/);

        const at = spawnSync(process.execPath, [SCRIPT, '--root', tmp, '--max', '2'], { encoding: 'utf8' });
        assert.equal(at.status, 0);

        const above = spawnSync(process.execPath, [SCRIPT, '--root', tmp, '--max', '1'], { encoding: 'utf8' });
        assert.equal(above.status, 1);
        assert.match(above.stderr, /Found 2 occurrences/);
    } finally {
        fs.rmSync(tmp, { recursive: true, force: true });
    }
});
