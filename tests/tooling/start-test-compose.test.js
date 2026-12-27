const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { startTestCompose } = require('../../scripts/ci/start-test-compose');

const args = ['-f', 'compose.yaml', '-f', 'override.yaml', '--profile', 'ci-new-system'];

function pathValue(env) {
    // Windows keeps this variable as Path. Spreading process.env copies that
    // key, so a case-sensitive PATH lookup on the copy is undefined there.
    const key = Object.keys(env).find(name => name.toLowerCase() === 'path');
    assert.ok(key, 'docker env is missing PATH');
    return env[key];
}

function assertAnonymousPull(options) {
    assert.equal(pathValue(options.env), pathValue(process.env));
    assert.equal(fs.readFileSync(path.join(options.env.DOCKER_CONFIG, 'config.json'), 'utf8'), '{"auths":{}}\n');
}

function mirrorOf(image) {
    return image.includes('/') ? `mirror.gcr.io/${image}` : `mirror.gcr.io/library/${image}`;
}

function simulate(dbImage, { failMirror = false, failHub = false, authFailure = false } = {}) {
    const calls = [];
    const waits = [];
    const run = (command, parameters, options) => {
        assert.equal(command, 'docker');
        calls.push(parameters);
        if (parameters.includes('config')) {
            assertAnonymousPull(options);
            return JSON.stringify({
                services: {
                    database: { image: dbImage },
                    mailserver: { image: 'axllent/mailpit:v1' },
                    webserver: { image: 'churchcrm/crm:php8-debian', build: { context: '.' } },
                },
            });
        }
        if (parameters[0] === 'pull' || parameters[0] === 'tag' || parameters[0] === 'up') {
            assertAnonymousPull(options);
        }
        const target = parameters[1];
        const failing = (failMirror && target === mirrorOf(dbImage)) || (failHub && target === dbImage);
        if (parameters[0] === 'pull' && failing) {
            const error = new Error('registry unavailable');
            if (authFailure) {
                error.stderr = 'Error response from daemon: unauthorized: incorrect username or password\n';
            } else {
                error.stderr = 'Error response from daemon: toomanyrequests: You have reached your unauthenticated pull rate limit\n';
            }
            throw error;
        }
    };
    const start = () => startTestCompose(args, run, async milliseconds => {
        waits.push(milliseconds);
    });
    return { calls, waits, start };
}

test('pulls docker hub images from the mirror and tags them for compose', async () => {
    const { calls, waits, start } = simulate('mysql:5.7');
    await start();
    assert.deepEqual(calls, [
        ['compose', ...args, 'config', '--format', 'json'],
        ['pull', 'mirror.gcr.io/library/mysql:5.7'],
        ['tag', 'mirror.gcr.io/library/mysql:5.7', 'mysql:5.7'],
        ['pull', 'mirror.gcr.io/axllent/mailpit:v1'],
        ['tag', 'mirror.gcr.io/axllent/mailpit:v1', 'axllent/mailpit:v1'],
        ['compose', ...args, 'up', '-d', '--pull', 'never'],
    ]);
    assert.deepEqual(waits, []);
});

test('leaves the stack stopped when the mirror and docker hub both refuse the image', async () => {
    const { calls, waits, start } = simulate('mariadb:11.8', { failMirror: true, failHub: true });
    await assert.rejects(start, /Failed to pull mariadb:11\.8 after 3 attempts/);
    assert.deepEqual(
        calls.filter(parameters => parameters[0] === 'pull'),
        [
            ...Array.from({ length: 3 }, () => ['pull', 'mirror.gcr.io/library/mariadb:11.8']),
            ...Array.from({ length: 3 }, () => ['pull', 'mariadb:11.8']),
        ],
    );
    assert.deepEqual(waits, [20000, 40000, 20000, 40000]);
    assert.equal(calls.some(parameters => parameters[0] === 'up'), false);
});

test('a rejected Docker Hub login fails the pull once', async () => {
    const { calls, waits, start } = simulate('mariadb:10.11', { failMirror: true, failHub: true, authFailure: true });
    await assert.rejects(start, /Docker Hub rejected the pull of mariadb:10\.11 \(Error response from daemon: unauthorized: incorrect username or password\)\. Stopping here keeps this failure from counting as another login attempt\./);
    assert.deepEqual(calls.filter(parameters => parameters[0] === 'pull'), [
        ['pull', 'mirror.gcr.io/library/mariadb:10.11'],
        ['pull', 'mariadb:10.11'],
    ]);
    assert.deepEqual(waits, []);
    assert.equal(calls.some(parameters => parameters[0] === 'up'), false);
});
