const assert = require('node:assert/strict');
const { test } = require('node:test');
const { checkUpgradeScriptVersions } = require('../../scripts/lint/validate-upgrade-script-version.js');

const json = { 'pre-7.8.4': { versions: ['7.8.3'], scripts: [] }, current: { versions: ['7.8.8'], scripts: [], dbVersion: '7.9.0' } };
const check = (changedFiles) => checkUpgradeScriptVersions({ addedFiles: [], changedFiles, baseJson: json, headJson: json });

test('refuses an edit to a shipped upgrade script', () => {
    const [problem, ...rest] = check(['src/mysql/upgrade/7.8.3-member-sign-in.sql']);
    assert.equal(rest.length, 0);
    assert.match(problem, /7\.8\.3-member-sign-in\.sql has shipped and is frozen/);
    assert.match(problem, /new 7\.9\.0 script/);
});

test('allows edits to the next release script and to files outside the upgrade folder', () => {
    assert.deepEqual(check(['src/mysql/upgrade/7.9.0-drop-fam-email.sql', 'src/mysql/install/Install.sql']), []);
});

test('allows the restored pre-6.0.0 chain but not a new script named for a shipped 7.x release', () => {
    const base = { current: json.current };
    const head = { 'pre-3.4.0': { versions: ['3.3.2'], scripts: ['/mysql/upgrade/3.4.0.sql'], dbVersion: '3.4.0' }, current: json.current };
    assert.deepEqual(checkUpgradeScriptVersions({ addedFiles: ['src/mysql/upgrade/3.4.0.sql'], changedFiles: [], baseJson: base, headJson: head }), []);
    const added = checkUpgradeScriptVersions({ addedFiles: ['src/mysql/upgrade/7.8.3-x.sql'], changedFiles: [], baseJson: json, headJson: json });
    assert.equal(added.length, 1);
});
