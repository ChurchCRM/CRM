#!/usr/bin/env node

/**
 * The documented database move: dump the database, start a newer engine,
 * restore the dump. The tier journeys in test-full-only.yml use this to prove
 * the church's data arrives intact.
 *   node scripts/ci/db-move-check.js snapshot <dir> <compose args...>   dump the database and record a fingerprint
 *   node scripts/ci/db-move-check.js verify <dir> <compose args...>     fail when the running database differs from the fingerprint
 * <compose args> select the running stack, e.g. -f docker/docker-compose.yaml --profile ci-new-system.
 */

const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

const SERVICE = 'database-new-system';
const DUMP_FILE = 'moved.sql';
const FINGERPRINT_FILE = 'fingerprint.json';

const COUNTED_TABLES = ['person_per', 'family_fam', 'group_grp', 'user_usr', 'events_event', 'donationfund_fun', 'list_lst', 'property_pro'];
const PEOPLE_HASH = "SELECT MD5(GROUP_CONCAT(per_ID, '|', per_FirstName, '|', per_LastName ORDER BY per_ID SEPARATOR ';')) FROM person_per";

function composeExec(composeArgs, command, run = execFileSync) {
    const script = `export MYSQL_PWD="$MYSQL_PASSWORD"; exec ${command}`;
    return run('docker', ['compose', ...composeArgs, 'exec', '-T', SERVICE, 'sh', '-c', script], {
        encoding: 'utf8',
        maxBuffer: 1024 * 1024 * 512,
        stdio: ['ignore', 'pipe', 'inherit'],
    });
}

function fingerprint(composeArgs, run = execFileSync) {
    const statements = [
        'SET SESSION group_concat_max_len = 16777216',
        ...COUNTED_TABLES.map((table) => `SELECT '${table}', COUNT(*) FROM ${table}`),
        `SELECT 'people_hash', (${PEOPLE_HASH.replace('SELECT ', '')})`,
    ];
    const sql = statements.join('; ') + ';';
    const out = composeExec(composeArgs, `mysql --batch --skip-column-names --user="$MYSQL_USER" "$MYSQL_DATABASE" -e "${sql}"`, run);
    const result = {};
    for (const line of out.trim().split('\n')) {
        const [key, value] = line.split('\t');
        result[key] = value;
    }
    return result;
}

function compareFingerprints(before, after) {
    return Object.keys({ ...before, ...after })
        .filter((key) => before[key] !== after[key])
        .map((key) => `${key}: ${before[key]} before the move, ${after[key]} after`);
}

function snapshot(dir, composeArgs, run = execFileSync) {
    fs.mkdirSync(dir, { recursive: true });
    const before = fingerprint(composeArgs, run);
    if (!(Number(before.person_per) > 0)) {
        throw new Error('The database has no people to move; the fingerprint would prove nothing.');
    }
    fs.writeFileSync(path.join(dir, FINGERPRINT_FILE), JSON.stringify(before, null, 2));
    fs.writeFileSync(path.join(dir, DUMP_FILE), composeExec(composeArgs, 'mysqldump --user="$MYSQL_USER" "$MYSQL_DATABASE"', run));
    return before;
}

function verify(dir, composeArgs, run = execFileSync) {
    const before = JSON.parse(fs.readFileSync(path.join(dir, FINGERPRINT_FILE), 'utf8'));
    const differences = compareFingerprints(before, fingerprint(composeArgs, run));
    if (differences.length > 0) {
        throw new Error(`The moved database differs from the original:\n${differences.join('\n')}`);
    }
}

if (require.main === module) {
    const [command, dir, ...composeArgs] = process.argv.slice(2);
    try {
        if (command === 'snapshot') {
            console.log('Fingerprint', snapshot(dir, composeArgs));
        } else if (command === 'verify') {
            verify(dir, composeArgs);
            console.log('The moved database matches the original.');
        } else {
            throw new Error('Usage: db-move-check.js snapshot|verify <dir> <compose args...>');
        }
    } catch (error) {
        console.error(error.message);
        process.exitCode = 1;
    }
}

module.exports = { compareFingerprints, fingerprint, snapshot, verify, DUMP_FILE };
