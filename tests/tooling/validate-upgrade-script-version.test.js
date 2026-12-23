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

test('allows the unreleased event foreign key script to move into 7.9.3', () => {
    const oldScript = '/mysql/upgrade/7.9.2-event-foreign-keys.php';
    const newScript = '/mysql/upgrade/7.9.3-event-foreign-keys.php';
    const changes = {
        changedFiles: [`src${oldScript}`],
        addedFiles: [`src${newScript}`],
        baseJson: { 'pre-7.9.2': { scripts: [oldScript] }, current: { dbVersion: '7.9.3', scripts: [] } },
        headJson: { 'pre-7.9.2': { scripts: [] }, current: { dbVersion: '7.9.3', scripts: [newScript] } },
    };
    assert.deepEqual(checkUpgradeScriptVersions(changes), []);
    assert.equal(checkUpgradeScriptVersions({ ...changes, addedFiles: [] }).length, 1);
    assert.equal(checkUpgradeScriptVersions({ ...changes, changedFiles: [...changes.changedFiles, 'src/mysql/upgrade/7.9.2-bank-transfer.sql'] }).length, 1);
});

test('allows the restored pre-6.0.0 chain but not a new script named for a shipped 7.x release', () => {
    const base = { current: json.current };
    const head = { 'pre-3.4.0': { versions: ['3.3.2'], scripts: ['/mysql/upgrade/3.4.0.sql'], dbVersion: '3.4.0' }, current: json.current };
    assert.deepEqual(checkUpgradeScriptVersions({ addedFiles: ['src/mysql/upgrade/3.4.0.sql'], changedFiles: [], baseJson: base, headJson: head }), []);
    const added = checkUpgradeScriptVersions({ addedFiles: ['src/mysql/upgrade/7.8.3-x.sql'], changedFiles: [], baseJson: json, headJson: json });
    assert.equal(added.length, 1);
});

const { execFileSync, spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const fixtureEnv = Object.fromEntries(Object.entries(process.env).filter(([key]) => !key.startsWith('GIT_')));

// A repository whose master adds a script to a shipped step while the branch is out, then merges master in without committing.
function mergeInProgress(branchScript) {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'upgrade-merge-'));
    const git = (...args) => execFileSync('git', args, { cwd: dir, env: fixtureEnv, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
    const write = (file, text) => {
        fs.mkdirSync(path.dirname(path.join(dir, file)), { recursive: true });
        fs.writeFileSync(path.join(dir, file), text);
    };
    const upgradeJson = (shipped) => JSON.stringify({ 'pre-7.9.1': { versions: ['7.9.0'], scripts: shipped, dbVersion: '7.9.1' }, current: { versions: ['7.9.1'], scripts: [], dbVersion: '7.9.2' } }, null, 2);
    git('init', '-q', '-b', 'master');
    git('config', 'user.email', 'fixture@example.com');
    git('config', 'user.name', 'Fixture');
    fs.mkdirSync(path.join(dir, 'scripts', 'lint'), { recursive: true });
    fs.copyFileSync(path.join(__dirname, '..', '..', 'scripts', 'lint', 'validate-upgrade-script-version.js'), path.join(dir, 'scripts', 'lint', 'validate-upgrade-script-version.js'));
    write('src/mysql/upgrade.json', upgradeJson([]));
    git('add', '.');
    git('commit', '-q', '-m', 'base');
    git('checkout', '-q', '-b', 'feature');
    write('src/notes.txt', 'branch change\n');
    if (branchScript) {
        write(`src/mysql/upgrade/${branchScript}`, 'SELECT 1;\n');
    }
    git('add', '.');
    git('commit', '-q', '-m', 'branch');
    git('checkout', '-q', 'master');
    write('src/mysql/upgrade/7.9.1-from-master.sql', 'SELECT 1;\n');
    write('src/mysql/upgrade.json', upgradeJson(['/mysql/upgrade/7.9.1-from-master.sql']));
    git('add', '.');
    git('commit', '-q', '-m', 'master adds a script to a shipped step');
    git('update-ref', 'refs/remotes/origin/master', 'master');
    git('checkout', '-q', 'feature');
    git('merge', '-q', '--no-commit', '--no-ff', 'master');
    const result = spawnSync(process.execPath, ['scripts/lint/validate-upgrade-script-version.js'], { cwd: dir, env: fixtureEnv, encoding: 'utf8' });
    fs.rmSync(dir, { recursive: true, force: true });
    return result;
}

test('does not count the scripts that a merge of master brings in', () => {
    const result = mergeInProgress(null);
    assert.equal(result.status, 0, result.stderr);
});

test('still refuses a wrongly named script the branch adds itself during a merge', () => {
    const result = mergeInProgress('7.9.1-from-branch.sql');
    assert.equal(result.status, 1);
    assert.match(result.stderr, /7\.9\.1-from-branch\.sql is named for 7\.9\.1/);
    assert.doesNotMatch(result.stderr, /from-master/);
});
