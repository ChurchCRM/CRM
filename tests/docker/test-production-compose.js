#!/usr/bin/env node

/**
 * Run docker/production/compose.yaml with a local Apache image, replace the web
 * container, and check that the setup wizard stays closed and that Include/Config.php
 * passes the app's own validation and opens the database. The health check only
 * waits for Apache, and the config is checked without the bootstrap, so an image
 * built from an older release fixture, whose app cannot boot on the current PHP,
 * still proves the configuration path. With --serves-app the image must also
 * render the sign-in page, before and after the replacement.
 * Usage: node tests/docker/test-production-compose.js IMAGE [HOST_PORT] [--serves-app]
 */

const { spawnSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const servesApp = process.argv.includes('--serves-app');
const [image, port = '18080'] = process.argv.slice(2).filter((argument) => !argument.startsWith('--'));
if (!image) {
    console.error('Usage: tests/docker/test-production-compose.js IMAGE [HOST_PORT] [--serves-app]');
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
    '    environment: { CHURCHCRM_DISABLE_POSTHOG_TELEMETRY: "1" }',
    '    healthcheck:',
    '      test: ["CMD", "curl", "-sS", "-o", "/dev/null", "http://127.0.0.1:8080/setup/"]',
    '  scheduler:',
    `    image: ${JSON.stringify(image)}`,
    '    pull_policy: never',
    '    environment: { CHURCHCRM_DISABLE_POSTHOG_TELEMETRY: "1" }',
    '',
].join('\n'));
fs.writeFileSync(path.join(directory, '.env'), [
    'CHURCHCRM_VERSION=0.0.0',
    'CHURCHCRM_DB_NAME=churchcrm',
    'CHURCHCRM_DB_USER=churchcrm',
    'CHURCHCRM_DB_PASSWORD=compose-check-app',
    'CHURCHCRM_DB_ROOT_PASSWORD=compose-check-root',
    'CHURCHCRM_ADMIN_PASSWORD=Compose-Check-Admin-42',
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

// Load a copy beside an empty LoadConfigs.php so the app's validation runs without the bootstrap.
const checkConfig = `
require "/var/www/html/vendor/autoload.php";
$config = ChurchCRM\\Config\\ConfigLoader::loadFromConfigPhp($argv[1]);
new PDO("mysql:host=" . $config->getDbServerName() . ";port=" . $config->getDbServerPort() . ";dbname=" . $config->getDbName(),
    $config->getDbUser(), $config->getDbPassword(), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
echo $config->getUrls()[0];
`;

async function assertSetupClosed(label) {
    const url = compose('exec', '-T', 'web', 'sh', '-ec',
        'd=$(mktemp -d); cp /var/www/html/Include/Config.php "$d"; : > "$d/LoadConfigs.php"; php -r "$1" "$d/Config.php"',
        'sh', checkConfig);
    if (url !== base) {
        throw new Error(`${label}: Include/Config.php names ${url}, expected ${base}`);
    }
    console.log(`${label}: Include/Config.php is valid and opens the database`);
    for (const page of ['setup/', '']) {
        const response = await request(base + page);
        const location = response.headers.get('location') || '';
        if (location.includes('/setup') || (page === 'setup/' && response.status === 200)) {
            throw new Error(`${label}: GET /${page} answered ${response.status} ${location}; the setup wizard is open`);
        }
        if (servesApp && page === '' && response.status >= 500) {
            throw new Error(`${label}: GET / answered ${response.status}; the app does not serve its root`);
        }
        console.log(`${label}: GET /${page} answered ${response.status} ${location}`);
    }
    if (servesApp) {
        const signIn = await fetch(`${base}session/begin`);
        if (signIn.status !== 200 || !new URL(signIn.url).pathname.startsWith('/session')) {
            throw new Error(`${label}: the sign-in page answered ${signIn.status} at ${signIn.url}`);
        }
        console.log(`${label}: the sign-in page renders`);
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
