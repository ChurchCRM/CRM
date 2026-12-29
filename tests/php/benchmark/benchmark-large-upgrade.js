#!/usr/bin/env node

const { execFileSync, spawn, spawnSync } = require('node:child_process');
const { randomUUID } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '../../..');
const port = process.env.UPGRADE_BENCHMARK_PORT || '33318';
const container = `crm-upgrade-benchmark-${process.pid}`;
const databaseNames = ['crm_upgrade_run1', 'crm_upgrade_run2', 'crm_upgrade_run3'];
const ROOT_PASSWORD = 'changeme';
const config = path.join(root, 'src', 'Include', 'Config.php');
let started = false;
const configToken = randomUUID();
let cancelled = false;
let current = null;

function imageFromArgv(argv) {
    const index = argv.indexOf('--image');
    if (index === -1) {
        return 'mariadb:10.11';
    }
    const image = argv[index + 1];
    if (!image || image.startsWith('--')) {
        throw new Error('usage: benchmark-large-upgrade.js [--image <mariadb:tag|mysql:tag>]');
    }
    return image;
}

function engineOf(image) {
    const name = image.split('/').pop();
    if (name.startsWith('mariadb:')) {
        return { label: 'MariaDB', client: 'mariadb', admin: 'mariadb-admin', env: [`MARIADB_ROOT_PASSWORD=${ROOT_PASSWORD}`] };
    }
    if (name.startsWith('mysql:')) {
        return { label: 'MySQL', client: 'mysql', admin: 'mysqladmin', env: [`MYSQL_ROOT_PASSWORD=${ROOT_PASSWORD}`] };
    }
    throw new Error(`${image} is not a mariadb or mysql image`);
}

function run(command, args, options = {}) {
    const result = spawnSync(command, args, { stdio: 'inherit', ...options });
    if (result.error) throw result.error;
    if (result.status !== 0) throw new Error(`${command} exited with status ${result.status}`);
    return result.stdout?.toString().trim() || '';
}

function stopIfCancelled() {
    if (cancelled) throw new Error('interrupted');
}

function benchmark(database, extraEnv = {}) {
    stopIfCancelled();
    const child = spawn('php', [path.join(__dirname, 'benchmark-large-upgrade.php')], {
        stdio: 'inherit',
        cwd: root,
        env: {
            ...process.env,
            UPGRADE_BENCHMARK_DSN: `mysql:host=127.0.0.1;port=${port};dbname=${database};charset=utf8mb4`,
            UPGRADE_BENCHMARK_HOST: '127.0.0.1',
            UPGRADE_BENCHMARK_PORT: port,
            UPGRADE_BENCHMARK_USER: 'churchcrm',
            UPGRADE_BENCHMARK_PASSWORD: 'changeme',
            UPGRADE_BENCHMARK_DATABASE: database,
            UPGRADE_BENCHMARK_CONFIG_TOKEN: configToken,
            ...extraEnv,
        },
    });
    current = child;
    return new Promise((resolve, reject) => {
        child.on('error', reject);
        child.on('exit', (status, signal) => {
            current = null;
            if (status === 0) resolve();
            else reject(new Error(`php exited with ${signal ?? `status ${status}`}`));
        });
    });
}

// The PHP shutdown handler does not run when PHP is killed, so the runner removes the config it made.
for (const signal of ['SIGINT', 'SIGTERM']) {
    process.on(signal, () => {
        cancelled = true;
        process.exitCode = 130;
        current?.kill('SIGTERM');
    });
}

async function main() {
    if (!fs.existsSync(path.join(root, 'src', 'vendor', 'autoload.php'))) {
        throw new Error('PHP dependencies are missing; run npm run build:php first.');
    }
    if (fs.existsSync(config)) {
        throw new Error('Remove src/Include/Config.php before benchmarking; the harness creates and removes its own.');
    }
    const image = imageFromArgv(process.argv.slice(2));
    const engine = engineOf(image);

    run('docker', [
        'run', '--detach', '--pull', 'never', '--name', container,
        '--publish', `127.0.0.1:${port}:3306`,
        ...engine.env.flatMap((entry) => ['--env', entry]),
        image,
    ]);
    started = true;

    let ready = false;
    for (let attempt = 0; attempt < 120; attempt++) {
        stopIfCancelled();
        const ping = spawnSync('docker', ['exec', container, engine.client, '--user=root', `--password=${ROOT_PASSWORD}`, '--protocol=TCP', '-e', 'SELECT 1'], { stdio: 'ignore' });
        if (ping.status === 0) {
            ready = true;
            break;
        }
        await new Promise((resolve) => setTimeout(resolve, 1000));
    }
    if (!ready) throw new Error(`${image} did not become ready within 120 seconds.`);

    const sql = [
        ...databaseNames.map((database) => `CREATE DATABASE ${database} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`),
        "CREATE USER IF NOT EXISTS 'churchcrm'@'%' IDENTIFIED BY 'changeme';",
        ...databaseNames.map((database) => `GRANT ALL PRIVILEGES ON ${database}.* TO 'churchcrm'@'%';`),
    ].join('\n');
    run('docker', ['exec', container, engine.client, '--user=root', `--password=${ROOT_PASSWORD}`, '-e', sql]);
    const version = execFileSync('docker', ['exec', container, engine.client, '--user=root', `--password=${ROOT_PASSWORD}`, '--skip-column-names', '-e', 'SELECT VERSION()'], { encoding: 'utf8' }).trim();

    for (const runNumber of [1, 2]) {
        const database = databaseNames[runNumber - 1];
        console.log(`RUN ${runNumber} — ${engine.label} ${version} — database ${database}`);
        await benchmark(database);
    }

    const recentDatabase = databaseNames[2];
    console.log('RUN 3 — prepare the 7.8.0 checkpoint for the separate recent path');
    await benchmark(recentDatabase, { UPGRADE_BENCHMARK_STOP_AT: '7.8.0' });
    console.log(`RECENT PATH — 7.8.0 to current — ${engine.label} ${version}`);
    await benchmark(recentDatabase, { UPGRADE_BENCHMARK_START_VERSION: '7.8.0', UPGRADE_BENCHMARK_RESUME: '1' });
}

main()
    .catch((error) => {
        console.error(error.message);
        process.exitCode ||= 1;
    })
    .finally(() => {
        if (started) {
            spawnSync('docker', ['rm', '--force', '--volumes', container], { stdio: 'ignore' });
        }
        if (fs.existsSync(config) && fs.readFileSync(config, 'utf8').includes(configToken)) {
            fs.rmSync(config);
        }
    });
