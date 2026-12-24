#!/usr/bin/env node

const { execFileSync } = require('node:child_process');
const { setTimeout: delay } = require('node:timers/promises');
const { anonymousDockerConfig, removeDockerConfig, pullPublicImage, failureText } = require('./docker-pull');

// A service container is pulled before any job step runs, so it sends the
// hosted runner's Docker Hub login. This step pulls with an empty client
// config and publishes a fixed host port for the PHP integration DSN.
const CONTAINER = 'churchcrm-ci-database';
const PASSWORD = 'php-test-password';
const HOST_PORT = '3306';

function usage() {
    return 'usage: start-service-database.js --image <mysql|mariadb image> | --stop';
}

function engineOf(image) {
    const name = image.split('/').pop();
    if (name.startsWith('mariadb:')) {
        return 'mariadb';
    }
    if (name.startsWith('mysql:')) {
        return 'mysql';
    }
    throw new Error(`${usage()}; ${image} is not a mysql or mariadb image`);
}

// A throwaway CI database needs no binary log, doublewrite buffer,
// per-table tablespaces, or flush to disk on every commit. MySQL 8's
// transactional data dictionary also writes redo log records for every
// CREATE TABLE and ALTER TABLE, so startServiceDatabase disables InnoDB redo
// logging on MySQL after startup.
const SERVER_FLAGS = [
    '--skip-log-bin',
    '--innodb-flush-log-at-trx-commit=0',
    '--innodb-doublewrite=0',
    '--innodb-file-per-table=0',
];

function containerArgs(image) {
    const engine = engineOf(image);
    const env = engine === 'mariadb'
        ? [`MARIADB_ROOT_PASSWORD=${PASSWORD}`, 'MARIADB_ROOT_HOST=%']
        : [`MYSQL_ROOT_PASSWORD=${PASSWORD}`, 'MYSQL_ROOT_HOST=%'];
    const health = engine === 'mariadb'
        ? `mariadb-admin ping -h127.0.0.1 -uroot -p${PASSWORD} --silent`
        : `mysqladmin ping -h127.0.0.1 -uroot -p${PASSWORD} --silent`;
    return [
        'run', '-d', '--name', CONTAINER,
        '-p', `127.0.0.1:${HOST_PORT}:${HOST_PORT}`,
        ...env.flatMap(entry => ['-e', entry]),
        '--health-cmd', health,
        '--health-interval', '5s',
        '--health-timeout', '5s',
        '--health-retries', '30',
        image,
        ...SERVER_FLAGS,
    ];
}

function inspectHealth(run) {
    try {
        return run('docker', ['inspect', '--format', '{{.State.Health.Status}}', CONTAINER], {
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'pipe'],
        }).trim();
    } catch {
        return '';
    }
}

async function waitUntilHealthy(run, wait) {
    for (let attempt = 1; attempt <= 90; attempt++) {
        const status = inspectHealth(run);
        if (status === 'healthy') {
            return;
        }
        if (status === 'unhealthy') {
            try {
                run('docker', ['logs', CONTAINER], { stdio: 'inherit' });
            } catch (error) {
                console.error(failureText(error));
            }
            throw new Error(`${CONTAINER} is unhealthy`);
        }
        await wait(2000);
    }
    throw new Error(`${CONTAINER} did not become healthy`);
}

async function startServiceDatabase(image, run = execFileSync, wait = delay) {
    engineOf(image);
    const dockerConfig = anonymousDockerConfig();
    try {
        await pullPublicImage(image, run, wait, dockerConfig);
    } finally {
        removeDockerConfig(dockerConfig);
    }
    try {
        run('docker', ['rm', '-f', CONTAINER], { stdio: 'ignore' });
    } catch {
        // A clean runner has no previous container.
    }
    run('docker', containerArgs(image), { stdio: 'inherit' });
    await waitUntilHealthy(run, wait);
    if (engineOf(image) === 'mysql') {
        // MySQL 8's transactional data dictionary writes redo log records for
        // every DDL statement; disabling redo logging avoids those writes on a
        // throwaway CI instance.
        run('docker', ['exec', CONTAINER, 'mysql', '-h127.0.0.1', '-uroot', `-p${PASSWORD}`, '-e', 'ALTER INSTANCE DISABLE INNODB REDO_LOG'], { stdio: 'inherit' });
    }
}

function stopServiceDatabase(run = execFileSync) {
    try {
        run('docker', ['rm', '-f', CONTAINER], { stdio: 'inherit' });
    } catch (error) {
        console.error(failureText(error));
    }
}

function imageFromArgv(argv) {
    const index = argv.indexOf('--image');
    if (index === -1) {
        return '';
    }
    const image = argv[index + 1];
    if (!image || image.startsWith('--')) {
        throw new Error(usage());
    }
    return image;
}

if (require.main === module) {
    try {
        if (process.argv.includes('--stop')) {
            stopServiceDatabase();
            return;
        }
        const image = imageFromArgv(process.argv);
        if (!image) {
            throw new Error(usage());
        }
        const action = startServiceDatabase(image);
        Promise.resolve(action).catch(error => {
            console.error(error.message || usage());
            process.exitCode = 1;
        });
    } catch (error) {
        console.error(error.message || usage());
        process.exitCode = 1;
    }
}

module.exports = {
    SERVER_FLAGS,
    CONTAINER,
    PASSWORD,
    HOST_PORT,
    containerArgs,
    startServiceDatabase,
    stopServiceDatabase,
    imageFromArgv,
};
