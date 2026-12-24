const assert = require('node:assert/strict');
const { test } = require('node:test');
const { dockerHubMirror, isPullAuthFailure, pullPublicImage } = require('../../scripts/ci/docker-pull');

test('a rejected login is an auth failure and a pull-rate limit is not', () => {
    assert.equal(isPullAuthFailure(new Error('unauthorized: incorrect username or password')), true);
    assert.equal(isPullAuthFailure(new Error('toomanyrequests: too many failed login attempts for username or IP address')), true);
    assert.equal(isPullAuthFailure(new Error('authentication required - incorrect username or password')), true);
    assert.equal(isPullAuthFailure(new Error('toomanyrequests: You have reached your pull rate limit')), false);
    assert.equal(isPullAuthFailure(new Error('toomanyrequests: You have reached your unauthenticated pull rate limit')), false);
    assert.equal(isPullAuthFailure(new Error('registry unavailable')), false);
});

test('docker hub names map onto the google mirror', () => {
    assert.equal(dockerHubMirror('mariadb:10.11'), 'mirror.gcr.io/library/mariadb:10.11');
    assert.equal(dockerHubMirror('axllent/mailpit:v1'), 'mirror.gcr.io/axllent/mailpit:v1');
    assert.equal(dockerHubMirror('ghcr.io/churchcrm/crm:php8-debian'), '');
    assert.equal(dockerHubMirror('public.ecr.aws/docker/library/mariadb:11.8'), '');
    assert.equal(dockerHubMirror('localhost:5000/mariadb:10.11'), '');
});

test('a docker hub image is pulled from the mirror and tagged', async () => {
    const calls = [];
    const run = (_command, parameters) => {
        calls.push(parameters);
        return '';
    };
    await pullPublicImage('mariadb:10.11', run, async () => {}, '/tmp/unused');
    assert.deepEqual(calls, [
        ['pull', 'mirror.gcr.io/library/mariadb:10.11'],
        ['tag', 'mirror.gcr.io/library/mariadb:10.11', 'mariadb:10.11'],
    ]);
});

test('a mirror rate limit retries, then falls back to docker hub and retries there', async () => {
    const calls = [];
    const waits = [];
    let mirrorAttempts = 0;
    const run = (_command, parameters) => {
        calls.push(parameters);
        if (parameters[1] === 'mirror.gcr.io/library/mysql:5.7') {
            mirrorAttempts += 1;
            const error = new Error('pull failed');
            error.stderr = 'Error response from daemon: toomanyrequests: You have reached your unauthenticated pull rate limit\n';
            throw error;
        }
        if (parameters[0] === 'pull' && calls.filter(entry => entry[1] === 'mysql:5.7').length < 3) {
            const error = new Error('pull failed');
            error.stderr = 'Error response from daemon: toomanyrequests: You have reached your unauthenticated pull rate limit\n';
            throw error;
        }
        return '';
    };
    await pullPublicImage('mysql:5.7', run, async milliseconds => {
        waits.push(milliseconds);
    }, '/tmp/unused');
    assert.equal(mirrorAttempts, 3);
    assert.deepEqual(calls.filter(parameters => parameters[1] === 'mysql:5.7'), [
        ['pull', 'mysql:5.7'],
        ['pull', 'mysql:5.7'],
        ['pull', 'mysql:5.7'],
    ]);
    assert.deepEqual(waits, [20000, 40000, 20000, 40000]);
});

test('an auth failure does not retry the pull', async () => {
    const calls = [];
    const run = (_command, parameters) => {
        calls.push(parameters);
        const error = new Error('pull failed');
        error.stderr = 'Head "https://registry-1.docker.io/v2/library/mysql/manifests/5.7": unauthorized: incorrect username or password\n';
        throw error;
    };
    await assert.rejects(
        () => pullPublicImage('mysql:5.7', run, async () => {}, '/tmp/unused'),
        /Docker Hub rejected the pull of mysql:5\.7 \(Head "https:\/\/registry-1\.docker\.io\/v2\/library\/mysql\/manifests\/5\.7": unauthorized: incorrect username or password\)/,
    );
    assert.deepEqual(calls, [
        ['pull', 'mirror.gcr.io/library/mysql:5.7'],
        ['pull', 'mysql:5.7'],
    ]);
});

test('an image that already names a registry is pulled as given', async () => {
    const calls = [];
    const run = (_command, parameters) => {
        calls.push(parameters);
        return '';
    };
    await pullPublicImage('ghcr.io/churchcrm/crm:php8-debian', run, async () => {}, '/tmp/unused');
    assert.deepEqual(calls, [['pull', 'ghcr.io/churchcrm/crm:php8-debian']]);
});

function failing(stderr) {
    const error = new Error('pull failed');
    error.stderr = stderr;
    return error;
}

test('a mirror miss falls back to docker hub at once without waiting', async () => {
    const calls = [];
    const waits = [];
    const run = (_command, parameters) => {
        calls.push(parameters);
        if (parameters[1].startsWith('mirror.gcr.io/')) {
            throw failing('Error response from daemon: manifest for mirror.gcr.io/library/mysql:9.9 not found: manifest unknown\n');
        }
        return '';
    };
    await pullPublicImage('mysql:9.9', run, async milliseconds => waits.push(milliseconds), '/tmp/unused');
    assert.deepEqual(calls, [
        ['pull', 'mirror.gcr.io/library/mysql:9.9'],
        ['pull', 'mysql:9.9'],
    ]);
    assert.deepEqual(waits, []);
});

test('a mirror auth rejection falls back to docker hub once', async () => {
    const calls = [];
    const run = (_command, parameters) => {
        calls.push(parameters);
        if (parameters[1].startsWith('mirror.gcr.io/')) {
            throw failing('unauthorized: authentication required\n');
        }
        return '';
    };
    await pullPublicImage('mariadb:11.8', run, async () => {}, '/tmp/unused');
    assert.deepEqual(calls, [
        ['pull', 'mirror.gcr.io/library/mariadb:11.8'],
        ['pull', 'mariadb:11.8'],
    ]);
});

test('a transient mirror error still retries before the fallback', async () => {
    const calls = [];
    const waits = [];
    const run = (_command, parameters) => {
        calls.push(parameters);
        if (parameters[1].startsWith('mirror.gcr.io/') && calls.length < 3) {
            throw failing('net/http: TLS handshake timeout\n');
        }
        return '';
    };
    await pullPublicImage('mariadb:11.8', run, async milliseconds => waits.push(milliseconds), '/tmp/unused');
    assert.deepEqual(waits, [20000, 40000]);
    assert.deepEqual(calls.at(-1), ['tag', 'mirror.gcr.io/library/mariadb:11.8', 'mariadb:11.8']);
});
