#!/usr/bin/env node
// Runs an npm script inside the dev container (docker/docker-compose.dev.yaml)
// as the host user, so node_modules, src/vendor and build output stay owned by
// you. The image has node, npm and Composer on PATH; the host needs only Docker.
//
//   node scripts/dev/dev-exec.js build            # npm ci && npm run build
//   node scripts/dev/dev-exec.js build:webpack:watch
//
// HOME and TMPDIR point at /tmp/host-user: Apache's fallback log lives in /tmp,
// and a copy created by the host uid would lock www-data out (fs.protected_regular).
'use strict';

const { spawnSync } = require('node:child_process');

function buildArgs(script, { uid, gid, tty, ci }) {
    if (!script) throw new Error('Usage: node scripts/dev/dev-exec.js <npm-script>');
    const npm = ci ? `npm ci && npm run ${script}` : `npm run ${script}`;
    const args = ['compose', '-f', 'docker/docker-compose.dev.yaml', 'exec'];
    if (!tty) args.push('-T');
    // Windows has no uid; Docker Desktop maps file ownership itself.
    if (uid !== undefined) args.push('--user', `${uid}:${gid}`);
    args.push('-e', 'HOME=/tmp/host-user', '-e', 'TMPDIR=/tmp/host-user/tmp', 'webserver', 'bash', '-c',
        `mkdir -p "$TMPDIR" && cd /home/ChurchCRM && ${npm}`);
    return args;
}

function main(argv) {
    const ci = argv.includes('--ci');
    const script = argv.find((a) => !a.startsWith('--'));
    const args = buildArgs(script, {
        uid: process.getuid?.(),
        gid: process.getgid?.(),
        tty: Boolean(process.stdin.isTTY && process.stdout.isTTY),
        ci,
    });
    const result = spawnSync('docker', args, { stdio: 'inherit' });
    if (result.error) {
        console.error(`docker failed to start: ${result.error.message}`);
        return 1;
    }
    return result.status ?? 1;
}

if (require.main === module) {
    try {
        process.exit(main(process.argv.slice(2)));
    } catch (err) {
        console.error(err.message);
        process.exit(2);
    }
}

module.exports = { buildArgs };
