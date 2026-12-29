const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/newcomer-path.yml'), 'utf8');

test('runs on a schedule and by hand, never for a pull request', () => {
    assert.match(workflow, /^on:\n {2}schedule:\n/m);
    assert.match(workflow, /^ {2}workflow_dispatch:/m);
    assert.doesNotMatch(workflow, /pull_request/);
    assert.match(workflow, /^permissions:\n {2}contents: read\n\n/m);
});

test('hides host Node and Composer so the Docker-only path is what runs', () => {
    assert.match(workflow, /PATH: \/usr\/sbin:\/usr\/bin:\/sbin:\/bin/);
    assert.match(workflow, /if command -v node \|\| command -v composer; then\n\s+echo .*\n\s+exit 1/);
    const hide = workflow.indexOf('name: Hide host Node and Composer');
    assert.ok(hide > 0 && hide < workflow.indexOf('name: Confirm the host has no Node or Composer'));
    assert.match(workflow, /for tool in node npm npx composer; do\n\s+while found=\$\(command -v "\$tool"\); do sudo mv "\$found" "\$found\.hidden"; done/);
});

test('walks the documented setup and PR check', () => {
    assert.match(workflow, /bash scripts\/dev\/setup-dev\.sh --docker/);
    assert.match(workflow, /bash scripts\/dev\/pr-check\.sh/);
    assert.match(workflow, /--spec cypress\/e2e\/ui\/dashboard\.landing\.spec\.js/);
    assert.ok(fs.existsSync(path.join(__dirname, '../../cypress/e2e/ui/dashboard.landing.spec.js')));
    assert.doesNotMatch(workflow, /\$\{\{\s*github\.event/);
});
