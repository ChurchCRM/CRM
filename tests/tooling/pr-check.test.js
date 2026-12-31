const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const check = require('../../scripts/dev/pr-check.js');

test('parses repeatable specs and pages', () => {
    const opts = check.parseArgs(['--spec', 'a.spec.js,b.spec.js', '--page', '/x', '--page', '/y', '--base', 'main']);
    assert.deepEqual(opts, { specs: ['a.spec.js', 'b.spec.js'], pages: ['/x', '/y'], base: 'main' });
    assert.throws(() => check.parseArgs(['--bogus']), /Unknown/);
    assert.throws(() => check.parseArgs(['--spec']), /incomplete/);
});

test('counts only Cypress specs under cypress/e2e', () => {
    assert.ok(check.isSpec('cypress/e2e/ui/a.spec.js'));
    assert.ok(check.isSpec('cypress/e2e/api/b.spec.ts'));
    assert.ok(!check.isSpec('cypress/support/commands.js'));
    assert.ok(!check.isSpec('src/a.spec.js'));
});

test('lints in the dev container first, then the host, else reports not run', () => {
    const inContainer = check.lintCommand('cid1', true);
    assert.equal(inContainer.where, 'dev container');
    assert.ok(inContainer.args.includes('cid1'));
    assert.match(inContainer.args.at(-1), /npm run --silent lint$/);
    assert.deepEqual(check.lintCommand(null, true).args, ['run', '--silent', 'lint']);
    assert.equal(check.lintCommand(null, false), null);
});

test('runs each spec under the Cypress config whose specPattern covers it', () => {
    const { runs, other } = check.groupSpecs([
        'cypress/e2e/ui/a.spec.js',
        'cypress/e2e/ui-admin/b.spec.js',
        'cypress/e2e/api/c.spec.js',
        'cypress/e2e/upgrade/d.spec.js',
    ]);
    assert.deepEqual(runs, [
        { config: 'cypress/configs/docker.config.ts', label: 'Cypress', specs: ['cypress/e2e/ui/a.spec.js', 'cypress/e2e/api/c.spec.js'] },
        { config: 'cypress/configs/docker-admin.config.ts', label: 'Cypress (admin UI)', specs: ['cypress/e2e/ui-admin/b.spec.js'] },
    ]);
    assert.deepEqual(other, ['cypress/e2e/upgrade/d.spec.js']);
    const cy = check.cypressCommand(runs[1].specs, '15.21.2', 'http://localhost/', runs[1].config);
    assert.deepEqual(cy.args.slice(-4), ['--config-file', 'cypress/configs/docker-admin.config.ts', '--spec', 'cypress/e2e/ui-admin/b.spec.js']);
    assert.match(check.cypressLine({ status: 0, out: '' }, runs[1].specs, runs[1].label), /^- Cypress \(admin UI\): passed/);
});

test('runs specs and screenshots from images that match node_modules', () => {
    const cy = check.cypressCommand(['cypress/e2e/a.spec.js', 'cypress/e2e/b.spec.js'], '15.21.2', 'http://localhost/');
    assert.ok(cy.args.includes('cypress/included:15.21.2'));
    assert.ok(cy.args.includes('CYPRESS_BASE_URL=http://localhost/'));
    assert.equal(cy.args.at(-1), 'cypress/e2e/a.spec.js,cypress/e2e/b.spec.js');
    const pw = check.screenshotCommand(['/people/dashboard'], '1.65.2', 'http://localhost/');
    assert.ok(pw.args.includes('mcr.microsoft.com/playwright:v1.65.2-noble'));
    assert.deepEqual(pw.args.slice(-4), ['scripts/dev/pr-screenshots.mjs', 'http://localhost/', 'pr-screenshots', '/people/dashboard']);
});

test('forwards the database settings the row-count guard reads to the Cypress container', () => {
    const guard = fs.readFileSync(path.join(__dirname, '../../cypress/configs/row-count-guard.ts'), 'utf8');
    const read = [...guard.matchAll(/process\.env\.((?:ROW_GUARD_DB|DATABASE|MYSQL)_\w+)/g)].map((m) => m[1]);
    assert.ok(read.includes('DATABASE_PORT'));

    const cy = check.cypressCommand(['cypress/e2e/a.spec.js'], '15.21.2', 'http://localhost/');
    const beforeImage = cy.args.slice(0, cy.args.indexOf('cypress/included:15.21.2'));
    const passed = beforeImage.filter((arg, i) => beforeImage[i - 1] === '-e');
    for (const name of new Set(read)) assert.ok(passed.includes(name), `${name} is not passed to the container`);
    // By name only: docker copies the host's value, so a password never appears in the command.
    assert.ok(!passed.some((arg) => /^(?:ROW_GUARD_DB|DATABASE|MYSQL)_\w+=/.test(arg)));
});

test('summarizes results for the PR body without overstating them', () => {
    assert.match(check.lintLine({ status: 0, out: '✓ All 37 checks passed.' }, 'host'), /passed, all 37 checks passed \(host\)/);
    assert.match(check.lintLine({ status: 1, out: '' }, 'host'), /\*\*failed\*\*/);

    const cypressOut = '  \u001b[32m✔\u001b[39m  All specs passed!     00:20        9        9        -        -        -  ';
    assert.match(check.cypressLine({ status: 0, out: cypressOut }, ['a.spec.js']), /passed \(9\/9 tests passed in 00:20\): `a.spec.js`/);
    const failedOut = '  ✖  1 of 2 failed (50%)     00:31       12       10        2        -        -  ';
    assert.match(check.cypressLine({ status: 2, out: failedOut }, ['a.spec.js']), /\*\*failed\*\* \(10\/12 tests passed/);

    const shot = (o) => JSON.stringify({ file: 'f.png', page: '/p', viewport: 'phone', scheme: 'dark', status: 200, hscroll: false, redirected: null, errors: [], ...o });
    const clean = check.screenshotLines({ status: 0, out: `${shot()}\n${shot()}` });
    assert.match(clean[0], /2 images/);
    assert.match(clean[1], /No horizontal scroll/);
    const flagged = check.screenshotLines({ status: 0, out: `${shot({ status: 500 })}\n${shot({ hscroll: true })}` });
    assert.ok(flagged.some((l) => /HTTP 500/.test(l)));
    assert.ok(flagged.some((l) => /Horizontal scroll\*\*: \/p \(phone, dark\)/.test(l)));
    assert.match(check.screenshotLines({ status: 1, out: '' })[0], /\*\*failed\*\*/);
});

test('prints a PASS UI validation block only for a complete, clean run', () => {
    const shot = (o) => JSON.stringify({ file: 'f.png', page: '/p', viewport: 'phone', scheme: 'dark', status: 200, hscroll: false, redirected: null, errors: [], ...o });
    const run = (shots, status = 0) => check.uiValidation({ status, out: shots.join('\n') }, ['/p']);
    const six = (o) => [...Array(5).fill(shot()), shot(o)];

    const clean = run(six());
    assert.equal(clean.passed, true);
    assert.deepEqual(clean.lines, [
        '## UI validation',
        '- Verdict: PASS',
        '- Pages checked: /p',
        '- Widths: 1280, 820, 375',
        '- Themes: light, dark',
        '- Console errors: none',
        '- Horizontal scroll: none',
    ]);

    assert.ok(run(six({ errors: ['boom'] })).lines.includes('- Console errors: 1: /p (phone, dark)'));
    assert.ok(run(six({ hscroll: true })).lines.includes('- Horizontal scroll: 1: /p (phone, dark)'));
    for (const bad of [{ errors: ['boom'] }, { hscroll: true }, { status: 500 }, { redirected: '/session/begin' }]) {
        assert.equal(run(six(bad)).passed, false);
    }
    assert.equal(run(six().slice(1)).passed, false);
    assert.ok(run([], 1).lines.includes('- Console errors: unavailable'));
});
