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
if (/ (exec|run) /.test(' ' + joined + ' ') && (/ mariadb (?!.* -e )/.test(joined + ' ') || joined.includes('xzf') || joined.includes('cat > "/var/lib') || joined.includes('cat > /tmp/churchcrm-'))) {
    input = stdin();
    if (env.FAKE_CNF_DIR && joined.includes('cat > /tmp/churchcrm-')) {
        const match = joined.match(/(\\/tmp\\/churchcrm-[^'"\\s]+)/);
        if (match) fs.writeFileSync(require('path').join(env.FAKE_CNF_DIR, require('path').basename(match[1])), input);
    }
}
fs.appendFileSync(env.FAKE_LOG, JSON.stringify({ args: joined, input: input.length }) + '\\n');
if (env.FAKE_LOAD_STATUS && joined.includes('CREATE DATABASE \`churchcrm\`')) {
    fs.chmodSync(env.FAKE_LOAD_STATUS, 0o400);
}
if (env.FAKE_BLOCK_STATUS_WRITE && args.includes('--defaults-extra-file=/tmp/churchcrm-restore.cnf') && args.at(-1) === 'churchcrm') {
    fs.rmSync(env.FAKE_BLOCK_STATUS_WRITE, { force: true });
    fs.mkdirSync(env.FAKE_BLOCK_STATUS_WRITE);
}
const setting = (live, backup) => (joined.includes('_restore_check') ? env[backup] : env[live]) || '';
if (joined === 'compose ps --all --quiet web') {
    process.stdout.write('web-container\\n');
} else if (joined === 'compose ps --all --quiet scheduler') {
    process.stdout.write('scheduler-container\\n');
} else if (joined === 'compose config --services') {
    process.stdout.write('db\\nweb\\n' + (env.FAKE_RUNNING.includes('scheduler') ? 'scheduler\\n' : ''));
} else if (args[0] === 'inspect' && args.at(-1) === 'scheduler-container') {
    process.stdout.write(env.FAKE_SCHEDULER_IMAGE_ID || 'sha256:checked\\n');
} else if (args[1] === 'ps') {
    if (env.FAKE_PS_FAIL === '1') process.exit(1);
    const lastWebChange = fs.readFileSync(env.FAKE_LOG, 'utf8').trim().split('\\n')
        .map(line => JSON.parse(line).args).filter(call => /^compose (stop|start) web$/.test(call)).pop();
    process.stdout.write(lastWebChange === 'compose stop web' ? 'db\\n' : env.FAKE_RUNNING);
} else if (joined === 'compose stop web' && env.FAKE_STOP_TERM === '1') {
    process.kill(process.ppid, 'SIGTERM');
} else if (joined === 'compose stop web' && env.FAKE_STOP_HUP === '1') {
    process.kill(process.ppid, 'SIGHUP');
} else if (joined.includes("SHOW GLOBAL STATUS LIKE 'Uptime'")) {
    const calls = fs.readFileSync(env.FAKE_LOG, 'utf8').split('\\n').filter(line => line.includes('Uptime')).length;
    if (calls > 1 && env.FAKE_UPTIME_AFTER === 'down') process.exit(1);
    process.stdout.write('Uptime\\t' + (calls > 1 ? env.FAKE_UPTIME_AFTER || '200' : '100') + '\\n');
} else if (joined.includes('SHOW TABLES LIKE')) {
    if (env.FAKE_DB_PRESENT === '0') process.exit(1);
    process.stdout.write(env.FAKE_PENDING_RESTORE === '1' ? 'crmrb__state\\n' : '');
} else if (joined.includes('mariadb-dump') && (env.FAKE_DUMP_FAIL === '1' || env.FAKE_DB_PRESENT === '0')) {
    process.exit(1);
} else if (joined.includes("table_name = 'config_cfg'")) {
    process.stdout.write((env.FAKE_LIVE_SCHEMA ?? '1') + '\\n');
} else if (joined.includes('SCHEMATA')) {
    process.stdout.write((env.FAKE_DB_PRESENT ?? '1') + '\\n');
} else if (joined.includes('config_cfg') && !joined.includes('_restore_check') && env.FAKE_SETTING_FAIL === '1') {
    process.exit(1);
} else if (joined.includes('sMemberPortalTheme')) {
    process.stdout.write((env.FAKE_THEME || '') + '\\n');
} else if (/ test web -d /.test(joined)) {
    process.exit(env.FAKE_THEME_PRESENT === '0' ? 1 : 0);
} else if (args[0] === 'cp') {
    if (env.FAKE_CP_ERROR) {
        process.stderr.write(env.FAKE_CP_ERROR + '\\n');
        process.exit(1);
    }
    // docker cp streams an uncompressed tar, which GNU tar needs on stdin.
    process.stdout.write(require('node:zlib').gunzipSync(fs.readFileSync(env.FAKE_THEMES_TAR)));
} else if (joined.includes('sCanadianReceiptArchivePath') || joined.includes('sTaxSignatureStoragePath')) {
    if (!joined.includes('_restore_check') && env.FAKE_LIVE_SCHEMA === '0') process.exit(1);
    const receipt = joined.includes('sCanadianReceiptArchivePath');
    process.stdout.write(setting(receipt ? 'FAKE_RECEIPT_PATH' : 'FAKE_SIGNATURE_PATH', receipt ? 'FAKE_BACKUP_RECEIPT_PATH' : 'FAKE_BACKUP_SIGNATURE_PATH') + '\\n');
} else if (joined.includes('information_schema')) {
    process.stdout.write(((joined.includes('_restore_check') ? env.FAKE_REGISTER : env.FAKE_LIVE_REGISTER) ?? '1') + '\\n');
} else if (joined.includes('SELECT live.cdr_Year')) {
    if (env.FAKE_REGISTER_COMPARE_FAIL === '1') process.exit(1);
    const { DatabaseSync } = require('node:sqlite');
    const db = new DatabaseSync(':memory:');
    for (const [schema, present, rows] of [
        ['churchcrm', env.FAKE_LIVE_REGISTER, env.FAKE_LIVE_RECEIPTS],
        ['churchcrm_restore_check', env.FAKE_REGISTER, env.FAKE_BACKUP_RECEIPTS],
    ]) {
        if (present === '0') continue;
        db.exec('ATTACH DATABASE \":memory:\" AS ' + schema);
        db.exec('CREATE TABLE ' + schema + '.canadian_receipt_cdr (cdr_Year INT, cdr_Serial TEXT, cdr_State TEXT, cdr_PdfRef TEXT)');
        const insert = db.prepare('INSERT INTO ' + schema + '.canadian_receipt_cdr VALUES (?, ?, ?, ?)');
        for (const row of JSON.parse(rows || '[]')) insert.run(...row);
    }
    for (const row of db.prepare(args[args.indexOf('-e') + 1]).all()) {
        process.stdout.write(Object.values(row).join('\\t') + '\\n');
    }
    db.close();
} else if (joined.includes('cdr_PdfRef')) {
    process.stdout.write(env.FAKE_REGISTERED || '');
} else if (joined.includes('find . -type f')) {
    process.stdout.write(env.FAKE_ARCHIVED || '');
} else if (joined.includes('mariadb-dump')) {
    const journal = env.FAKE_DUMP_JOURNAL === '1' ? 'CREATE TABLE \`crmrb__state\` (id int);\\n' : '';
    process.stdout.write('CREATE TABLE version_ver (ver_ID int);\\n' + journal + '-- Dump completed on 2026-12-15 10:00:00\\n');
} else if (joined.includes(' mariadb ') && joined.includes('version_ver')) {
    process.stdout.write(env.FAKE_SCHEMA + '\\n');
} else if (joined.includes(' mariadb ') && !joined.includes(' -e ')
    && (env.FAKE_IMPORT_FAIL === '1' || (env.FAKE_LIVE_IMPORT_FAIL === '1' && !joined.includes('_restore_check')))) {
    if (env.FAKE_IMPORT_ERROR) process.stderr.write(env.FAKE_IMPORT_ERROR + '\\n');
    if (env.FAKE_WORK_DIR) {
        // Look at the work folder while the load is still running, as a kill would leave it.
        Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 500);
        const path = require('path');
        const files = fs.readdirSync(env.FAKE_WORK_DIR)
            .map(name => [name, fs.readFileSync(path.join(env.FAKE_WORK_DIR, name), 'utf8')]);
        fs.writeFileSync(env.FAKE_SNAPSHOT, JSON.stringify(files));
    }
    process.exit(1);
} else if (joined.includes('xzf') && env.FAKE_REPLACE_FAIL === '1') {
    process.exit(1);
} else if (joined.includes('mountinfo')) {
    process.exit(env.FAKE_MOUNTED === '1' ? 0 : 1);
} else if (joined.includes('czf')) {
    process.stdout.write(fs.readFileSync(env.FAKE_TARBALL));
} else if (joined.includes('composer.json')) {
    process.stdout.write(env.FAKE_IMAGE);
} else if (args[0] === 'inspect' && args.at(-1) === 'web-container') {
    process.stdout.write(env.FAKE_PULLED_IMAGE_ID || 'sha256:checked\\n');
} else if (args[0] === 'inspect' && args.at(-1).startsWith('churchcrm-restore-')) {
    process.stdout.write('sha256:checked\\n');
} else if (joined.includes('Include/Config.php')) {
    process.exit(env.FAKE_CONFIG === '0' ? 1 : 0);
} else if (joined.includes('test -f')) {
    if (joined.endsWith(env.FAKE_PROBE_FAIL || '/never-match')) process.exit(1);
    process.stdout.write(env.FAKE_IMAGE_EXISTS === '1' ? 'present\\n' : 'absent\\n');
} else if (/(exec -T web|--entrypoint) cat (web )?\\/\\S+\\.png$/.test(joined)) {
    if (env.FAKE_COPY_FAIL === '1') {
        process.exit(1);
    }
    process.stdout.write('church image\\n');
} else if (joined.includes('session/begin')) {
    process.stdout.write(env.FAKE_SIGN_IN ?? '200');
} else if (joined.includes(' curl ')) {
    process.stdout.write(env.FAKE_ROOT ?? '302 http://127.0.0.1:8080/session/begin');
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

// The scripts and the fake docker see only the variables they need, so an
// editor, npm, git hook, or Node test-runner environment cannot change a run.
function inheritedEnv() {
    const keep = ['HOME', 'LANG', 'LC_ALL', 'TMPDIR', 'TZ'];
    return Object.fromEntries(keep.filter((name) => name in process.env).map((name) => [name, process.env[name]]));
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
    const shippedThemes = tarball(root, 'themes-in-web.tar.gz', { 'default/theme.json': '{}' });
    const run = (script, ...args) => {
        const result = spawnSync('sh', [script, ...args], {
            cwd: stack,
            encoding: 'utf8',
            env: {
                ...inheritedEnv(),
                PATH: [env.PATH_PREFIX, bin, process.env.PATH].filter(Boolean).join(':'),
                FAKE_LOG: log,
                FAKE_RUNNING: 'db\nweb\n',
                FAKE_SCHEMA: '7.9.0',
                FAKE_IMAGE: '7.9.0',
                FAKE_MOUNTED: '1',
                FAKE_TARBALL: live,
                FAKE_THEMES_TAR: shippedThemes,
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
        for (const name of ['person-photos.tar.gz', 'family-photos.tar.gz', 'tax-signatures.tar.gz', 'themes.tar.gz', 'community-plugins.tar.gz']) {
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
    const themesInWeb = (entries) => {
        const source = fs.mkdtempSync(path.join(root, 'themes-'));
        fs.mkdirSync(path.join(source, 'default'));
        for (const [theme, kind] of Object.entries(entries)) {
            if (kind === 'link') fs.symlinkSync('/var/lib/churchcrm/themes/' + theme, path.join(source, theme));
            else fs.mkdirSync(path.join(source, theme));
        }
        const target = path.join(root, 'themes-in-web-custom.tar.gz');
        assert.equal(spawnSync('tar', ['-czf', target, '-C', source, '.']).status, 0);
        return target;
    };
    return { stack, run, backup, themesInWeb };
}

function writeSums(folder) {
    const files = ['database.sql', 'church-images/church-logo.png', ...fs.readdirSync(folder).filter((file) => file.endsWith('.tar.gz'))]
        .filter((file) => fs.existsSync(path.join(folder, file)));
    const sums = spawnSync('sh', ['-c', 'sha256sum "$@" 2>/dev/null || shasum -a 256 "$@"', 'sums', ...files], { cwd: folder, encoding: 'utf8' });
    fs.writeFileSync(path.join(folder, 'SHA256SUMS'), sums.stdout);
}

const index = (calls, pattern) => calls.findIndex((call) => pattern.test(call.args));
const replacedLive = (calls) =>
    calls.some((call) => /stop web|DROP DATABASE(?: IF EXISTS)? `churchcrm`;|xzf/.test(call.args));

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

test('a dump made during an unfinished in-app restore is refused', { skip }, (t) => {
    const { run, backup } = fixture(t);
    const dump = 'CREATE TABLE `crmrb__state` (id int);\nCREATE TABLE version_ver (ver_ID int);\n-- Dump completed on 2026-12-01\n';
    const result = run('restore.sh', backup({ 'database.sql': dump }));
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /made while a restore in ChurchCRM was unfinished/);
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

test('a database server that stopped during the trial load is not reported as a bad backup', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_IMPORT_FAIL: '1', FAKE_UPTIME_AFTER: 'down' });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /database server stopped.*backup may be fine/);
    assert.doesNotMatch(result.stderr, /does not load/);
    assert.equal(replacedLive(result.calls), false);
});

test('a database server that restarted during the trial load is not reported as a bad backup', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_IMPORT_FAIL: '1', FAKE_UPTIME_AFTER: '5' });
    const result = run('restore.sh', backup());
    assert.match(result.stderr, /database server stopped/);
});

test('a full database disk is reported as a disk problem', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_IMPORT_FAIL: '1', FAKE_IMPORT_ERROR: "ERROR 1114 (HY000) at line 40: The table 'x' is full" });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /ran out of space.*second copy/);
    assert.equal(replacedLive(result.calls), false);
});

test('a failed load shows the first error without the statement and never prints it', { skip }, (t) => {
    const { run, backup } = fixture(t, {
        FAKE_IMPORT_FAIL: '1',
        FAKE_IMPORT_ERROR: "ERROR 1064 (42000) at line 9: You have an error in your SQL syntax near 'INSRT INTO person_per VALUES (1,Jane)'\nINSERT INTO person_per VALUES (2,'Secret')",
    });
    const result = run('restore.sh', backup());
    assert.match(result.stderr, /does not load\. ERROR 1064/);
    assert.doesNotMatch(result.stderr, /Jane|Secret/);
    assert.ok(result.calls.some((call) => /mariadb .*--skip-print-query-on-error/.test(call.args)));
});

const duplicate = "ERROR 1062 (23000) at line 9: Duplicate entry 'synthetic@example.test' for key 'email'";
const safeDuplicate = /ERROR 1062 \(23000\) at line 9\. A record has a duplicate unique key\./;

test('a value-bearing error keeps its code, line and guidance only', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_IMPORT_FAIL: '1', FAKE_IMPORT_ERROR: duplicate });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, safeDuplicate);
    assert.doesNotMatch(result.stdout + result.stderr, /synthetic/);
});

test('a failed live load never prints the value', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_LIVE_IMPORT_FAIL: '1', FAKE_IMPORT_ERROR: duplicate });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, safeDuplicate);
    assert.match(result.stderr, /stopped part-way/);
    assert.doesNotMatch(result.stdout + result.stderr, /synthetic/);
});

function knownWorkDir(t) {
    const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'restore-work-'));
    t.after(() => fs.rmSync(temp, { recursive: true, force: true }));
    const work = path.join(temp, 'work');
    fs.writeFileSync(
        path.join(temp, 'mktemp'),
        `#!/bin/sh\nif [ "\${1-}" = -d ]; then\n    mkdir "${work}" && echo "${work}"\nelse\n    command -p mktemp "$@"\nfi\n`,
        { mode: 0o755 },
    );
    return { temp, work };
}

test('a read-only trial status cannot mask a failed live load', { skip }, (t) => {
    const { temp, work } = knownWorkDir(t);
    const { stack, run, backup } = fixture(t, {
        PATH_PREFIX: temp, FAKE_LOAD_STATUS: path.join(work, 'load.status'),
        FAKE_LIVE_IMPORT_FAIL: '1', FAKE_IMPORT_ERROR: duplicate,
    });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, safeDuplicate);
    assert.match(result.stderr, /stopped part-way/);
    assert.doesNotMatch(result.stdout + result.stderr, /Restored|synthetic/);
    assert.equal(index(result.calls, /xzf|^compose start web/), -1);
    assert.ok(fs.existsSync(path.join(stack, '.restore.unfinished')));
});

test('a live load without a writable status fails even when the client succeeds', { skip }, (t) => {
    const { temp, work } = knownWorkDir(t);
    const { stack, run, backup } = fixture(t, {
        PATH_PREFIX: temp, FAKE_BLOCK_STATUS_WRITE: path.join(work, 'load.status'),
    });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /database did not load.*\n.*stopped part-way/);
    assert.doesNotMatch(result.stdout, /Restored/);
    assert.equal(index(result.calls, /xzf|^compose start web/), -1);
    assert.ok(fs.existsSync(path.join(stack, '.restore.unfinished')));
});

test('no file holds the value while a load is still running', { skip }, (t) => {
    const { temp, work } = knownWorkDir(t);
    const snapshot = path.join(temp, 'snapshot.json');
    const { run, backup } = fixture(t, {
        FAKE_IMPORT_FAIL: '1', FAKE_IMPORT_ERROR: duplicate, FAKE_WORK_DIR: work, FAKE_SNAPSHOT: snapshot,
        PATH_PREFIX: temp,
    });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    const files = fs.readFileSync(snapshot, 'utf8');
    assert.match(files, /load\.err/);
    assert.doesNotMatch(files, /synthetic/);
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

test('a web image pulled during restore is never started', { skip }, (t) => {
    const { stack, run, backup } = fixture(t, { FAKE_PULLED_IMAGE_ID: 'sha256:newer\n' });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /web image changed during the restore/);
    assert.match(result.stderr, /web service is stopped/);
    assert.equal(index(result.calls, /^compose start web|^compose start --wait|^compose up -d --wait$| curl /), -1);
    assert.equal(fs.existsSync(path.join(stack, '.restore.lock')), false);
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
    const liveLoad = index(calls, /mariadb --defaults-extra-file=\S+ --skip-print-query-on-error churchcrm$/);
    assert.ok(calls[trialLoad].input > 0);
    assert.ok(trialLoad < stop && stop < safetyDump && safetyDump < liveLoad);
    assert.ok(index(calls, /DROP DATABASE IF EXISTS `churchcrm`; CREATE DATABASE `churchcrm`/) > stop);
    assert.ok(calls.some((call) => call.args.includes("cfg_name = 'sCanadianReceiptArchivePath'") && !call.args.includes('_restore_check')));
    const photos = calls.filter((call) => call.args.includes('find . -mindepth 1'));
    assert.equal(photos.length, 5);
    assert.ok(photos.every((call) => call.input > 0 && call.args.includes('--exclude=./.htaccess')));
    assert.ok(photos.every((call) => call.args.startsWith('compose run --rm --no-deps -T --entrypoint sh web ')));
    for (const folder of ['/var/lib/churchcrm/themes', '/var/www/html/plugins/community']) {
        assert.ok(photos.some((call) => call.args.endsWith(` replace ${folder}`)), folder);
    }
    const receipts = calls.filter((call) => call.args.includes('/var/lib/churchcrm/receipts --skip-old-files'));
    assert.equal(receipts.length, 1);
    assert.doesNotMatch(receipts[0].args.split(" -c ")[1], /find|rm /);
    assert.match(calls.at(-1).args, /^compose exec -T -u mysql db rm -f/);
    assert.equal(index(calls, /compose cp \S+ db:|exec -u root/), -1, 'nothing needs a capability the db service drops');
    const start = index(calls, /^compose start --wait web$/);
    const create = index(calls, /^compose up --no-start --no-deps web$/);
    const inspect = index(calls, /^inspect .* web-container$/);
    assert.ok(liveLoad < create && create < inspect && inspect < start);
    assert.ok(index(calls, /session\/begin/) > start);
    assert.ok(index(calls, /--entrypoint php web -r .*composer\.json/) < stop, 'the version check reads the image Compose starts');
    assert.equal(index(calls, /exec -T web php/), -1);
    assert.equal(fs.existsSync(path.join(stack, '.restore.lock')), false);

    const safety = path.join(stack, 'backups', fs.readdirSync(path.join(stack, 'backups'))[0]);
    assert.match(path.basename(safety), /^pre-restore-/);
    for (const file of ['database.sql', 'person-photos.tar.gz', 'family-photos.tar.gz', 'tax-signatures.tar.gz', 'receipts.tar.gz', 'themes.tar.gz', 'community-plugins.tar.gz']) {
        assert.ok(fs.statSync(path.join(safety, file)).size > 0, file);
    }
    assert.equal(fs.existsSync(path.join(safety, 'BACKUP-INCOMPLETE')), false);
    const again = run('restore.sh', safety);
    assert.equal(again.status, 0, `the safety copy is itself a restorable backup: ${again.stderr}`);
});

test('backup stops web before the dump and restarts it after every file read', { skip }, (t) => {
    const { stack, run } = fixture(t, { FAKE_IMAGE_EXISTS: '1' });
    const result = run('backup.sh', 'nightly');
    assert.equal(result.status, 0, result.stderr);
    const stop = index(result.calls, /^compose stop web$/);
    const start = index(result.calls, /^compose start web$/);
    assert.ok(stop >= 0 && stop < index(result.calls, /mariadb-dump/));
    const reads = result.calls.filter((call) => /czf|probe|--entrypoint cat/.test(call.args));
    assert.equal(reads.length, 10);
    assert.ok(reads.every((call) => result.calls.indexOf(call) > stop && result.calls.indexOf(call) < start));
    assert.equal(fs.existsSync(path.join(stack, '.restore.lock')), false);
});

test('backup restarts web when interrupted while stopping it', { skip }, (t) => {
    const { stack, run } = fixture(t, { FAKE_STOP_TERM: '1' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.ok(index(result.calls, /^compose start web$/) > index(result.calls, /^compose stop web$/));
    assert.equal(index(result.calls, /mariadb-dump/), -1);
    assert.ok(fs.existsSync(path.join(stack, 'nightly', 'BACKUP-INCOMPLETE')));
    assert.equal(fs.existsSync(path.join(stack, '.restore.lock')), false);
});

test('backup restarts web when a hangup interrupts the stop', { skip }, (t) => {
    const { stack, run } = fixture(t, { FAKE_STOP_HUP: '1' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.ok(index(result.calls, /^compose start web$/) > index(result.calls, /^compose stop web$/));
    assert.equal(index(result.calls, /mariadb-dump/), -1);
    assert.ok(fs.existsSync(path.join(stack, 'nightly', 'BACKUP-INCOMPLETE')));
    assert.equal(fs.existsSync(path.join(stack, '.restore.lock')), false);
});

test('backup refuses an active restore lock before touching Docker or creating a folder', { skip }, (t) => {
    const { stack, run } = fixture(t);
    fs.mkdirSync(path.join(stack, '.restore.lock'));
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /backup or restore is running/);
    assert.equal(result.calls.length, 0);
    assert.equal(fs.existsSync(path.join(stack, 'nightly')), false);
    assert.ok(fs.existsSync(path.join(stack, '.restore.lock')));
});

for (const file of ['church-logo.png', 'church-letterhead.png']) {
    test(`backup fails when the ${file} probe fails`, { skip }, (t) => {
        const { stack, run } = fixture(t, { FAKE_PROBE_FAIL: file });
        const result = run('backup.sh', 'nightly');
        assert.notEqual(result.status, 0);
        assert.match(result.stderr, /could not be checked, so the backup would be incomplete/);
        assert.ok(fs.existsSync(path.join(stack, 'nightly', 'BACKUP-INCOMPLETE')));
        assert.equal(fs.existsSync(path.join(stack, 'nightly', 'SHA256SUMS')), false);
        assert.ok(index(result.calls, /^compose start web$/) > index(result.calls, / probe /));
        assert.equal(fs.existsSync(path.join(stack, '.restore.lock')), false);
    });
}

test('backup fails before stopping web or dumping if its state cannot be checked', { skip }, (t) => {
    const { run } = fixture(t, { FAKE_PS_FAIL: '1' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /Could not check whether the web service is running/);
    assert.equal(index(result.calls, /stop web|start web|mariadb-dump/), -1);
});

test('backup writes checksums restore accepts and refuses to overwrite a folder', { skip }, (t) => {
    const { stack, run } = fixture(t, { FAKE_RUNNING: 'db\n' });
    const result = run('backup.sh', 'nightly');
    assert.equal(result.status, 0, result.stderr);
    assert.ok(result.calls.some((call) => /^compose run --rm --no-deps -T --entrypoint sh web /.test(call.args)));
    const sums = fs.readFileSync(path.join(stack, 'nightly', 'SHA256SUMS'), 'utf8');
    assert.deepEqual(
        sums.trim().split('\n').map((line) => line.split(/\s+/)[1]),
        ['database.sql', 'person-photos.tar.gz', 'family-photos.tar.gz', 'tax-signatures.tar.gz', 'receipts.tar.gz', 'themes.tar.gz', 'community-plugins.tar.gz'],
    );
    assert.equal((fs.statSync(path.join(stack, 'nightly', 'database.sql')).mode & 0o077), 0);
    assert.equal(fs.existsSync(path.join(stack, 'nightly', 'BACKUP-INCOMPLETE')), false);
    for (const folder of ['/var/lib/churchcrm/themes', '/var/www/html/plugins/community']) {
        assert.ok(result.calls.some((call) => call.args.includes('czf') && call.args.endsWith(` archive ${folder}`)), folder);
    }
    assert.notEqual(run('backup.sh', 'nightly').status, 0);
});

test('backup fails safely and restarts web when the data volume is missing', { skip }, (t) => {
    const { run } = fixture(t, { FAKE_MOUNTED: '0' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /no churchcrm-data volume/);
    assert.equal(index(result.calls, /mariadb-dump/), -1);
    assert.ok(index(result.calls, /^compose stop web$/) < index(result.calls, /^compose start web$/));
});

test('a failed safety backup restarts the web service and changes nothing', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_DUMP_FAIL: '1' });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /could not be saved\. Nothing was changed\./);
    assert.equal(result.calls.some((call) => /DROP DATABASE(?: IF EXISTS)? `churchcrm`;|xzf/.test(call.args)), false);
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
    const { run } = fixture(t, { FAKE_IMAGE_EXISTS: '1', FAKE_COPY_FAIL: '1' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /could not be copied out, so the backup would be incomplete/);
});

test('a stopped web service has its church images read from the data volume', { skip }, (t) => {
    const { stack, run } = fixture(t, { FAKE_RUNNING: 'db\n', FAKE_IMAGE_EXISTS: '1' });
    const result = run('backup.sh', 'nightly');
    assert.equal(result.status, 0, result.stderr);
    assert.ok(result.calls.some((call) => /^compose run .*test -f "\$1".* probe \/var\/lib\/churchcrm\/church-logo\.png$/.test(call.args)));
    assert.ok(result.calls.some((call) => /^compose run .*--entrypoint cat web \/var\/lib\/churchcrm\/church-letterhead\.png$/.test(call.args)));
    assert.equal(index(result.calls, /^compose (start|up)/), -1, 'the web service stays stopped');
    const sums = fs.readFileSync(path.join(stack, 'nightly', 'SHA256SUMS'), 'utf8');
    assert.ok(sums.includes('church-images/church-logo.png'));
});

test('a stopped web service without the data volume fails the backup', { skip }, (t) => {
    const { stack, run } = fixture(t, { FAKE_RUNNING: 'db\n', FAKE_MOUNTED: '0' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /no churchcrm-data volume/);
    assert.ok(fs.existsSync(path.join(stack, 'nightly', 'BACKUP-INCOMPLETE')));
});

test('an unfinished in-app restore stops the backup before the dump', { skip }, (t) => {
    const { run } = fixture(t, { FAKE_PENDING_RESTORE: '1' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /restore in ChurchCRM stopped before it finished/);
    assert.equal(index(result.calls, /mariadb-dump/), -1);
    assert.ok(index(result.calls, /^compose start web$/) > index(result.calls, /^compose stop web$/));
});

test('an in-app restore that starts during the dump fails the backup', { skip }, (t) => {
    const { run } = fixture(t, { FAKE_DUMP_JOURNAL: '1' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /restore in ChurchCRM stopped before it finished/);
});

test('a failed folder lookup stops the backup before the dump', { skip }, (t) => {
    const { run } = fixture(t, { FAKE_SETTING_FAIL: '1' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /sCanadianReceiptArchivePath setting could not be read/);
    assert.equal(index(result.calls, /mariadb-dump/), -1);
});

test('backup refuses a signature folder it does not cover', { skip }, (t) => {
    const { run } = fixture(t, { FAKE_SIGNATURE_PATH: '/var/lib/churchcrm/custom-signatures' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /signature storage folder to \/var\/lib\/churchcrm\/custom-signatures/);
    assert.equal(index(result.calls, /mariadb-dump/), -1);
});

test('restore refuses a backup that did not finish', { skip }, (t) => {
    const { run, backup } = fixture(t);
    const marked = run('restore.sh', backup({ 'BACKUP-INCOMPLETE': '' }));
    assert.notEqual(marked.status, 0);
    assert.match(marked.stderr, /backup that did not finish\. Nothing was changed\./);
    const folder = backup();
    fs.mkdirSync(path.join(folder, 'church-images'));
    fs.writeFileSync(path.join(folder, 'church-images', 'church-logo.png'), 'half a logo');
    const unlisted = run('restore.sh', folder);
    assert.notEqual(unlisted.status, 0);
    assert.match(unlisted.stderr, /church images but no SHA256SUMS/);
    assert.equal(replacedLive([...marked.calls, ...unlisted.calls]), false);
});

test('restore refuses a file the checksums do not cover', { skip }, (t) => {
    const { run, backup } = fixture(t);
    const folder = backup();
    writeSums(folder);
    const listed = fs.readFileSync(path.join(folder, 'SHA256SUMS'), 'utf8').split('\n').filter((line) => !line.includes('tax-signatures'));
    fs.writeFileSync(path.join(folder, 'SHA256SUMS'), listed.join('\n'));
    const result = run('restore.sh', folder);
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /tax-signatures\.tar\.gz is not in SHA256SUMS/);
    assert.equal(replacedLive(result.calls), false);
});

test('restore refuses folders in the backup database that the stack does not restore', { skip }, (t) => {
    for (const [env, message] of [
        [{ FAKE_BACKUP_RECEIPT_PATH: '/srv/receipts' }, /receipt archive folder to \/srv\/receipts/],
        [{ FAKE_BACKUP_SIGNATURE_PATH: '/srv/signatures/' }, /signature storage folder to \/srv\/signatures,/],
    ]) {
        const { run, backup } = fixture(t, env);
        const result = run('restore.sh', backup());
        assert.notEqual(result.status, 0);
        assert.match(result.stderr, message);
        assert.equal(replacedLive(result.calls), false);
    }
});

test('a second restore waits for the first', { skip }, (t) => {
    const { stack, run, backup } = fixture(t);
    fs.mkdirSync(path.join(stack, '.restore.lock'));
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /A backup or another restore is running/);
    assert.equal(result.calls.length, 0);
    assert.ok(fs.existsSync(path.join(stack, '.restore.lock')), 'the running restore keeps its lock');
});

test('rolling back before 7.9.0 needs the old Config.php', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_SCHEMA: '7.8.8', FAKE_IMAGE: '7.9.0' });
    const mismatch = run('restore.sh', backup());
    assert.notEqual(mismatch.status, 0);
    assert.match(mismatch.stderr, /mount the Config\.php from the installation the backup came from/);
    const old = fixture(t, { FAKE_SCHEMA: '7.8.8', FAKE_IMAGE: '7.8.8', FAKE_CONFIG: '0' });
    const unconfigured = old.run('restore.sh', old.backup());
    assert.notEqual(unconfigured.status, 0);
    assert.match(unconfigured.stderr, /ChurchCRM 7\.8\.8 does not write Include\/Config\.php/);
    assert.equal(replacedLive(unconfigured.calls), false);
    const configured = fixture(t, { FAKE_SCHEMA: '7.8.8', FAKE_IMAGE: '7.8.8', FAKE_LIVE_REGISTER: '0', FAKE_REGISTER: '0' });
    assert.equal(configured.run('restore.sh', configured.backup()).status, 0);
});

test('receipts issued after the backup reopen their years in the register', { skip }, (t) => {
    const { stack, run, backup } = fixture(t, {
        FAKE_REGISTERED: '2026/2026-12-0123456789abcdef.pdf\n',
        FAKE_ARCHIVED: './2026/2026-12-0123456789abcdef.pdf\n./2026/2026-14-0123456789abcdef.pdf\n./2025/2025-9-0123456789abcdef.pdf\n',
    });
    const result = run('restore.sh', backup());
    assert.equal(result.status, 0, result.stderr);
    const reopen = index(result.calls, /DELETE FROM canadian_receipt_year_cdry WHERE cdry_Year IN \(2025,2026\)$/);
    assert.ok(reopen > index(result.calls, /mariadb --defaults-extra-file=\S+ --skip-print-query-on-error churchcrm$/));
    assert.ok(reopen < index(result.calls, /^compose start --wait web$/));
    assert.match(result.stderr, /2 receipt\(s\) were issued after this backup/);
    assert.match(result.stderr, /Receipt issuing for 2025,2026 is closed/);
    const safety = path.join(stack, 'backups', fs.readdirSync(path.join(stack, 'backups'))[0]);
    assert.equal(
        fs.readFileSync(path.join(safety, 'receipts-after-backup.txt'), 'utf8'),
        '2025/2025-9-0123456789abcdef.pdf\n2026/2026-14-0123456789abcdef.pdf\n',
    );
});

test('restore refuses to lose an imported serial without a PDF', { skip }, (t) => {
    const { stack, run, backup } = fixture(t, {
        FAKE_LIVE_RECEIPTS: JSON.stringify([[2026, 'PAPER-42', 'issued', null]]),
    });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /lose live receipt serials or cancellations/);
    const safety = path.join(stack, 'backups', fs.readdirSync(path.join(stack, 'backups'))[0]);
    assert.equal(fs.readFileSync(path.join(safety, 'receipt-register-conflicts.txt'), 'utf8'), '2026\tPAPER-42\tissued\n');
    const compare = index(result.calls, /SELECT live.cdr_Year/);
    assert.ok(index(result.calls, /mariadb-dump/) < compare);
    assert.ok(compare < index(result.calls, /^compose start web$/));
    assert.equal(index(result.calls, /DROP DATABASE(?: IF EXISTS)? `churchcrm`;|xzf/), -1);
});

test('restore refuses to reverse a cancellation even when the original PDF is unchanged', { skip }, (t) => {
    const pdf = '2026/R-1-0123456789abcdef.pdf';
    const { stack, run, backup } = fixture(t, {
        FAKE_LIVE_RECEIPTS: JSON.stringify([[2026, 'R-1', 'cancelled', pdf]]),
        FAKE_BACKUP_RECEIPTS: JSON.stringify([[2026, 'R-1', 'issued', pdf]]),
        FAKE_REGISTERED: `${pdf}\n`,
        FAKE_ARCHIVED: `./${pdf}\n`,
    });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /lose live receipt serials or cancellations/);
    const safety = path.join(stack, 'backups', fs.readdirSync(path.join(stack, 'backups'))[0]);
    assert.equal(fs.readFileSync(path.join(safety, 'receipt-register-conflicts.txt'), 'utf8'), '2026\tR-1\tcancelled\n');
    assert.equal(index(result.calls, /DROP DATABASE(?: IF EXISTS)? `churchcrm`;|xzf/), -1);
    assert.notEqual(index(result.calls, /^compose start web$/), -1);
});

test('restore accepts a backup containing all live serials and cancellations, including paper receipts', { skip }, (t) => {
    const receipts = JSON.stringify([[2026, 'PAPER-42', 'issued', null], [2025, 'PAPER-19', 'cancelled', null]]);
    const { run, backup } = fixture(t, { FAKE_LIVE_RECEIPTS: receipts, FAKE_BACKUP_RECEIPTS: receipts });
    const result = run('restore.sh', backup());
    assert.equal(result.status, 0, result.stderr);
    assert.equal(index(result.calls, /DELETE FROM canadian_receipt_year_cdry/), -1);
});

test('restore refuses a backup without a register when the live register contains receipts', { skip }, (t) => {
    const { run, backup } = fixture(t, {
        FAKE_REGISTER: '0',
        FAKE_LIVE_RECEIPTS: JSON.stringify([[2026, 'PAPER-42', 'cancelled', null]]),
    });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /lose live receipt serials or cancellations/);
    assert.equal(index(result.calls, /DROP DATABASE(?: IF EXISTS)? `churchcrm`;|xzf/), -1);
    assert.notEqual(index(result.calls, /^compose start web$/), -1);
});

test('a failed receipt register comparison leaves the live database intact', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_REGISTER_COMPARE_FAIL: '1' });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /receipt registers could not be compared\. Nothing was changed\./);
    assert.equal(index(result.calls, /DROP DATABASE(?: IF EXISTS)? `churchcrm`;|xzf/), -1);
    assert.notEqual(index(result.calls, /^compose start web$/), -1);
});

test('the logo and letterhead are written to the data volume before the web service starts', { skip }, (t) => {
    const { run, backup } = fixture(t);
    const folder = backup();
    fs.mkdirSync(path.join(folder, 'church-images'));
    fs.writeFileSync(path.join(folder, 'church-images', 'church-logo.png'), 'logo');
    writeSums(folder);
    const result = run('restore.sh', folder);
    assert.equal(result.status, 0, result.stderr);
    const put = index(result.calls, /^compose run --rm --no-deps -T --entrypoint sh web -c cat > "\/var\/lib\/churchcrm\/\$1" put church-logo\.png$/);
    assert.ok(put !== -1 && result.calls[put].input > 0);
    assert.ok(put < index(result.calls, /^compose start --wait web$/));
    assert.equal(index(result.calls, /exec -T web sh -c cat/), -1);
});

test('a restore that comes up at the setup wizard stops the web service again', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_ROOT: '302 http://127.0.0.1:8080/setup/' });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /did not answer with its sign-in page/);
    assert.match(result.stderr, /the web service is stopped/);
    assert.ok(result.calls.findLastIndex((call) => /^compose stop web$/.test(call.args)) > index(result.calls, /^compose start --wait web$/));
});

test('backup stays fail-closed when the database has no ChurchCRM schema', { skip }, (t) => {
    const { run } = fixture(t, { FAKE_LIVE_SCHEMA: '0' });
    const result = run('backup.sh', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /sCanadianReceiptArchivePath setting could not be read/);
    assert.equal(index(result.calls, /mariadb-dump/), -1);
});

test('backup --missing-schema refuses a database that still has config_cfg', { skip }, (t) => {
    const { run } = fixture(t);
    const result = run('backup.sh', '--missing-schema', 'nightly');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /without --missing-schema/);
    assert.equal(index(result.calls, /mariadb-dump/), -1);
});

test('a retry onto an empty database restores the safety copy without reading settings', { skip }, (t) => {
    const cnfDir = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-cnf-'));
    t.after(() => fs.rmSync(cnfDir, { recursive: true, force: true }));
    const { stack, run, backup } = fixture(t, {
        FAKE_CNF_DIR: cnfDir,
        FAKE_LIVE_SCHEMA: '0',
        FAKE_LIVE_REGISTER: '0',
    });
    const result = run('restore.sh', backup());
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /no ChurchCRM schema/);
    assert.match(result.stdout, /do not restore this copy onto a working site/);
    const dump = index(result.calls, /mariadb-dump/);
    const replace = index(result.calls, /DROP DATABASE IF EXISTS `churchcrm`; CREATE DATABASE `churchcrm`/);
    assert.ok(dump !== -1 && dump < replace);
    assert.equal(
        result.calls.filter((call) => call.args.includes('sCanadianReceiptArchivePath') && !call.args.includes('_restore_check')).length,
        0,
    );
    assert.equal(fs.readFileSync(path.join(cnfDir, 'churchcrm-backup.cnf'), 'utf8'), '[client]\nuser=root\npassword="root"\n');
    const safety = path.join(stack, 'backups', fs.readdirSync(path.join(stack, 'backups'))[0]);
    assert.match(fs.readFileSync(path.join(safety, 'database.sql'), 'utf8'), /Dump completed/);
    assert.equal(fs.existsSync(path.join(safety, 'BACKUP-INCOMPLETE')), false);
    for (const file of ['person-photos.tar.gz', 'family-photos.tar.gz', 'receipts.tar.gz']) {
        assert.ok(fs.statSync(path.join(safety, file)).size > 0, file);
    }
});

test('a destination whose database does not exist is restored', { skip }, (t) => {
    const { stack, run, backup } = fixture(t, {
        FAKE_LIVE_SCHEMA: '0',
        FAKE_DB_PRESENT: '0',
        FAKE_LIVE_REGISTER: '0',
    });
    const result = run('restore.sh', backup());
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /no ChurchCRM schema/);
    assert.equal(index(result.calls, /mariadb-dump/), -1);
    assert.notEqual(index(result.calls, /DROP DATABASE IF EXISTS `churchcrm`; CREATE DATABASE `churchcrm`/), -1);
    assert.equal(
        result.calls.filter((call) => call.args.includes("cfg_name = 'sCanadianReceiptArchivePath'") && !call.args.includes('_restore_check')).length,
        0,
    );
    const safety = path.join(stack, 'backups', fs.readdirSync(path.join(stack, 'backups'))[0]);
    assert.match(
        fs.readFileSync(path.join(safety, 'database.sql'), 'utf8'),
        /no database named churchcrm, so there was nothing to dump/,
    );
    assert.equal(fs.existsSync(path.join(safety, 'person-photos.tar.gz')), true);
    assert.equal(fs.existsSync(path.join(safety, 'BACKUP-INCOMPLETE')), false);
});

test('a schema-less database that cannot be saved is left in place', { skip }, (t) => {
    const { run, backup } = fixture(t, { FAKE_LIVE_SCHEMA: '0', FAKE_DUMP_FAIL: '1', FAKE_LIVE_REGISTER: '0' });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /could not be saved\. Nothing was changed\./);
    assert.equal(index(result.calls, /DROP DATABASE(?: IF EXISTS)? `churchcrm`;|xzf/), -1);
    assert.ok(index(result.calls, /compose stop web$/) < index(result.calls, /compose start web$/));
});

test('backup and restore quote and escape passwords containing # and backslashes in MariaDB option files', { skip }, (t) => {
    const cnfDir = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-cnf-'));
    t.after(() => fs.rmSync(cnfDir, { recursive: true, force: true }));
    const { stack, run } = fixture(t, { FAKE_CNF_DIR: cnfDir });
    fs.writeFileSync(
        path.join(stack, '.env'),
        "CHURCHCRM_DB_NAME=churchcrm\nCHURCHCRM_DB_USER=churchcrm\nCHURCHCRM_DB_PASSWORD='app#pass\\word\"1'\nCHURCHCRM_DB_ROOT_PASSWORD='root#pass\\word\"2'\n",
    );
    const out = path.join(stack, 'backups', 'hash-pw');
    const backed = run('backup.sh', out);
    assert.equal(backed.status, 0, backed.stderr);
    const backupCnf = fs.readFileSync(path.join(cnfDir, 'churchcrm-backup.cnf'), 'utf8');
    assert.equal(backupCnf, '[client]\nuser="churchcrm"\npassword="app#pass\\\\word\\"1"\n');

    const restored = run('restore.sh', out);
    assert.equal(restored.status, 0, restored.stderr);
    const restoreCnf = fs.readFileSync(path.join(cnfDir, 'churchcrm-restore.cnf'), 'utf8');
    assert.equal(restoreCnf, '[client]\nuser=root\npassword="root#pass\\\\word\\"2"\n');
});

const withScheduler = { FAKE_RUNNING: 'db\nweb\nscheduler\n' };

test('the scheduler stays stopped from the safety backup until sign-in answers', { skip }, (t) => {
    const { run, backup } = fixture(t, withScheduler);
    const result = run('restore.sh', backup());
    assert.equal(result.status, 0, result.stderr);
    const stop = index(result.calls, /^compose stop scheduler$/);
    const start = index(result.calls, /^compose start scheduler$/);
    assert.ok(stop !== -1 && stop < index(result.calls, /mariadb-dump/));
    assert.ok(start > index(result.calls, /session\/begin/));
    assert.equal(result.calls.filter((call) => /^compose start scheduler$/.test(call.args)).length, 1);
});

test('the scheduler stays stopped when the restore fails or its image was not checked', { skip }, (t) => {
    const failed = fixture(t, { ...withScheduler, FAKE_ROOT: '302 http://127.0.0.1:8080/setup/' });
    const broken = failed.run('restore.sh', failed.backup());
    assert.notEqual(broken.status, 0);
    assert.equal(index(broken.calls, /^compose start scheduler$/), -1);

    const newer = fixture(t, { ...withScheduler, FAKE_SCHEDULER_IMAGE_ID: 'sha256:newer\n' });
    const result = newer.run('restore.sh', newer.backup());
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stderr, /scheduler service was left stopped/);
    assert.equal(index(result.calls, /^compose start scheduler$/), -1);
});

test('a restore that changed nothing starts the scheduler again', { skip }, (t) => {
    const { run, backup } = fixture(t, { ...withScheduler, FAKE_DUMP_FAIL: '1' });
    const result = run('restore.sh', backup());
    assert.notEqual(result.status, 0);
    assert.ok(index(result.calls, /^compose start scheduler$/) > index(result.calls, /^compose start web$/));
});

test('backup stops the scheduler for the copy and starts it again', { skip }, (t) => {
    const { run } = fixture(t, withScheduler);
    const result = run('backup.sh', 'nightly');
    assert.equal(result.status, 0, result.stderr);
    const dump = index(result.calls, /mariadb-dump/);
    assert.ok(index(result.calls, /^compose stop scheduler$/) < dump);
    assert.ok(index(result.calls, /^compose start scheduler$/) > dump);
});

test('backup refuses a custom theme installed as a directory in the web container', { skip }, (t) => {
    const probe = fixture(t);
    const { stack, run } = fixture(t, { FAKE_THEMES_TAR: probe.themesInWeb({ church: 'dir' }) });
    const result = run('backup.sh', 'out');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /Custom theme folders in Include\/themes are not on the churchcrm-data volume.*church/);
    assert.match(result.stderr, /\/var\/lib\/churchcrm\/themes\/<name>/);
    assert.equal(fs.existsSync(path.join(stack, 'out', 'SHA256SUMS')), false);
    assert.ok(fs.existsSync(path.join(stack, 'out', 'BACKUP-INCOMPLETE')));
});

test('restore saves the live data when the older web image has no themes directory', { skip }, (t) => {
    const { run, backup } = fixture(t, {
        FAKE_SCHEMA: '7.7.1',
        FAKE_IMAGE: '7.7.1',
        FAKE_CP_ERROR: 'Error response from daemon: Could not find the file /var/www/html/Include/themes/. in container web-container',
    });
    const result = run('restore.sh', backup());
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /Restored/);
});

test('backup stays incomplete when Docker cannot inspect the themes directory', { skip }, (t) => {
    const { stack, run } = fixture(t, { FAKE_CP_ERROR: 'Error response from daemon: No such container: web-container' });
    const result = run('backup.sh', 'out');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /themes folder in the web container could not be read/);
    assert.ok(fs.existsSync(path.join(stack, 'out', 'BACKUP-INCOMPLETE')));
});

test('backup accepts a custom theme linked from the data volume', { skip }, (t) => {
    const probe = fixture(t);
    const { run } = fixture(t, { FAKE_THEMES_TAR: probe.themesInWeb({ church: 'link' }), FAKE_THEME: 'church' });
    const result = run('backup.sh', 'out');
    assert.equal(result.status, 0, result.stderr);
});

test('backup refuses a configured theme that is not on the data volume', { skip }, (t) => {
    const { run } = fixture(t, { FAKE_THEME: 'church', FAKE_THEME_PRESENT: '0' });
    const result = run('backup.sh', 'out');
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /Member Portal theme church is not in \/var\/lib\/churchcrm\/themes/);
});

test('the safety copy goes back after a restore stops before its theme is installed', { skip }, (t) => {
    const env = {};
    const { stack, run, backup } = fixture(t, env);
    const unfinished = path.join(stack, '.restore.unfinished');
    env.FAKE_REPLACE_FAIL = '1';
    const stopped = run('restore.sh', backup());
    assert.notEqual(stopped.status, 0);
    const safety = stopped.stderr.match(/\.\/restore\.sh (\S+) puts it back/)[1];
    assert.equal(fs.readFileSync(unfinished, 'utf8').trim(), safety);

    Object.assign(env, { FAKE_REPLACE_FAIL: '0', FAKE_THEME: 'church', FAKE_THEME_PRESENT: '0' });
    assert.notEqual(run('backup.sh', 'out').status, 0, 'an ordinary backup still refuses the missing theme');
    const recovered = run('restore.sh', safety);
    assert.equal(recovered.status, 0, recovered.stderr);
    assert.notEqual(index(recovered.calls, /mariadb-dump/), -1, 'the half-restored data is saved first');
    assert.equal(fs.existsSync(unfinished), false);

    const ordinary = run('restore.sh', safety);
    assert.notEqual(ordinary.status, 0);
    assert.match(ordinary.stderr, /Member Portal theme church is not in/);
    assert.match(ordinary.stderr, /Nothing was changed/);
});
