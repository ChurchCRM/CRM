#!/usr/bin/env node

/**
 * Run docker/production/compose.yaml with a local Apache image, replace the web
 * container, and check that Include/Config.php comes from the environment and the
 * setup wizard stays closed. The health check only waits for Apache, so an image
 * built from an older release fixture, whose app cannot boot on the current PHP,
 * still proves the configuration path.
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
fs.writeFileSync(path.join(directory, 'image.yaml'), [
    'services:',
    '  web:',
    `    image: ${JSON.stringify(image)}`,
    '    pull_policy: never',
    '    healthcheck:',
    '      test: ["CMD", "curl", "-sS", "-o", "/dev/null", "http://127.0.0.1:8080/setup/"]',
    '',
].join('\n'));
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

// A replaced container drops pooled keep-alive sockets and needs a moment on the published port.
async function request(url) {
    for (let attempt = 1; ; attempt++) {
        try {
            return await fetch(url, { redirect: 'manual' });
        } catch (error) {
            if (attempt === 10) {
                throw error;
            }
            await new Promise((resolve) => setTimeout(resolve, 1000));
        }
    }
}

async function assertSetupClosed(label) {
    compose('exec', '-T', 'web', 'test', '-s', '/var/www/html/Include/Config.php');
    for (const page of ['setup/', '']) {
        const response = await request(base + page);
        const location = response.headers.get('location') || '';
        if (location.includes('/setup') || (page === 'setup/' && response.status === 200)) {
            throw new Error(`${label}: GET /${page} answered ${response.status} ${location}; the setup wizard is open`);
        }
        console.log(`${label}: GET /${page} answered ${response.status} ${location}`);
    }
}

async function main() {
    compose('up', '-d', '--wait', '--wait-timeout', '180');
    await assertSetupClosed('first start');
    const before = compose('ps', '-q', 'web');
    compose('up', '-d', '--force-recreate', '--wait', '--wait-timeout', '180', 'web');
    const after = compose('ps', '-q', 'web');
    if (!after || after === before) {
        throw new Error('the web container was not replaced');
    }
    await assertSetupClosed('after container replacement');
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
