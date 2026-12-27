const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test } = require('node:test');
const { countTests, MAX_TESTS } = require('../../scripts/lint/validate-smoke-budget.js');

const script = path.join(__dirname, '..', '..', 'scripts', 'lint', 'validate-smoke-budget.js');

const areas = {
    SMOKE_AREAS: [
        { page: '/a', personas: ['all', 'one'] },
        { page: '/b', personas: ['all'] },
    ],
    WALLED_AREAS: ['/b'],
    PORTAL_PAGES: ['/portal/'],
};

test('counts a persona spec as its areas plus one refused area', () => {
    assert.equal(countTests(['runStaffSmoke("all");'], areas), 2);
    assert.equal(countTests(['runStaffSmoke("one");'], areas), 2);
});

test('counts the portal spec and the it() calls of any other spec', () => {
    assert.equal(countTests(['runPortalSmoke("portal-only");', 'it("a", () => {}); it("b", () => {});'], areas), 4);
});

test('the smoke suite in the repository is within its budget', () => {
    const result = spawnSync(process.execPath, [script], { encoding: 'utf8' });
    assert.equal(result.status, 0, result.stderr);
});

test('the check fails on a smoke folder over the budget', () => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'smoke-budget-'));
    fs.mkdirSync(path.join(root, 'cypress', 'support'), { recursive: true });
    fs.mkdirSync(path.join(root, 'cypress', 'e2e', 'smoke'), { recursive: true });
    fs.writeFileSync(path.join(root, 'cypress', 'support', 'smoke-areas.js'), 'export const SMOKE_AREAS = []; export const WALLED_AREAS = []; export const PORTAL_PAGES = [];\n');
    fs.writeFileSync(path.join(root, 'cypress', 'e2e', 'smoke', 'big.spec.js'), 'it("x", () => {});\n'.repeat(MAX_TESTS + 1));
    const result = spawnSync(process.execPath, [script, root], { encoding: 'utf8' });
    assert.equal(result.status, 1);
    assert.match(result.stderr, /budget is/);
});
