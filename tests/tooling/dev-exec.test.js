const { test } = require('node:test');
const assert = require('node:assert/strict');
const { buildArgs } = require('../../scripts/dev/dev-exec.js');

test('runs the npm script in the dev webserver as the host user', () => {
    const args = buildArgs('build', { uid: 1000, gid: 1000, tty: false, ci: true });
    assert.deepEqual(args.slice(0, 6), ['compose', '-f', 'docker/docker-compose.dev.yaml', 'exec', '-T', '--user']);
    assert.ok(args.includes('1000:1000'));
    assert.ok(args.includes('HOME=/tmp/host-user'));
    assert.ok(args.includes('TMPDIR=/tmp/host-user/tmp'));
    assert.match(args.at(-1), /cd \/home\/ChurchCRM && npm ci && npm run build$/);
    assert.doesNotMatch(args.join(' '), /\/root\/\.nvm/);
});

test('keeps the terminal attached for watch and skips --user without a uid', () => {
    const args = buildArgs('build:webpack:watch', { uid: undefined, gid: undefined, tty: true, ci: false });
    assert.ok(!args.includes('-T'));
    assert.ok(!args.includes('--user'));
    assert.match(args.at(-1), /&& npm run build:webpack:watch$/);
});

test('rejects a missing script name', () => {
    assert.throws(() => buildArgs(undefined, { tty: false }), /Usage/);
});
