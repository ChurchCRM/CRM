const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const root = path.join(__dirname, '..', '..');
const chain = JSON.parse(fs.readFileSync(path.join(root, 'src/mysql/upgrade.json'), 'utf8'));
const baseline = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixtures/upgrade-start-versions.json'), 'utf8'));
const finalVersion = chain.current.dbVersion;

// Mirrors UpgradeService::upgradeDatabaseVersion: steps run in file order, and a step
// runs only when the database version is in its `versions` list.
function walk(chainDef, start) {
    let version = start;
    for (const step of Object.values(chainDef)) {
        if (step.versions.includes(version)) {
            version = step.dbVersion;
        }
    }
    return version;
}

test('every baseline start version still upgrades to the current release', () => {
    const stranded = baseline.filter((v) => walk(chain, v) !== finalVersion);
    assert.deepEqual(stranded, [], `No upgrade path to ${finalVersion} from: ${stranded.join(', ')}`);
});

test('the oldest 5.x release upgrades directly', () => {
    assert.equal(walk(chain, '5.17.0'), finalVersion);
    assert.equal(walk(chain, '2.0.0'), finalVersion);
});

test('the guard fails when a start version is removed from the chain', () => {
    const shrunk = JSON.parse(JSON.stringify(chain));
    shrunk['pre-6.0.0'].versions = shrunk['pre-6.0.0'].versions.filter((v) => v !== '5.17.0');
    assert.notEqual(walk(shrunk, '5.17.0'), finalVersion);
});

test('every script a step names exists', () => {
    const missing = Object.values(chain)
        .flatMap((s) => s.scripts)
        .filter((s) => !fs.existsSync(path.join(root, 'src', s)));
    assert.deepEqual(missing, []);
});
