const assert = require('node:assert/strict');
const { test } = require('node:test');
const {
    CONTAINER,
    HOST_PORT,
    PASSWORD,
    containerArgs,
    SERVER_FLAGS,
    imageFromArgv,
    startServiceDatabase,
    stopServiceDatabase,
} = require('../../scripts/ci/start-service-database');

test('mysql and mariadb containers publish the integration port', () => {
    const mysql = containerArgs('mysql:8.4');
    assert.deepEqual(mysql.slice(-(SERVER_FLAGS.length + 1)), ['mysql:8.4', ...SERVER_FLAGS]);
    assert.ok(mysql.includes(`127.0.0.1:${HOST_PORT}:${HOST_PORT}`));
    assert.ok(mysql.includes(`MYSQL_ROOT_PASSWORD=${PASSWORD}`));
    assert.ok(mysql.includes('mysqladmin ping -h127.0.0.1 -uroot -pphp-test-password --silent'));

    const mariadb = containerArgs('public.ecr.aws/docker/library/mariadb:11.8');
    assert.deepEqual(mariadb.slice(-(SERVER_FLAGS.length + 1)), ['public.ecr.aws/docker/library/mariadb:11.8', ...SERVER_FLAGS]);
    assert.ok(mariadb.includes(`MARIADB_ROOT_PASSWORD=${PASSWORD}`));
    assert.ok(mariadb.includes('mariadb-admin ping -h127.0.0.1 -uroot -pphp-test-password --silent'));
    assert.throws(() => containerArgs('postgres:17'), /not a mysql or mariadb image/);
});

test('starts the database after one anonymous pull and waits until it is healthy', async () => {
    const calls = [];
    const health = ['starting', 'healthy'];
    const run = (command, parameters, options) => {
        calls.push(parameters);
        assert.equal(command, 'docker');
        if (parameters[0] === 'pull') {
            assert.equal(options.env.DOCKER_CONFIG.length > 0, true);
            return '';
        }
        if (parameters[0] === 'inspect') {
            return `${health.shift()}\n`;
        }
    };
    const waits = [];
    await startServiceDatabase('mariadb:10.11', run, async milliseconds => {
        waits.push(milliseconds);
    });
    assert.deepEqual(calls.map(parameters => parameters[0]), ['pull', 'tag', 'rm', 'run', 'inspect', 'inspect']);
    assert.deepEqual(calls[0], ['pull', 'mirror.gcr.io/library/mariadb:10.11']);
    assert.deepEqual(calls[1], ['tag', 'mirror.gcr.io/library/mariadb:10.11', 'mariadb:10.11']);
    assert.deepEqual(calls[2], ['rm', '-f', CONTAINER]);
    assert.deepEqual(calls[3].slice(0, 4), ['run', '-d', '--name', CONTAINER]);
    assert.deepEqual(waits, [2000]);

    const mysqlCalls = [];
    const mysqlHealth = ['healthy'];
    await startServiceDatabase('mysql:8.4', (command, parameters) => {
        mysqlCalls.push(parameters);
        assert.equal(command, 'docker');
        if (parameters[0] === 'inspect') {
            return `${mysqlHealth.shift()}\n`;
        }
        return '';
    }, async () => {});
    assert.deepEqual(mysqlCalls.map(parameters => parameters[0]), ['pull', 'tag', 'rm', 'run', 'inspect', 'exec']);
    assert.deepEqual(mysqlCalls[5], ['exec', CONTAINER, 'mysql', '-h127.0.0.1', '-uroot', `-p${PASSWORD}`, '-e', 'ALTER INSTANCE DISABLE INNODB REDO_LOG']);
});

test('a rejected pull does not start the container', async () => {
    const calls = [];
    const run = (_command, parameters) => {
        calls.push(parameters);
        if (parameters[0] === 'pull') {
            const error = new Error('pull failed');
            error.stderr = 'unauthorized: incorrect username or password\n';
            throw error;
        }
    };
    await assert.rejects(
        () => startServiceDatabase('mysql:8.4', run, async () => {}),
        /Docker Hub rejected the pull of mysql:8\.4/,
    );
    assert.deepEqual(calls.map(parameters => parameters[0]), ['pull', 'pull']);
    assert.deepEqual(calls[0], ['pull', 'mirror.gcr.io/library/mysql:8.4']);
    assert.deepEqual(calls[1], ['pull', 'mysql:8.4']);
});

test('an unhealthy database fails after its logs are printed', async () => {
    const calls = [];
    const run = (_command, parameters) => {
        calls.push(parameters[0]);
        if (parameters[0] === 'pull') {
            return '';
        }
        if (parameters[0] === 'inspect') {
            return 'unhealthy\n';
        }
    };
    await assert.rejects(
        () => startServiceDatabase('mysql:8.4', run, async () => {}),
        new RegExp(`${CONTAINER} is unhealthy`),
    );
    assert.deepEqual(calls, ['pull', 'tag', 'rm', 'run', 'inspect', 'logs']);
});

test('--stop removes the database container and ignores a missing one', () => {
    const calls = [];
    stopServiceDatabase((_command, parameters) => {
        calls.push(parameters);
        const error = new Error('missing');
        error.stderr = 'Error: No such container: churchcrm-ci-database\n';
        throw error;
    });
    assert.deepEqual(calls, [['rm', '-f', CONTAINER]]);
});

test('the image flag is required unless the command stops the container', () => {
    assert.equal(imageFromArgv(['node', 'start-service-database.js', '--image', 'mysql:8.4']), 'mysql:8.4');
    assert.equal(imageFromArgv(['node', 'start-service-database.js', '--stop']), '');
    assert.throws(() => imageFromArgv(['node', 'start-service-database.js', '--image']), /usage:/);
});
