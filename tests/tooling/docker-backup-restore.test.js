const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const skip = process.platform === 'win32' && 'the restore scripts need a POSIX shell';
const production = path.join(__dirname, '..', '..', 'docker', 'production');

const fakeDocker = `#!/usr/bin/env node
const fs = require('fs');
const args = process.argv.slice(2);
const joined = args.join(' ');
const env = process.env;
const stdin = () => { try { return fs.readFileSync(0); } catch { return Buffer.alloc(0); } };
let input = Buffer.alloc(0);
if (/ (exec|run) /.test(' ' + joined + ' ') && (/ mariadb (?!.* -e )/.test(joined + ' ') || joined.includes('xzf'))) {
    input = stdin();
}
fs.appendFileSync(env.FAKE_LOG, JSON.stringify({ args: joined, input: input.length }) + '\\n');
if (args[1] === 'ps') {
    process.stdout.write(env.FAKE_RUNNING);
} else if (joined.includes('mariadb-dump') && env.FAKE_DUMP_FAIL === '1') {
    process.exit(1);
} else if (joined.includes('sCanadianReceiptArchivePath')) {
    process.stdout.write((env.FAKE_RECEIPT_PATH || '') + '\\n');
} else if (joined.includes('mariadb-dump')) {
    process.stdout.write('CREATE TABLE version_ver (ver_ID int);\\n-- Dump completed on 2026-12-15 10:00:00\\n');
} else if (joined.includes(' mariadb ') && joined.includes('version_ver')) {
    process.stdout.write(env.FAKE_SCHEMA + '\\n');
} else if (joined.includes(' mariadb ') && !joined.includes(' -e ') && env.FAKE_IMPORT_FAIL === '1') {
    process.exit(1);
} else if (joined.includes('mountinfo')) {
    process.exit(env.FAKE_MOUNTED === '1' ? 0 : 1);
} else if (joined.includes('czf')) {
    process.stdout.write(fs.readFileSync(env.FAKE_TARBALL));
} else if (joined.includes(' php -r ')) {
    process.stdout.write(env.FAKE_IMAGE);
} else if (joined.includes('test -f')) {
    process.exit(env.FAKE_IMAGE_EXISTS === '1' ? 0 : 1);
} else if (args[1] === 'cp') {
    if (env.FAKE_CP_FAIL === '1') {
        process.exit(1);
    }
    fs.writeFileSync(args[args.length - 1], 'church image\\n');
}
`;

function tarball(directory, name, files) {
    const source = fs.mkdtempSync(path.join(directory, 'content-'));
    for (const [file, content] of Object.entries(files)) {
        fs.mkdirSync(path.dirname(path.join(source, file)), { recursive: true });
        fs.writeFileSync(path.join(source, file), content);
    }
    const target = path.join(directory, name);
    assert.equal(spawnSync('tar', ['-czf', target, '-C', source, '.']).status, 0);
    return target;
}

function fixture(t, env = {}) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-restore-'));
    t.after(() => fs.rmSync(root, { recursive: true, force: true }));
    const stack = path.join(root, 'stack');
    const bin = path.join(root, 'bin');
    fs.mkdirSync(stack);
    fs.mkdirSync(bin);
    for (const script of ['backup.sh', 'restore.sh', 'compose.yaml']) {
        fs.copyFileSync(path.join(production, script), path.join(stack, script));
    }
    fs.writeFileSync(
        path.join(stack, '.env'),
        'CHURCHCRM_DB_NAME=churchcrm\nCHURCHCRM_DB_USER=churchcrm\nCHURCHCRM_DB_PASSWORD=app\nCHURCHCRM_DB_ROOT_PASSWORD=root\n',
    );
    fs.writeFileSync(path.join(bin, 'docker'), fakeDocker, { mode: 0o755 });
    const log = path.join(root, 'docker.log');
    const live = tarball(root, 'live.tar.gz', { 'photo.jpg': 'live photo' });
    const run = (script, ...args) => {
        const result = spawnSync('sh', [script, ...args], {
            cwd: stack,
            encoding: 'utf8',
            env: {
                ...process.env,
                PATH: `${bin}:${process.env.PATH}`,
                FAKE_LOG: log,
                FAKE_RUNNING: 'db\nweb\n',
                FAKE_SCHEMA: '7.9.0',
                FAKE_IMAGE: '7.9.0',
                FAKE_MOUNTED: '1',
                FAKE_TARBALL: live,
                ...env,
            },
        });
        const calls = fs.existsSync(log)
            ? fs.readFileSync(log, 'utf8').trim().split('\n').map((line) => JSON.parse(line))
            : [];
        fs.rmSync(log, { force: true });
        return { ...result, calls };
    };
    const backup = (files = {}) => {
        const folder = fs.mkdtempSync(path.join(root, 'backup-'));
        fs.writeFileSync(
            path.join(folder, 'database.sql'),
            'CREATE TABLE version_ver (ver_ID int);\n-- Dump completed on 2026-12-01 09:00:00\n',
        );
        for (const name of ['person-photos.tar.gz', 'family-photos.tar.gz', 'tax-signatures.tar.gz']) {
            fs.copyFileSync(tarball(root, name, { 'photo.jpg': 'backed-up photo' }), path.join(folder, name));
        }
        fs.copyFileSync(
            tarball(root, 'receipts.tar.gz', { '2026/R-1-0123456789abcdef.pdf': '%PDF' }),
            path.join(folder, 'receipts.tar.gz'),
        );
        for (const [name, content] of Object.entries(files)) {
            fs.writeFileSync(path.join(folder, name), content);
        }
        return folder;
    };
    return { stack, run, backup };
}

const index = (calls, pattern) => calls.findIndex((call) => pattern.test(call.args));
const replacedLive = (calls) =>
    calls.some((call) => /stop web|DROP DATABASE `churchcrm`;|xzf/.test(call.args));

test('a damaged archive stops the restore before Docker is touched', { skip }, (t) => {
    const { run, backup } = fixture(t);
    const result = run('restore.sh', backup({ 'family-photos.tar.gz': 'not a gzip stream' }));
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /family-photos\.tar\.gz is damaged\. Nothing was changed\./);
    assert.equal(replacedLive(result.calls), false);
});

test('a checksum mismatch stops the restore before Docker is touched', { skip }, (t) => {
    const { run, backup } = fixture(t);
    const folder = backup();
    fs.writeFileSync(path.join(folder, 'SHA256SUMS'), `${'0'.repeat(64)}  database.sql\n`);
    const result = run('restore.sh', folder);
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /does not match SHA256SUMS/);
    assert.equal(replacedLive(result.calls), false);
});

test('a truncated dump stops the restore', { skip }, (t) => {
    const { run, backup } = fixture(t);
    const result = run('restore.sh', backup({ 'database.sql': 'CREATE TABLE person_per (\n' }));
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /incomplete/);
    assert.equal(replacedLive(result.calls), false);
});

test('a dump that names a database is refused', { skip }, (t) => {
    const { run, backup } = fixture(t);
    const dump = 'CREATE DATABASE `churchcrm`;\nUSE `churchcrm`;\n-- Dump completed on 2026-12-01\n';
    const result = run('restore.sh', backup({ 'database.sql': dump }));
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /names a database of its own/);
    assert.equal(replacedLive(result.calls), false);
});

test('a dump that does not load leaves the live database alone and drops the scratch copy', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_IMPORT_FAIL: '1' });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /does not load\. Nothing was changed\./);
    assert.equal(replacedLive(result.calls), false);
    assert.notEqual(index(result.calls, /DROP DATABASE IF EXISTS `churchcrm_restore_check`$/), -1);
});

test('a backup from another version is refused so the restore never re-migrates it', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_SCHEMA: '7.8.0', FAKE_IMAGE: '7.9.0' });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /churchcrm\/crm:7\.8\.0-php8-apache/);
    assert.equal(replacedLive(result.calls), false);
    assert.equal(index(result.calls, /mariadb-dump/), -1);
});

test('receipts in the backup need the data volume before anything is replaced', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_MOUNTED: '0' });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /churchcrm-data volume/);
    assert.equal(replacedLive(result.calls), false);
});

test('a verified backup saves the live data, then replaces it and only adds receipts', { skip }, (t) => {
    const { stack, run, backup } = fixture(t);
    const result = run('restore.sh', backup());
    assert.equal(result.status, 0, result.stderr);
    const { calls } = result;
    const trialLoad = index(calls, /mariadb .*churchcrm_restore_check$/);
    const safetyDump = index(calls, /mariadb-dump/);
    const stop = index(calls, /compose stop web$/);
    assert.equal(calls.filter((call) => /compose stop web$/.test(call.args)).length, 1);
    const liveLoad = index(calls, /mariadb --defaults-extra-file=\S+ churchcrm$/);
    assert.ok(calls[trialLoad].input > 0);
    assert.ok(trialLoad < stop && stop < safetyDump && safetyDump < liveLoad);
    assert.ok(index(calls, /DROP DATABASE `churchcrm`; CREATE DATABASE `churchcrm`/) > stop);
    const photos = calls.filter((call) => call.args.includes('find . -mindepth 1'));
    assert.equal(photos.length, 3);
    assert.ok(photos.every((call) => call.input > 0 && call.args.includes('--exclude=./.htaccess')));
    const receipts = calls.filter((call) => call.args.includes('/var/lib/churchcrm/receipts --skip-old-files'));
    assert.equal(receipts.length, 1);
    assert.doesNotMatch(receipts[0].args.split(" -c ")[1], /find|rm /);
    assert.match(calls.at(-1).args, /^compose exec -T -u mysql db rm -f/);
    assert.equal(index(calls, /compose cp \S+ db:|exec -u root/), -1, 'nothing needs a capability the db service drops');
    assert.ok(index(calls, /^compose up -d$/) > liveLoad);

    const safety = path.join(stack, 'backups', fs.readdirSync(path.join(stack, 'backups'))[0]);
    assert.match(path.basename(safety), /^pre-restore-/);
    for (const file of ['database.sql', 'person-photos.tar.gz', 'family-photos.tar.gz', 'tax-signatures.tar.gz', 'receipts.tar.gz']) {
        assert.ok(fs.statSync(path.join(safety, file)).size > 0, file);
    }
    const again = run('restore.sh', safety);
    assert.equal(again.status, 0, `the safety copy is itself a restorable backup: ${again.stderr}`);
});

test('backup writes checksums restore accepts and refuses to overwrite a folder', { skip }, (t) => {
    const { stack, run } = fixture(t, { FAKE_RUNNING: 'db\n' });
    const result = run('backup.sh', 'nightly');
    assert.equal(result.status, 0, result.stderr);
    assert.ok(result.calls.some((call) => /^compose run --rm --no-deps -T --entrypoint sh web /.test(call.args)));
    const sums = fs.readFileSync(path.join(stack, 'nightly', 'SHA256SUMS'), 'utf8');
    assert.deepEqual(
        sums.trim().split('\n').map((line) => line.split(/\s+/)[1]),
        ['database.sql', 'person-photos.tar.gz', 'family-photos.tar.gz', 'tax-signatures.tar.gz', 'receipts.tar.gz'],
    );
    assert.equal((fs.statSync(path.join(stack, 'nightly', 'database.sql')).mode & 0o077), 0);
    assert.notEqual(run('backup.sh', 'nightly').status, 0);
});

test('backup warns when issued receipts are not on a volume', { skip }, (t) => {
    const { run } = fixture(t, { FAKE_MOUNTED: '0' });
    const result = run('backup.sh', 'nightly');
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stderr, /receipt archive is not on a volume/);
});

test('a failed safety backup restarts the web service and changes nothing', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_DUMP_FAIL: '1' });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /could not be saved\. Nothing was changed\./);
    assert.equal(result.calls.some((call) => /DROP DATABASE `churchcrm`;|xzf/.test(call.args)), false);
    assert.ok(index(result.calls, /compose stop web$/) < index(result.calls, /compose start web$/));
});

test('backup refuses a receipt folder it does not cover', { skip }, (t) => {
    const { run } = fixture(t, { FAKE_RECEIPT_PATH: '/srv/other-receipts' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /\/srv\/other-receipts, which this backup does not cover/);
    assert.equal(index(result.calls, /mariadb-dump/), -1);
});

test('backup accepts the volume receipt folder with a trailing slash', { skip }, (t) => {
    const { run } = fixture(t, { FAKE_RECEIPT_PATH: '/var/lib/churchcrm/receipts/' });
    assert.equal(run('backup.sh', 'nightly').status, 0);
});

test('backup copies a church image that exists and lists it in the checksums', { skip }, (t) => {
    const { stack, run } = fixture(t, { FAKE_IMAGE_EXISTS: '1' });
    const result = run('backup.sh', 'nightly');
    assert.equal(result.status, 0, result.stderr);
    const sums = fs.readFileSync(path.join(stack, 'nightly', 'SHA256SUMS'), 'utf8');
    assert.ok(sums.includes('church-images/church-logo.png'));
    assert.ok(sums.includes('church-images/church-letterhead.png'));
    assert.ok(fs.existsSync(path.join(stack, 'nightly', 'church-images', 'church-logo.png')));
});

test('backup fails when an existing church image cannot be copied out', { skip }, (t) => {
    const { run } = fixture(t, { FAKE_IMAGE_EXISTS: '1', FAKE_CP_FAIL: '1' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /could not be copied out, so the backup would be incomplete/);
});
