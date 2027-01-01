#!/usr/bin/env node

/**
 * Smoke-test a production image: non-root, no compiler, required extensions, then a live port.
 * Usage: node tests/docker/test-production-image.js IMAGE apache|fpm [--root-bootstrap]
 */

const { spawnSync } = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');

const image = process.argv[2];
const flavor = process.argv[3];
const rootBootstrap = process.argv[4] === '--root-bootstrap';
const ports = { apache: '8080', fpm: '9000' };

if (!image || !ports[flavor]) {
    console.error('Usage: tests/docker/test-production-image.js IMAGE apache|fpm');
    process.exit(1);
}

let container = '';

function removeContainer() {
    if (!container) {
        return;
    }
    const id = container;
    const removed = spawnSync('docker', ['rm', '-f', id], { encoding: 'utf8' });
    if (removed.error || removed.status !== 0) {
        console.error(`container left running: ${id}`);
        console.error(removed.stderr || removed.error?.message || '');
        return;
    }
    container = '';
}

function stop(code) {
    removeContainer();
    process.exit(code);
}

process.on('SIGINT', () => stop(130));
process.on('SIGTERM', () => stop(143));

function docker(args, options = {}) {
    const result = spawnSync('docker', args, { encoding: 'utf8', ...options });
    if (result.error) {
        console.error(result.error.message);
        stop(1);
    }
    return result;
}

const inspect = docker([
    'run', '--rm', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', image, 'sh', '-ec',
    `test "$(id -u)" ${rootBootstrap ? '-eq' : '-ne'} 0
for tool in gcc g++ make; do
  if command -v "$tool" >/dev/null 2>&1; then
    echo "build tool present: $tool" >&2
    exit 1
  fi
done
test ! -d /usr/include/linux
test ! -d /usr/local/include/php
test -f /var/www/html/.htaccess
test "$CHURCHCRM_INSTALL_SOURCE" = docker
test "$CHURCHCRM_CONTAINER" = 1
php -r 'exit((int) ini_get("expose_php"));'
test -f /var/www/html/vendor/autoload.php
test ! -e /var/www/html/apache/default.conf
test ! -e /var/www/html/Include/Config.php
php -r 'foreach (["bcmath", "curl", "exif", "gd", "gettext", "iconv", "intl", "mbstring", "Zend OPcache", "pdo_mysql", "xml", "zip"] as $extension) {
    if (!extension_loaded($extension)) { fwrite(STDERR, "Missing extension: $extension\\n"); exit(1); }
}
if (extension_loaded("xdebug")) { exit(1); }'`,
]);
if (inspect.status !== 0) {
    process.stderr.write(inspect.stderr || '');
    process.exit(inspect.status || 1);
}

const asWebUser = 'setpriv --reuid=33 --regid=33 --clear-groups';
const ownership = docker([
    'run', '--rm', '-u', '0', '--entrypoint', 'sh', image, '-ec',
    `test "$(stat -c %U:%G /var/www/html)" = root:root
test "$(stat -c %U:%G /var/www/html/index.php)" = root:root
test "$(stat -c %a /var/www/html/Images)" = 3775
${asWebUser} sh -ec '
if echo hacked >> /var/www/html/index.php 2>/dev/null; then echo "UID 33 overwrote index.php" >&2; exit 1; fi
if rm -f /var/www/html/index.php 2>/dev/null; then echo "UID 33 deleted index.php" >&2; exit 1; fi
test -f /var/www/html/index.php
echo x > /var/www/html/Include/Config.php
mkdir -p /var/www/html/Include/cache/routes
echo p > /var/www/html/Images/Person/t.jpg
echo f > /var/www/html/Images/Family/t.jpg
mkdir /var/www/html/plugins/community/demo
echo log > /var/www/html/logs/t.log
rm -f /var/www/html/Images/churchcrm-logo-ink-blue.svg
test ! -e /var/www/html/Images/churchcrm-logo-ink-blue.svg
'
setpriv --reuid=101 --regid=101 --clear-groups ls /var/www/html/Images >/dev/null
setpriv --reuid=101 --regid=101 --clear-groups cat /var/www/html/Images/churchcrm-logo-ink-blue-180x60.png >/dev/null`,
]);
if (ownership.status !== 0) {
    process.stderr.write(ownership.stderr || '');
    process.exit(ownership.status || 1);
}

if (flavor === 'apache') {
    const volume = `churchcrm-persistence-${process.pid}-${Date.now()}`;
    const created = docker(['volume', 'create', volume]);
    if (created.status !== 0) {
        process.stderr.write(created.stderr || '');
        process.exit(created.status || 1);
    }
    let result;
    try {
        if (rootBootstrap) {
            const prepared = docker(['run', '--rm', '--entrypoint', 'sh', '-u', '0',
                '-v', `${volume}:/var/lib/churchcrm`, image, '-ec',
                'chown 0:0 /var/lib/churchcrm; chmod 755 /var/lib/churchcrm']);
            if (prepared.status !== 0) {
                throw new Error(prepared.stderr || 'Could not prepare root-owned disk');
            }
        }
        const options = ['run', '--rm', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges',
            ...(rootBootstrap ? ['--cap-add', 'CHOWN', '--cap-add', 'SETUID', '--cap-add', 'SETGID', '--cap-add', 'DAC_OVERRIDE'] : []),
            '-e', 'CHURCHCRM_PERSISTENT_DATA=1', '-v', `${volume}:/var/lib/churchcrm`, image,
            ...(rootBootstrap ? ['setpriv', '--reuid=33', '--regid=33', '--clear-groups'] : []), 'sh', '-ec'];
        result = docker([...options, `
test ! -e Include/Config.php
test -L Include/Config.php
php -r 'file_put_contents("Include/Config.php", "<?php // persistent config");'
printf person > Images/Person/photo.jpg
printf family > Images/Family/photo.jpg
printf logo > Images/Church/church-logo.png
mkdir plugins/community/demo
printf plugin > plugins/community/demo/plugin.json
`]);
        if (result.status === 0) {
            result = docker([...options, `
test "$(cat Include/Config.php)" = '<?php // persistent config'
test "$(cat Images/Person/photo.jpg)" = person
test "$(cat Images/Family/photo.jpg)" = family
test "$(cat Images/Church/church-logo.png)" = logo
test "$(cat plugins/community/demo/plugin.json)" = plugin
grep -q FilesMatch plugins/community/.htaccess
test -f Include/LoadConfigs.php
test ! -L Include/LoadConfigs.php
test "$(readlink /var/lib/churchcrm/LoadConfigs.php)" = /var/www/html/Include/LoadConfigs.php
grep -q 'Require all denied' Images/Person/.htaccess
grep -q 'Require all denied' Images/Family/.htaccess
test "$(stat -c %a /var/lib/churchcrm/Config.php)" = 600
`]);
        }
    } finally {
        const removed = docker(['volume', 'rm', volume]);
        if (removed.status !== 0) {
            process.stderr.write(removed.stderr || '');
            process.exit(removed.status || 1);
        }
    }
    if (result.status !== 0) {
        process.stderr.write(result.stderr || '');
        process.exit(result.status || 1);
    }
}

if (flavor === 'apache' && !rootBootstrap) {
    // The Config.php persistence recipe in docker/production/compose.yaml.
    const configDir = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-config-'));
    const config = path.join(configDir, 'Config.php');
    let result;
    try {
        fs.writeFileSync(config, '<?php $mounted = true;\n');
        fs.chmodSync(config, 0o600);
        result = docker(['run', '--rm', '-u', '0', '--entrypoint', 'chown',
            '-v', `${configDir}:/config`, image, '33:33', '/config/Config.php']);
        if (result.status === 0) {
            result = docker(['run', '--rm', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges',
                '-v', `${config}:/var/www/html/Include/Config.php:ro`, image, 'sh', '-ec', `
test "$(stat -c %a Include/Config.php)" = 600
php -r 'require "Include/Config.php"; exit($mounted === true ? 0 : 1);'
`]);
        }
    } finally {
        fs.rmSync(configDir, { recursive: true, force: true });
    }
    if (result.status !== 0) {
        process.stderr.write(result.stderr || '');
        process.exit(result.status || 1);
    }
}

const started = docker([
    'run', '-d', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges', '-e', 'CHURCHCRM_DISABLE_POSTHOG_TELEMETRY=1',
    ...(rootBootstrap ? ['--cap-add', 'CHOWN', '--cap-add', 'SETUID', '--cap-add', 'SETGID', '--cap-add', 'DAC_OVERRIDE'] : []), image,
]);
if (started.status !== 0) {
    process.stderr.write(started.stderr || '');
    process.exit(started.status || 1);
}
container = started.stdout.trim();

const port = ports[flavor];
for (let attempt = 1; attempt <= 30; attempt++) {
    const open = docker([
        'exec', container, 'php', '-r',
        '$s = @fsockopen("127.0.0.1", (int)$argv[1]); if (!$s) { exit(1); } fclose($s);',
        port,
    ]);
    if (open.status === 0) {
        if (flavor === 'apache') {
            const http = docker([
                'exec', container, 'php', '-r',
                '$context = stream_context_create(["http" => ["follow_location" => 0, "ignore_errors" => true]]); file_get_contents("http://127.0.0.1:8080/", false, $context); if (!preg_match("~^HTTP/\\S+ (200|302|303) ~", $http_response_header[0] ?? "")) { exit(1); }',
            ]);
            if (http.status !== 0) {
                removeContainer();
                process.exit(http.status || 1);
            }
        }
        removeContainer();
        process.exit(0);
    }
    Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 1000);
}

const logs = docker(['logs', container]);
process.stderr.write(logs.stdout || '');
process.stderr.write(logs.stderr || '');
removeContainer();
process.exit(1);
