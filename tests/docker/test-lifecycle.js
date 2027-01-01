#!/usr/bin/env node

/**
 * Walk a church's whole life on the production Compose stack with a real image: install,
 * sign in, back up, replace the container, refuse a damaged backup, restore, and refuse a
 * bad setting. It runs docker/production as shipped (compose.yaml, backup.sh, restore.sh),
 * so a script that only works against a stand-in fails here.
 * Usage: node tests/docker/test-lifecycle.js IMAGE [HOST_PORT]
 */

const { spawnSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const [image, port = '18082'] = process.argv.slice(2);
if (!image) {
    console.error('Usage: tests/docker/test-lifecycle.js IMAGE [HOST_PORT]');
    process.exit(1);
}

const production = path.join(__dirname, '..', '..', 'docker', 'production');
const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-lifecycle-'));
const base = `http://127.0.0.1:${port}/`;
const adminPassword = 'Lifecycle-Admin-42';
const dbPassword = 'lifecycle-app';
const receipts = '/var/lib/churchcrm/receipts';
// backup.sh and restore.sh call `docker compose` themselves, so the project and the image
// override reach them through the environment.
const env = {
    ...process.env,
    COMPOSE_PROJECT_NAME: process.env.COMPOSE_PROJECT_NAME || `churchcrm-lifecycle-${process.pid}`,
    COMPOSE_FILE: `compose.yaml${path.delimiter}image.yaml`,
};

for (const file of ['compose.yaml', 'backup.sh', 'restore.sh']) {
    fs.copyFileSync(path.join(production, file), path.join(directory, file));
}
fs.writeFileSync(path.join(directory, 'image.yaml'),
    ['services:', ...['web', 'scheduler'].flatMap((service) => [`  ${service}:`, `    image: ${JSON.stringify(image)}`, '    pull_policy: never',
        '    environment: { CHURCHCRM_DISABLE_POSTHOG_TELEMETRY: "1" }']), ''].join('\n'));
fs.writeFileSync(path.join(directory, '.env'), [
    // Compose requires it even though image.yaml replaces the image.
    'CHURCHCRM_VERSION=0.0.0',
    'CHURCHCRM_DB_NAME=churchcrm',
    'CHURCHCRM_DB_USER=churchcrm',
    `CHURCHCRM_DB_PASSWORD=${dbPassword}`,
    'CHURCHCRM_DB_ROOT_PASSWORD=lifecycle-root',
    `CHURCHCRM_HTTP_ADDR=127.0.0.1:${port}`,
    `CHURCHCRM_URL=${base}`,
    `CHURCHCRM_ADMIN_PASSWORD=${adminPassword}`,
    '',
].join('\n'));

function finish(result) {
    if (result.error) {
        throw result.error;
    }
    return result;
}

// The only two commands this walk runs, each named literally at its spawn
// call: no command ever arrives here as a variable.
function runDocker(args, options = {}) {
    return finish(spawnSync('docker', args, { cwd: directory, env, encoding: 'utf8', ...options }));
}

function runSh(args, options = {}) {
    return finish(spawnSync('sh', args, { cwd: directory, env, encoding: 'utf8', ...options }));
}

function compose(...args) {
    const result = runDocker(['compose', ...args]);
    if (result.status !== 0) {
        throw new Error(`docker compose ${args.join(' ')} failed\n${result.stdout}${result.stderr}`);
    }
    return result.stdout.trim();
}

const sql = (query) => compose('exec', '-T', 'db', 'mariadb', '-uchurchcrm', `-p${dbPassword}`, 'churchcrm', '-N', '-B', '-e', query);
const web = (script) => compose('exec', '-T', 'web', 'sh', '-ec', script);
const people = () => sql('SELECT COUNT(*) FROM person_per');
const addPerson = (name) => sql('INSERT INTO person_per (per_FirstName, per_LastName, per_Gender, per_fmr_ID, per_cls_ID, per_DateEntered)'
    + ` VALUES ('${name}', 'Lifecycle', 1, 0, 1, NOW())`);

const failures = [];
function check(label, ok, detail = '') {
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${label}${ok || !detail ? '' : `: ${detail}`}`);
    if (!ok) {
        failures.push(label);
    }
}

// A replaced container needs a moment on the published port.
async function request(pathname, options = {}, jar = null) {
    const headers = { ...(options.headers || {}) };
    if (jar && jar.size) {
        headers.cookie = [...jar].map(([name, value]) => `${name}=${value}`).join('; ');
    }
    for (let attempt = 1; ; attempt++) {
        try {
            const response = await fetch(base + pathname, { redirect: 'manual', ...options, headers });
            for (const cookie of jar ? response.headers.getSetCookie() : []) {
                const [pair] = cookie.split(';');
                jar.set(pair.slice(0, pair.indexOf('=')), pair.slice(pair.indexOf('=') + 1));
            }
            return response;
        } catch (error) {
            if (attempt === 15) {
                throw error;
            }
            await new Promise((resolve) => setTimeout(resolve, 1000));
        }
    }
}

async function signIn(password) {
    const jar = new Map();
    await request('session/begin', {}, jar);
    const response = await request('session/begin', {
        method: 'POST',
        headers: { 'content-type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ User: 'admin', Password: password }),
    }, jar);
    const location = response.headers.get('location') || '';
    return { jar, signedIn: response.status === 302 && !location.includes('/session') };
}

const newerThan = (version, floor) => version.localeCompare(floor, undefined, { numeric: true }) >= 0;

async function main() {
    compose('up', '-d', '--wait', '--wait-timeout', '240');

    console.log('# install');
    const home = await request('');
    check('a fresh stack opens the sign-in page, not the setup wizard',
        home.status === 302 && !(home.headers.get('location') || '').includes('/setup'), home.headers.get('location') || String(home.status));
    check('the public default password is refused', !(await signIn('changeme')).signedIn);
    const { jar, signedIn } = await signIn(adminPassword);
    check('Admin signs in with CHURCHCRM_ADMIN_PASSWORD', signedIn);
    check('the response names no server or PHP version',
        !/\d/.test(home.headers.get('server') || '') && !home.headers.has('x-powered-by'), home.headers.get('server') || '');

    const version = web(`php -r 'echo json_decode((string) file_get_contents("composer.json"), true)["version"] ?? "";'`);
    console.log(`# image is ChurchCRM ${version}`);
    sql("INSERT INTO config_cfg (cfg_name, cfg_value) VALUES ('sChurchName', 'Lifecycle Church'), "
        + `('sCanadianReceiptArchivePath', '${receipts}') ON DUPLICATE KEY UPDATE cfg_value = VALUES(cfg_value)`);

    // Releases before 7.9.1 still offered the in-app updater in a container.
    if (newerThan(version, '7.9.1')) {
        console.log('# updater');
        const page = await (await request('admin/system/upgrade', {}, jar)).text();
        check('the upgrade page shows the container steps and no in-app wizard',
            page.includes('id="container-update-card"') && !page.includes('id="upgrade-wizard-card"'));
        const form = await (await request('admin/system/church-info', {}, jar)).text();
        const token = /name="csrf_token" value="([a-f0-9]+)"/.exec(form)?.[1] || '';
        for (const route of ['download-latest-release', 'do-upgrade']) {
            const refused = await request(`admin/api/upgrade/${route}`, {
                method: 'POST',
                headers: { 'content-type': 'application/json', accept: 'application/json', 'x-csrf-token': token },
                body: JSON.stringify({ fullPath: '/tmp/release.zip', version }),
            }, jar);
            check(`POST /admin/api/upgrade/${route} is refused in a container`, refused.status === 409, String(refused.status));
        }
    }

    console.log('# backup');
    addPerson('Before');
    web(`printf person > Images/Person/1.jpg; printf family > Images/Family/1.jpg; printf signature > Images/TaxSignatures/signature.png;`
        + ` printf logo > Images/Church/church-logo.png; printf letterhead > Images/Church/church-letterhead.png;`
        + ` mkdir -p -m 700 ${receipts}/2026; printf receipt > ${receipts}/2026/R-1.pdf`);
    const kept = people();
    const backup = runSh(['backup.sh', 'backups/gate']);
    check('backup.sh succeeds on the shipped stack', backup.status === 0, backup.stderr);
    const sums = fs.existsSync(path.join(directory, 'backups/gate/SHA256SUMS'))
        ? fs.readFileSync(path.join(directory, 'backups/gate/SHA256SUMS'), 'utf8') : '';
    for (const file of ['database.sql', 'person-photos.tar.gz', 'family-photos.tar.gz', 'tax-signatures.tar.gz', 'receipts.tar.gz', 'themes.tar.gz', 'community-plugins.tar.gz',
        'church-images/church-logo.png', 'church-images/church-letterhead.png']) {
        check(`the backup holds ${file}`, sums.includes(` ${file}`) || sums.includes(`  ${file}`));
    }
    sql(`UPDATE config_cfg SET cfg_value = '/srv/elsewhere' WHERE cfg_name = 'sCanadianReceiptArchivePath'`);
    check('backup.sh refuses a receipt folder it does not cover', runSh(['backup.sh', 'backups/uncovered']).status !== 0);
    sql(`UPDATE config_cfg SET cfg_value = '${receipts}' WHERE cfg_name = 'sCanadianReceiptArchivePath'`);

    console.log('# container replacement');
    addPerson('After');
    web('rm Images/Person/1.jpg; printf changed > Images/TaxSignatures/signature.png; printf newlogo > Images/Church/church-logo.png');
    const before = compose('ps', '-q', 'web');
    compose('up', '-d', '--force-recreate', '--wait', '--wait-timeout', '240', 'web');
    check('the web container was replaced', compose('ps', '-q', 'web') !== before);
    check('uploads survive the replacement',
        web(`cat Images/Family/1.jpg Images/TaxSignatures/signature.png Images/Church/church-logo.png Images/Church/church-letterhead.png ${receipts}/2026/R-1.pdf`)
            === 'familychangednewlogoletterheadreceipt');
    const replaced = await request('');
    check('the setup wizard stays closed after the replacement',
        replaced.status === 302 && !(replaced.headers.get('location') || '').includes('/setup'));

    console.log('# restore');
    fs.cpSync(path.join(directory, 'backups/gate'), path.join(directory, 'backups/damaged'), { recursive: true });
    fs.appendFileSync(path.join(directory, 'backups/damaged/database.sql'), 'junk');
    const damaged = runSh(['restore.sh', 'backups/damaged']);
    check('a damaged backup is refused', damaged.status !== 0 && /Nothing was changed/.test(damaged.stderr), damaged.stderr);
    check('the refused restore leaves the site up and the data alone',
        compose('ps', '--status', 'running', '--services').split('\n').includes('web') && Number(people()) === Number(kept) + 1);

    const restore = runSh(['restore.sh', 'backups/gate']);
    check('restore.sh restores a good backup', restore.status === 0, restore.stderr);
    check('the database is the backed-up one', people() === kept, `${people()} people, expected ${kept}`);
    check('the files are the backed-up ones',
        web('cat Images/Person/1.jpg Images/Family/1.jpg Images/TaxSignatures/signature.png Images/Church/church-logo.png Images/Church/church-letterhead.png')
            === 'personfamilysignaturelogoletterhead');
    check('issued receipts are kept', web(`cat ${receipts}/2026/R-1.pdf`) === 'receipt');
    const safety = fs.readdirSync(path.join(directory, 'backups')).find((name) => name.startsWith('pre-restore-'));
    check('the data from before the restore is saved, with the row added after the backup',
        Boolean(safety) && fs.readFileSync(path.join(directory, 'backups', safety, 'database.sql'), 'utf8').includes("'After'"));
    const signInPage = await fetch(`${base}session/begin`);
    check('the sign-in page renders after the restore', signInPage.status === 200);
    check('Admin still signs in after the restore', (await signIn(adminPassword)).signedIn);

    console.log('# settings');
    const bad = runDocker(['run', '--rm', '-e', 'CHURCHCRM_DB_HOST=db', '-e', 'CHURCHCRM_DB_NAME=churchcrm',
        '-e', 'CHURCHCRM_DB_USER=churchcrm', '-e', 'CHURCHCRM_DB_PASSWORD=secret',
        '-e', 'CHURCHCRM_URL=https://crm.example.org/churchcrm/', image]);
    check('a wrong CHURCHCRM_URL stops the container at start and names the variable',
        bad.status !== 0 && bad.stderr.includes('CHURCHCRM_URL'), bad.stderr);
}

main().then(() => 0, (error) => {
    console.error(error.message);
    try {
        console.error(compose('logs', '--no-color', '--tail', '40', 'web'));
    } catch (logError) {
        console.error(logError.message);
    }
    return 1;
}).then((code) => {
    try {
        compose('down', '-v');
    } catch (error) {
        console.error(error.message);
        code = 1;
    }
    fs.rmSync(directory, { recursive: true, force: true });
    if (failures.length) {
        console.error(`Lifecycle check failed: ${failures.join('; ')}`);
        code = 1;
    }
    process.exit(code);
});
