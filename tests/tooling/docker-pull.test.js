const assert = require('node:assert/strict');
const { test } = require('node:test');
const { isPullAuthFailure, pullPublicImage } = require('../../scripts/ci/docker-pull');

test('a rejected login is an auth failure and a pull-rate limit is not', () => {
    assert.equal(isPullAuthFailure(new Error('unauthorized: incorrect username or password')), true);
    assert.equal(isPullAuthFailure(new Error('toomanyrequests: too many failed login attempts for username or IP address')), true);
    assert.equal(isPullAuthFailure(new Error('authentication required - incorrect username or password')), true);
    assert.equal(isPullAuthFailure(new Error('toomanyrequests: You have reached your pull rate limit')), false);
    assert.equal(isPullAuthFailure(new Error('registry unavailable')), false);
});

test('an auth failure does not retry the pull', async () => {
    const calls = [];
    const run = (command, parameters) => {
        calls.push([command, parameters]);
        const error = new Error('pull failed');
        error.stderr = 'Head "https://registry-1.docker.io/v2/library/mysql/manifests/5.7": unauthorized: incorrect username or password\n';
        throw error;
    };
    await assert.rejects(
        () => pullPublicImage('mysql:5.7', run, async () => {}, '/tmp/unused'),
        /Docker Hub rejected the pull of mysql:5\.7 \(Head "https:\/\/registry-1\.docker\.io\/v2\/library\/mysql\/manifests\/5\.7": unauthorized: incorrect username or password\)/,
    );
    assert.deepEqual(calls, [['docker', ['pull', 'mysql:5.7']]]);
});
