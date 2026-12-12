const assert = require('node:assert/strict');
const { test } = require('node:test');
const { startTestCompose } = require('../../scripts/ci/start-test-compose');

const args = ['-f', 'compose.yaml', '-f', 'override.yaml', '--profile', 'ci-new-system'];

function simulate(failedPulls, dbImage) {
    const calls = [];
    const waits = [];
    const run = (command, parameters) => {
        assert.equal(command, 'docker');
        calls.push(parameters);
        if (parameters.includes('config')) {
            return JSON.stringify({
                services: {
                    database: { image: dbImage },
                    mailserver: { image: 'axllent/mailpit:v1' },
                    webserver: { image: 'churchcrm/crm:php8-debian', build: { context: '.' } },
                },
            });
        }
        if (parameters[0] === 'pull' && parameters[1] === dbImage && failedPulls-- > 0) {
            throw new Error('registry unavailable');
        }
    };
    const start = () => startTestCompose(args, run, async milliseconds => {
        waits.push(milliseconds);
    });
    return { calls, waits, start };
}

test('uses the resolved registry images and waits 20s then 40s before retrying', async () => {
    const { calls, waits, start } = simulate(2, 'mysql:5.7');
    await start();
    assert.deepEqual(calls, [
        ['compose', ...args, 'config', '--format', 'json'],
        ['pull', 'mysql:5.7'],
        ['pull', 'mysql:5.7'],
        ['pull', 'mysql:5.7'],
        ['pull', 'axllent/mailpit:v1'],
        ['compose', ...args, 'up', '-d', '--pull', 'never'],
    ]);
    assert.deepEqual(waits, [20000, 40000]);
});

test('leaves the stack stopped when the third pull fails', async () => {
    const { calls, waits, start } = simulate(3, 'mariadb:11.8');
    await assert.rejects(start, /Failed to pull mariadb:11\.8 after 3 attempts/);
    assert.deepEqual(calls.slice(1), Array.from({ length: 3 }, () => ['pull', 'mariadb:11.8']));
    assert.deepEqual(waits, [20000, 40000]);
});
