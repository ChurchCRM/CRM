#!/usr/bin/env node

/**
 * Run docker/production/compose.yaml with a local Apache image, replace the web
 * container, and check that the app is served and the setup wizard stays closed.
 * Usage: node tests/docker/test-production-compose.js IMAGE [HOST_PORT]
 */

const { spawnSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const image = process.argv[2];
const port = process.argv[3] || '18080';
if (!image) {
    console.error('Usage: tests/docker/test-production-compose.js IMAGE [HOST_PORT]');
    process.exit(1);
}

const project = process.env.COMPOSE_PROJECT_NAME || `churchcrm-compose-check-${process.pid}`;
const base = `http://127.0.0.1:${port}/`;
const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-production-compose-'));
fs.copyFileSync(path.join(__dirname, '..', '..', 'docker', 'production', 'compose.yaml'), path.join(directory, 'compose.yaml'));
fs.writeFileSync(path.join(directory, 'image.yaml'), `services:\n  web:\n    image: ${JSON.stringify(image)}\n    pull_policy: never\n`);
fs.writeFileSync(path.join(directory, '.env'), [
    'CHURCHCRM_DB_NAME=churchcrm',
    'CHURCHCRM_DB_USER=churchcrm',
    'CHURCHCRM_DB_PASSWORD=compose-check-app',
    'CHURCHCRM_DB_ROOT_PASSWORD=compose-check-root',
    `CHURCHCRM_HTTP_ADDR=127.0.0.1:${port}`,
    `CHURCHCRM_URL=${base}`,
    '',
].join('\n'));

function compose(...args) {
    const result = spawnSync('docker', ['compose', '-p', project, '-f', 'compose.yaml', '-f', 'image.yaml', ...args], {
        cwd: directory, encoding: 'utf8',
    });
    if (result.error || result.status !== 0) {
        throw new Error(`docker compose ${args.join(' ')} failed\n${result.stderr || result.error?.message || ''}`);
    }
    return result.stdout.trim();
}

async function assertInstalled(label) {
    const setup = await fetch(`${base}setup/`, { redirect: 'manual' });
    const location = setup.headers.get('location') || '';
    if (setup.status < 300 || setup.status > 399 || location.includes('/setup')) {
        throw new Error(`${label}: GET /setup/ answered ${setup.status} ${location}; the setup wizard is open`);
    }
    const app = await fetch(base);
    if (app.status !== 200 || new URL(app.url).pathname.startsWith('/setup')) {
        throw new Error(`${label}: GET / ended at ${app.status} ${app.url}`);
    }
    console.log(`${label}: app served at ${new URL(app.url).pathname}, setup closed`);
}

async function main() {
    compose('up', '-d', '--wait', '--wait-timeout', '180');
    await assertInstalled('first start');
    const before = compose('ps', '-q', 'web');
    compose('up', '-d', '--force-recreate', '--wait', '--wait-timeout', '180', 'web');
    const after = compose('ps', '-q', 'web');
    if (!after || after === before) {
        throw new Error('the web container was not replaced');
    }
    await assertInstalled('after container replacement');
}

main().then(() => 0, (error) => {
    console.error(error.message);
    try {
        console.error(compose('logs', '--no-color', '--tail', '50', 'web'));
    } catch (logError) {
        console.error(logError.message);
    }
    return 1;
}).then((code) => {
    try {
        compose('down', '-v');
    } catch (error) {
        console.error(error.message);
        code = 1;
    }
    fs.rmSync(directory, { recursive: true, force: true });
    process.exit(code);
});
