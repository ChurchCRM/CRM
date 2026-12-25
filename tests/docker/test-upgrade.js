#!/usr/bin/env node

/**
 * Upgrade a populated Docker stack from one release image to the next and check what a church keeps.
 * Usage: node tests/docker/test-upgrade.js OLD_IMAGE NEW_IMAGE
 *
 * Installs OLD_IMAGE against MariaDB, adds photos, a letterhead, a community plugin and an edited
 * Config.php, replaces the web container with NEW_IMAGE on the same volumes, and checks the database
 * migrated and every file survived.
 */

const { spawnSync } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');

const [oldImage, newImage] = process.argv.slice(2);
if (!oldImage || !newImage) {
    console.error('Usage: tests/docker/test-upgrade.js OLD_IMAGE NEW_IMAGE');
    process.exit(1);
}

const id = `${process.pid}-${Date.now()}`;
const network = `churchcrm-upgrade-${id}`;
const dbName = `churchcrm-upgrade-db-${id}`;
const webName = `churchcrm-upgrade-web-${id}`;
const volumes = ['db', 'disk', 'person', 'family'].map((name) => `churchcrm-upgrade-${name}-${id}`);
const [dbVolume, diskVolume, personVolume, familyVolume] = volumes;
const configFile = path.join(os.homedir(), `.churchcrm-upgrade-Config-${id}.php`);
const secret = crypto.randomBytes(12).toString('hex');
const dbEnv = ['-e', 'MARIADB_DATABASE=churchcrm', '-e', 'MARIADB_USER=churchcrm',
    '-e', `MARIADB_PASSWORD=${secret}`, '-e', `MARIADB_ROOT_PASSWORD=${secret}`];

function docker(args, options = {}) {
    const result = spawnSync('docker', args, { encoding: 'utf8', ...options });
    if (result.error) {
        throw result.error;
    }
    return result;
}

function must(args, options) {
    const result = docker(args, options);
    if (result.status !== 0) {
        throw new Error(`docker ${args.join(' ')} failed:\n${result.stdout}${result.stderr}`);
    }
    return result.stdout.trim();
}

function sleep(ms) {
    Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, ms);
}

function waitFor(label, probe) {
    for (let attempt = 0; attempt < 60; attempt++) {
        if (probe()) {
            return;
        }
        sleep(2000);
    }
    throw new Error(`timed out waiting for ${label}`);
}

function sql(query) {
    return must(['exec', dbName, 'mariadb', '-uchurchcrm', `-p${secret}`, 'churchcrm', '-N', '-B', '-e', query]);
}

function supportsPersistentData(image) {
    return docker(['image', 'inspect', image, '--format', '{{json .Config.Entrypoint}}']).stdout.includes('churchcrm-entrypoint');
}

// Persistent-data mode keeps Config.php, photos, the logo and plugins on one disk. Images without it use
// the legacy layout: photo volumes and a read-only Config.php bind mount.
const persistent = supportsPersistentData(oldImage) && supportsPersistentData(newImage);

function startWeb(image, mountConfig = false) {
    const mounts = persistent
        ? ['-e', 'CHURCHCRM_PERSISTENT_DATA=1', '-v', `${diskVolume}:/var/lib/churchcrm`]
        : ['-v', `${personVolume}:/var/www/html/Images/Person`, '-v', `${familyVolume}:/var/www/html/Images/Family`,
            ...(mountConfig ? ['-v', `${configFile}:/var/www/html/Include/Config.php:ro`] : [])];
    // The hand-written wizard Config.php below has no setup account, so the first install needs the operator password.
    must(['run', '-d', '--name', webName, '--network', network, '--cap-drop', 'ALL',
        '--security-opt', 'no-new-privileges', '-e', `CHURCHCRM_ADMIN_PASSWORD=${secret}`, ...mounts, image]);
    waitFor('Apache', () => docker(['exec', webName, 'php', '-r',
        '$s = @fsockopen("127.0.0.1", 8080); exit($s ? 0 : 1);']).status === 0);
}

function request(pathname) {
    const result = docker(['exec', webName, 'php', '-r',
        '$c = stream_context_create(["http" => ["follow_location" => 1, "ignore_errors" => true, "timeout" => 120]]);'
        + 'file_get_contents("http://127.0.0.1:8080" . $argv[1], false, $c);'
        + '$status = preg_grep("~^HTTP/~", $http_response_header ?? []); echo (int) substr((string) end($status), 9, 3);', pathname]);
    return result.stdout.trim();
}

function webExec(script) {
    return must(['exec', webName, 'sh', '-ec', script]);
}

function cleanup() {
    for (const name of [webName, dbName]) {
        docker(['rm', '-f', name]);
    }
    docker(['network', 'rm', network]);
    for (const volume of volumes) {
        docker(['volume', 'rm', volume]);
    }
    fs.rmSync(configFile, { force: true });
}

const failures = [];
function check(label, ok, detail = '') {
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${label}${ok || !detail ? '' : `: ${detail}`}`);
    if (!ok) {
        failures.push(label);
    }
}

let code = 0;
try {
    must(['network', 'create', network]);
    for (const volume of volumes) {
        must(['volume', 'create', volume]);
    }
    must(['run', '-d', '--name', dbName, '--network', network, ...dbEnv, '-v', `${dbVolume}:/var/lib/mysql`, 'mariadb:11.4.5']);
    waitFor('MariaDB', () => docker(['exec', dbName, 'healthcheck.sh', '--connect', '--innodb_initialized']).status === 0);

    startWeb(oldImage);
    // Writes the Config.php the setup wizard writes, including the marker that makes the first request install the schema.
    const config = {
        '||DB_SERVER_NAME||': dbName, '||DB_SERVER_PORT||': '3306', '||DB_NAME||': 'churchcrm',
        '||DB_USER||': 'churchcrm', '||DB_PASSWORD||': secret, '||ROOT_PATH||': '',
        '||URL||': 'http://127.0.0.1:8080/', '// ||WIZARD_INSTALL||': '$installedByWizard = true;', '// ||SETUP_LOCALE||': '',
    };
    console.log(persistent ? 'mode: persistent data disk' : 'mode: production compose volumes');
    webExec(`php -r '$c = json_decode($argv[1], true); file_put_contents("Include/Config.php", strtr(file_get_contents("Include/Config.php.example"), $c));' '${JSON.stringify(config)}'`);
    const first = request('/session/begin');
    check('old image installs the schema on first request', first === '200', first);
    const oldVersion = sql('SELECT ver_version FROM version_ver ORDER BY ver_ID DESC LIMIT 1');
    check('old image recorded its version', oldVersion !== '', oldVersion);

    sql("INSERT INTO person_per (per_FirstName, per_LastName, per_Gender, per_fmr_ID, per_cls_ID, per_DateEntered) VALUES ('Upgrade', 'Check', 1, 0, 1, NOW())");
    const personCount = sql('SELECT COUNT(*) FROM person_per');
    const tables = sql('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()');
    const adminHash = sql('SELECT usr_Password FROM user_usr WHERE usr_per_ID = 1');

    webExec('printf person > Images/Person/upgrade.jpg; printf family > Images/Family/upgrade.jpg;'
        + ' printf "\\n// upgrade-check: non-default configuration\\n" >> Include/Config.php');
    if (persistent) {
        webExec('printf letterhead > Images/church-logo.png; mkdir -p plugins/community/upgrade-demo;'
            + ' printf plugin > plugins/community/upgrade-demo/plugin.json');
    } else {
        must(['cp', `${webName}:/var/www/html/Include/Config.php`, configFile]);
        fs.chmodSync(configFile, 0o644);
    }
    const configHash = webExec('sha256sum < Include/Config.php');
    docker(['rm', '-f', webName]);

    startWeb(newImage, true);
    const target = webExec(`php -r 'echo json_decode((string) file_get_contents("composer.json"), true)["version"] ?? "";'`);
    // The app runs one upgrade script per request and the progress page refreshes, so keep requesting like a
    // browser until the database reaches the new image's version; an earlier version is a migration in progress.
    let status = '';
    let newVersion = oldVersion;
    for (let attempt = 0; attempt < 120 && newVersion !== target; attempt++) {
        status = request('/');
        newVersion = sql('SELECT ver_version FROM version_ver ORDER BY ver_ID DESC LIMIT 1');
    }
    check('new image answers on the old stack', status === '200', status);
    check('database migrated to the new image version', target !== '' && target !== oldVersion && newVersion === target,
        `${oldVersion} -> ${newVersion}, image is ${target}`);
    check('person rows kept', sql('SELECT COUNT(*) FROM person_per') === personCount);
    check('admin password hash kept', sql('SELECT usr_Password FROM user_usr WHERE usr_per_ID = 1') === adminHash);
    check('no table lost', Number(sql('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')) >= Number(tables));
    check('person and family photos kept',
        webExec('cat Images/Person/upgrade.jpg Images/Family/upgrade.jpg') === 'personfamily');
    if (persistent) {
        check('church logo kept', webExec('cat Images/church-logo.png') === 'letterhead');
        check('community plugin kept', webExec('cat plugins/community/upgrade-demo/plugin.json') === 'plugin');
    }
    check('Config.php untouched', webExec('sha256sum < Include/Config.php') === configHash);
    check('login page renders after upgrade', request('/session/begin') === '200');
} catch (error) {
    console.error(error.message);
    code = 1;
} finally {
    cleanup();
}

if (failures.length) {
    console.error(`Upgrade check failed: ${failures.join('; ')}`);
    code = 1;
}
process.exit(code);
