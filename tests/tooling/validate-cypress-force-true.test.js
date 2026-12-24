const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test } = require('node:test');

const { countForceTrueOptions, countInRoot } = require('../../scripts/lint/validate-cypress-force-true');
const SCRIPT = path.join(__dirname, '..', '..', 'scripts', 'lint', 'validate-cypress-force-true.js');

test('counts actual force: true option properties including quoted keys', () => {
    const sample = `
        cy.get('#a').click({ force: true });
        cy.get('#b').click({ 'force': true });
        cy.get('#c').click({ "force": true });
        cy.get('#d').click({ force /* reason */ : true });
    `;
    assert.equal(countForceTrueOptions(sample, 'sample.js'), 4);
});

test('ignores force: true inside comments, strings, templates, ternaries, and non-matching identifiers', () => {
    const sample = `
        // Necessary because force: true bypasses overlay
        /* Avoid force: true unless justified */
        const msg = "do not use force: true here";
        const msg2 = 'also force: true';
        const tmpl = \`template force: true\`;
        const t1 = cond ? force : true;
        const t2 = cond ? 'force' : true;
        const obj = { myforce: true, force: trueish, force: false };
    `;
    assert.equal(countForceTrueOptions(sample, 'sample.js'), 0);
});

test('handles regex literals, division after calls, and block-followed regex correctly', () => {
    const sample = `
        const token = html.match(/name="csrf_token" value="([^"]+)"/);
        const ratio = obj.getTotal() / 2;
        if (cond) { doWork(); } /force: true/.test(x);
        cy.get('#submit').click({ force: true });
        cy.get('#save').click({ "force": true });
    `;
    assert.equal(countForceTrueOptions(sample, 'sample.js'), 2);
});

test('counts force: true after member calls named for, while, if, or with', () => {
    const sample = `
        const a = obj.for(x) / 2; cy.get('#a').click({ force: true });
        const b = obj.while(y) / 2; cy.get('#b').click({ force: true });
        const c = obj.if(z) / 2; cy.get('#c').click({ force: true });
        const d = obj.with(w) / 2; cy.get('#d').click({ force: true });
    `;
    assert.equal(countForceTrueOptions(sample, 'sample.js'), 4);
});

test('scans template substitutions as code while ignoring surrounding template text', () => {
    const sample = `
        const s = \`literal force: true \${JSON.stringify({ force: true })} trailing force: true\`;
        const nested = \`outer force: true \${\`inner force: true \${run({ 'force': true })}\`}\`;
    `;
    assert.equal(countForceTrueOptions(sample, 'sample.ts'), 2);
});

test('handles nested JS/TS files, exit codes, and rejects invalid --root and --max', () => {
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

        const invalidMax = spawnSync(process.execPath, [SCRIPT, '--root', tmp, '--max', 'abc'], { encoding: 'utf8' });
        assert.equal(invalidMax.status, 1);
        assert.match(invalidMax.stderr, /Invalid --max value/);

        const missingRoot = spawnSync(process.execPath, [SCRIPT, '--root'], { encoding: 'utf8' });
        assert.equal(missingRoot.status, 1);
        assert.match(missingRoot.stderr, /Missing value for --root/);

        const nonexistentRoot = spawnSync(process.execPath, [SCRIPT, '--root', path.join(tmp, 'nope')], { encoding: 'utf8' });
        assert.equal(nonexistentRoot.status, 1);
        assert.match(nonexistentRoot.stderr, /Invalid --root directory/);

        const emptyRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'force-true-empty-'));
        try {
            const noCypressRoot = spawnSync(process.execPath, [SCRIPT, '--root', emptyRoot], { encoding: 'utf8' });
            assert.equal(noCypressRoot.status, 1);
            assert.match(noCypressRoot.stderr, /expected both cypress\/e2e and cypress\/support/);

            fs.mkdirSync(path.join(emptyRoot, 'cypress', 'e2e'), { recursive: true });
            const partialRoot = spawnSync(process.execPath, [SCRIPT, '--root', emptyRoot], { encoding: 'utf8' });
            assert.equal(partialRoot.status, 1);
            assert.match(partialRoot.stderr, /expected both cypress\/e2e and cypress\/support/);
        } finally {
            fs.rmSync(emptyRoot, { recursive: true, force: true });
        }
    } finally {
        fs.rmSync(tmp, { recursive: true, force: true });
    }
});
