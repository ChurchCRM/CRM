const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test } = require('node:test');
const { compareFingerprints, snapshot, verify, DUMP_FILE } = require('../../scripts/ci/db-move-check');

const rows = (people, hash) => `person_per\t${people}\nfamily_fam\t0\npeople_hash\t${hash}\n`;
const runner = (fingerprintOutput) => (cmd, args) => (args.join(' ').includes('mysqldump') ? '-- dump' : fingerprintOutput);

test('a moved database with the same rows passes', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'db-move-'));
    snapshot(dir, ['-f', 'a.yaml'], runner(rows(3, 'abc')));
    assert.equal(fs.readFileSync(path.join(dir, DUMP_FILE), 'utf8'), '-- dump');
    verify(dir, ['-f', 'a.yaml'], runner(rows(3, 'abc')));
});

test('a moved database that lost a person fails and names the difference', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'db-move-'));
    snapshot(dir, [], runner(rows(3, 'abc')));
    assert.throws(() => verify(dir, [], runner(rows(2, 'def'))), /person_per: 3 before the move, 2 after[\s\S]*people_hash/);
});

test('an empty database is refused as a fingerprint source', () => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'db-move-'));
    assert.throws(() => snapshot(dir, [], runner(rows(0, 'NULL'))), /no people to move/);
});

test('compareFingerprints lists only the keys that differ', () => {
    assert.deepEqual(compareFingerprints({ a: '1', b: '2' }, { a: '1', b: '3' }), ['b: 2 before the move, 3 after']);
});

test('each tier journey moves its upgraded database to the supported engine before the next snapshot', () => {
    const workflow = fs.readFileSync(path.join(__dirname, '../../.github/workflows/test-full-only.yml'), 'utf8');
    for (const [job, image, next] of [['tier-journey-mysql', 'mysql:8.4', 'tier-journey-mariadb'], ['tier-journey-mariadb', 'mariadb:10.11', 'smoke-mariadb-12']]) {
        const body = workflow.split(`\n  ${job}:`)[1].split(`\n  ${next}:`)[0];
        const move = body.split('Stop 2b')[1];
        assert.ok(move, `${job} has a Stop 2b`);
        assert.ok(body.indexOf('db-move-check.js snapshot') < body.indexOf(`_IMAGE: ${image}`), `${job} dumps before starting ${image}`);
        assert.ok(body.indexOf(`_IMAGE: ${image}`) < body.indexOf('db-move-check.js verify'), `${job} verifies after the move`);
        assert.match(body, /EXPECT_DB_WARNING=false\n\s+CYPRESS_UPGRADE_EXPECT_DB_BLOCK=false/);
    }
});
