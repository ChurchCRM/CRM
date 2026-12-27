const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const skip = process.platform === 'win32' && 'fake shell binaries need a POSIX shell';

function shipPlugins(app) {
    fs.mkdirSync(path.join(app, 'plugins', 'community'), { recursive: true });
    fs.writeFileSync(path.join(app, 'plugins', 'community', '.htaccess'), 'Require all denied\n');
    fs.writeFileSync(path.join(app, 'plugins', 'community', 'README.md'), 'shipped readme');
}

function fixture(t) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-persistence-'));
    t.after(() => fs.rmSync(root, { recursive: true, force: true }));
    const app = path.join(root, 'app');
    const data = path.join(root, 'data');
    const bin = path.join(root, 'bin');
    fs.mkdirSync(path.join(app, 'Include'), { recursive: true });
    fs.mkdirSync(data);
    fs.mkdirSync(bin);
    for (const kind of ['Person', 'Family', 'TaxSignatures']) {
        fs.mkdirSync(path.join(app, 'Images', kind), { recursive: true });
        fs.writeFileSync(path.join(app, 'Images', kind, '.htaccess'), 'Require all denied\n');
        fs.writeFileSync(path.join(app, 'Images', kind, '.gitkeep'), '');
    }
    shipPlugins(app);
    fs.writeFileSync(path.join(app, 'Include', 'Functions.php'), 'new application code');
    fs.writeFileSync(path.join(app, 'Include', 'LoadConfigs.php'), 'current bootstrap');
    fs.writeFileSync(path.join(bin, 'docker-php-entrypoint'), '#!/bin/sh\nprintf "%s\\n" "$@"\n', { mode: 0o755 });
    const script = fs.readFileSync(path.join(__dirname, '../../docker/apache/persistent-entrypoint.sh'), 'utf8')
        .replace('/var/www/html', app).replace('/var/lib/churchcrm', data);
    const run = (enabled = '1', env = {}) => spawnSync('sh', ['-c', script, 'entrypoint', 'apache2-foreground'], {
        encoding: 'utf8', env: { ...process.env, PATH: `${bin}:${process.env.PATH}`, CHURCHCRM_PERSISTENT_DATA: enabled, CHURCHCRM_TELEMETRY_STATE_DIR: data, ...env },
    });
    return { app, data, run };
}

test('fresh setup writes config and photos to disk across container replacement', { skip }, (t) => {
    const { app, data, run } = fixture(t);
    assert.equal(run().status, 0);
    assert.equal(fs.existsSync(path.join(app, 'Include', 'Config.php')), false);
    fs.writeFileSync(path.join(app, 'Include', 'Config.php'), '<?php // wizard config');
    fs.writeFileSync(path.join(app, 'Images', 'Person', 'photo.jpg'), 'person photo');
    fs.writeFileSync(path.join(app, 'Images', 'Family', 'photo.jpg'), 'family photo');
    fs.writeFileSync(path.join(app, 'Images', 'church-logo.png'), 'church logo');
    fs.writeFileSync(path.join(app, 'Images', 'church-letterhead.png'), 'letterhead');
    fs.writeFileSync(path.join(app, 'Images', 'TaxSignatures', 'sig.png'), 'signature');
    fs.mkdirSync(path.join(app, 'plugins', 'community', 'demo'));
    fs.writeFileSync(path.join(app, 'plugins', 'community', 'demo', 'plugin.json'), 'plugin');
    for (const relative of ['Include/Config.php', 'Images/Person', 'Images/Family', 'Images/church-logo.png', 'Images/church-letterhead.png', 'Images/TaxSignatures', 'plugins/community']) {
        fs.unlinkSync(path.join(app, relative));
    }
    shipPlugins(app);
    for (const kind of ['Person', 'Family', 'TaxSignatures']) {
        fs.mkdirSync(path.join(app, 'Images', kind));
        fs.writeFileSync(path.join(app, 'Images', kind, '.htaccess'), 'Require all denied\n# refreshed');
    }
    assert.equal(run().status, 0);
    assert.equal(fs.readFileSync(path.join(data, 'Config.php'), 'utf8'), '<?php // wizard config');
    assert.equal(fs.readFileSync(path.join(app, 'Images/Person/photo.jpg'), 'utf8'), 'person photo');
    assert.equal(fs.readFileSync(path.join(app, 'Images/Family/photo.jpg'), 'utf8'), 'family photo');
    assert.equal(fs.readFileSync(path.join(app, 'Images/church-logo.png'), 'utf8'), 'church logo');
    assert.equal(fs.readFileSync(path.join(app, 'Images/church-letterhead.png'), 'utf8'), 'letterhead');
    assert.equal(fs.readFileSync(path.join(app, 'Images/TaxSignatures/sig.png'), 'utf8'), 'signature');
    assert.equal(fs.readFileSync(path.join(app, 'plugins/community/demo/plugin.json'), 'utf8'), 'plugin');
    assert.match(fs.readFileSync(path.join(data, 'Person/.htaccess'), 'utf8'), /refreshed/);
    assert.equal(fs.readFileSync(path.join(app, 'Include/Functions.php'), 'utf8'), 'new application code');
    assert.equal(fs.realpathSync(path.join(data, 'LoadConfigs.php')), fs.realpathSync(path.join(app, 'Include/LoadConfigs.php')));
    assert.equal(run().status, 0);
});

test('default startup leaves existing installations alone and forwards the command', { skip }, (t) => {
    const { app, run } = fixture(t);
    fs.writeFileSync(path.join(app, 'Include/Config.php'), 'existing config');
    const result = run('0');
    assert.equal(result.status, 0);
    assert.equal(result.stdout, 'apache2-foreground\n');
    assert.equal(fs.lstatSync(path.join(app, 'Include/Config.php')).isSymbolicLink(), false);
});

test('opt-in refuses to overwrite an existing configuration', { skip }, (t) => {
    const { app, run } = fixture(t);
    fs.writeFileSync(path.join(app, 'Include/Config.php'), 'existing config');
    assert.notEqual(run().status, 0);
    assert.equal(fs.readFileSync(path.join(app, 'Include/Config.php'), 'utf8'), 'existing config');
});

test('opt-in refuses to discard existing photos', { skip }, (t) => {
    const { app, run } = fixture(t);
    fs.writeFileSync(path.join(app, 'Images/Person/photo.jpg'), 'existing photo');
    assert.notEqual(run().status, 0);
    assert.equal(fs.readFileSync(path.join(app, 'Images/Person/photo.jpg'), 'utf8'), 'existing photo');
});

test('an unwritable persistent disk fails with an ownership instruction', { skip }, (t) => {
    if (process.getuid?.() === 0) {
        t.skip('root bypasses filesystem write permissions');
        return;
    }
    const { data, run } = fixture(t);
    fs.chmodSync(data, 0o555);
    const result = run();
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /writable by UID 33/);
});

test('photo directories without shipped access rules remain private', { skip }, (t) => {
    const { app, data, run } = fixture(t);
    for (const kind of ['Person', 'Family']) {
        fs.unlinkSync(path.join(app, 'Images', kind, '.htaccess'));
    }
    assert.equal(run().status, 0);
    for (const kind of ['Person', 'Family']) {
        assert.equal(fs.readFileSync(path.join(data, kind, '.htaccess'), 'utf8'), 'Require all denied\n');
    }
});

test('environment configuration is written with the setup wizard escaping', { skip }, (t) => {
    if (spawnSync('php', ['-v']).error) {
        t.skip('php is not installed');
        return;
    }
    const { app, data, run } = fixture(t);
    fs.copyFileSync(path.join(__dirname, '../../src/Include/Config.php.example'), path.join(app, 'Include/Config.php.example'));
    const env = {
        CHURCHCRM_DB_HOST: 'db', CHURCHCRM_DB_NAME: 'crm', CHURCHCRM_DB_USER: 'crm',
        CHURCHCRM_DB_PASSWORD: "it's\\secret", CHURCHCRM_URL: 'https://crm.example.org/',
    };
    assert.equal(run('1', env).status, 0);
    assert.equal(run('1', env).status, 0);
    const config = fs.readFileSync(path.join(data, 'Config.php'), 'utf8');
    assert.ok(config.includes("$sPASSWORD = 'it\\'s\\\\secret';"));
    assert.ok(config.includes("$URL[0] = 'https://crm.example.org/';"));
    assert.equal(fs.statSync(path.join(data, 'Config.php')).mode & 0o777, 0o600);

    const unpersisted = fixture(t);
    fs.copyFileSync(path.join(__dirname, '../../src/Include/Config.php.example'), path.join(unpersisted.app, 'Include/Config.php.example'));
    assert.equal(unpersisted.run('0', env).status, 0);
    assert.ok(fs.readFileSync(path.join(unpersisted.app, 'Include/Config.php'), 'utf8').includes("$sDATABASE = 'crm';"));
});

test('environment configuration requires the full database connection', { skip }, (t) => {
    const { run } = fixture(t);
    const result = run('0', { CHURCHCRM_DB_HOST: 'db' });
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /CHURCHCRM_DB_NAME/);
});

test('a URL without a trailing slash is completed instead of failing on the first request', { skip }, (t) => {
    if (spawnSync('php', ['-v']).error) {
        t.skip('php is not installed');
        return;
    }
    const { app, run } = fixture(t);
    fs.copyFileSync(path.join(__dirname, '../../src/Include/Config.php.example'), path.join(app, 'Include/Config.php.example'));
    const result = run('0', {
        CHURCHCRM_DB_HOST: 'db', CHURCHCRM_DB_NAME: 'crm', CHURCHCRM_DB_USER: 'crm',
        CHURCHCRM_DB_PASSWORD: 'secret', CHURCHCRM_URL: 'https://crm.example.org',
    });
    assert.equal(result.status, 0, result.stderr);
    assert.ok(fs.readFileSync(path.join(app, 'Include/Config.php'), 'utf8').includes("$URL[0] = 'https://crm.example.org/';"));
});

test('values ConfigLoader rejects stop the container at start and name the variable', { skip }, (t) => {
    const { run } = fixture(t);
    const base = {
        CHURCHCRM_DB_HOST: 'db', CHURCHCRM_DB_NAME: 'crm', CHURCHCRM_DB_USER: 'crm',
        CHURCHCRM_DB_PASSWORD: 'secret', CHURCHCRM_URL: 'https://crm.example.org/',
    };
    const rejected = [
        ['CHURCHCRM_DB_HOST', 'db:3306'],
        ['CHURCHCRM_DB_PORT', 'abc'],
        ['CHURCHCRM_DB_PORT', '70000'],
        ['CHURCHCRM_DB_NAME', 'crm;drop'],
        ['CHURCHCRM_DB_USER', 'crm user'],
        ['CHURCHCRM_URL', 'ftp://crm.example.org'],
        ['CHURCHCRM_URL', 'https://crm.example.org/churchcrm/'],
    ];
    for (const [name, value] of rejected) {
        const result = run('0', { ...base, [name]: value });
        assert.notEqual(result.status, 0, `${name}=${value} should be rejected`);
        assert.match(result.stderr, /^ChurchCRM: /, `${name}=${value} should explain the failure`);
        assert.ok(result.stderr.includes(name), `${name}=${value} should name the variable`);
    }
});

test('a Kubernetes tcp:// service-link port names the variable and the fix', { skip }, (t) => {
    const { run } = fixture(t);
    const result = run('0', {
        CHURCHCRM_DB_HOST: 'churchcrm-db', CHURCHCRM_DB_NAME: 'crm', CHURCHCRM_DB_USER: 'crm',
        CHURCHCRM_DB_PASSWORD: 'secret', CHURCHCRM_URL: 'https://crm.example.org/',
        CHURCHCRM_DB_PORT: 'tcp://10.96.0.12:3306',
    });
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /CHURCHCRM_DB_PORT/);
    assert.match(result.stderr, /3306/);
});

test('a restored church logo moves to the persistent disk', { skip }, (t) => {
    const { app, data, run } = fixture(t);
    assert.equal(run().status, 0);
    fs.unlinkSync(path.join(app, 'Images/church-logo.png'));
    fs.writeFileSync(path.join(app, 'Images/church-logo.png'), 'restored logo');
    assert.equal(run().status, 0);
    assert.equal(fs.lstatSync(path.join(app, 'Images/church-logo.png')).isSymbolicLink(), true);
    assert.equal(fs.readFileSync(path.join(data, 'church-logo.png'), 'utf8'), 'restored logo');
});

test('custom portal themes on the disk are linked beside the shipped themes', { skip }, (t) => {
    const { app, data, run } = fixture(t);
    fs.mkdirSync(path.join(app, 'Include', 'themes', 'default'), { recursive: true });
    fs.mkdirSync(path.join(data, 'themes', 'parish'), { recursive: true });
    fs.writeFileSync(path.join(data, 'themes', 'parish', 'theme.css'), 'custom');
    assert.equal(run().status, 0);
    assert.equal(fs.readFileSync(path.join(app, 'Include/themes/parish/theme.css'), 'utf8'), 'custom');
    assert.equal(fs.lstatSync(path.join(app, 'Include/themes/default')).isSymbolicLink(), false);
    assert.equal(run().status, 0);
});

test('a theme removed from the disk loses its link and other links stay', { skip }, (t) => {
    const { app, data, run } = fixture(t);
    fs.mkdirSync(path.join(app, 'Include', 'themes'), { recursive: true });
    fs.mkdirSync(path.join(data, 'themes', 'parish'), { recursive: true });
    assert.equal(run().status, 0);
    fs.symlinkSync(path.join(app, 'missing'), path.join(app, 'Include', 'themes', 'unmanaged'));
    fs.rmSync(path.join(data, 'themes', 'parish'), { recursive: true });
    assert.equal(run().status, 0);
    assert.equal(fs.lstatSync(path.join(app, 'Include', 'themes', 'parish'), { throwIfNoEntry: false }), undefined);
    assert.ok(fs.lstatSync(path.join(app, 'Include', 'themes', 'unmanaged')).isSymbolicLink());
});

test('the signature folder links to the folder TaxSignatureService follows', () => {
    const service = fs.readFileSync(path.join(__dirname, '../../src/ChurchCRM/Service/TaxSignatureService.php'), 'utf8');
    const script = fs.readFileSync(path.join(__dirname, '../../docker/apache/persistent-entrypoint.sh'), 'utf8');
    const data = script.match(/^data=(\S+)$/m)[1];
    assert.match(script, /Images\/TaxSignatures:TaxSignatures/);
    assert.match(service, new RegExp(`CONTAINER_DIRECTORY = '${data}/TaxSignatures';`));
});

test('a custom theme named like a shipped theme is refused', { skip }, (t) => {
    const { app, data, run } = fixture(t);
    fs.mkdirSync(path.join(app, 'Include', 'themes', 'default'), { recursive: true });
    fs.mkdirSync(path.join(data, 'themes', 'default'), { recursive: true });
    assert.notEqual(run().status, 0);
});

test('the logo and letterhead live on the data disk without persistent-data mode', { skip }, (t) => {
    const { app, data, run } = fixture(t);
    fs.writeFileSync(path.join(app, 'Images', 'church-logo.png'), 'church logo');
    assert.equal(run('0').status, 0);
    assert.equal(fs.readFileSync(path.join(data, 'church-logo.png'), 'utf8'), 'church logo');
    fs.writeFileSync(path.join(app, 'Images', 'church-letterhead.png'), 'letterhead');
    assert.equal(fs.readFileSync(path.join(data, 'church-letterhead.png'), 'utf8'), 'letterhead');
    for (const file of ['church-logo.png', 'church-letterhead.png']) {
        fs.unlinkSync(path.join(app, 'Images', file));
    }
    assert.equal(run('0').status, 0, 'a replaced container links the files already on the disk');
    assert.equal(fs.readFileSync(path.join(app, 'Images', 'church-logo.png'), 'utf8'), 'church logo');
    assert.equal(fs.readFileSync(path.join(app, 'Images', 'church-letterhead.png'), 'utf8'), 'letterhead');
    assert.equal(fs.lstatSync(path.join(app, 'Images', 'Person')).isSymbolicLink(), false, 'photo volumes stay as they are');
});

test('custom themes on the data disk are linked without persistent-data mode', { skip }, (t) => {
    const { app, data, run } = fixture(t);
    fs.mkdirSync(path.join(app, 'Include', 'themes', 'default'), { recursive: true });
    fs.mkdirSync(path.join(data, 'themes', 'parish'), { recursive: true });
    fs.writeFileSync(path.join(data, 'themes', 'parish', 'theme.css'), 'custom');
    assert.equal(run('0').status, 0);
    assert.equal(fs.readFileSync(path.join(app, 'Include', 'themes', 'parish', 'theme.css'), 'utf8'), 'custom');
    assert.equal(fs.lstatSync(path.join(app, 'Include', 'themes', 'default')).isSymbolicLink(), false);
});

test('startup keeps the persisted milestone record when an older copy exists', { skip }, (t) => {
    const { app, data, run } = fixture(t);
    fs.writeFileSync(path.join(app, 'Include', 'TelemetryMilestones.php'), '<?php\n// new_install\n');
    const stored = path.join(data, 'TelemetryMilestones.php');
    const claims = '<?php\n// new_install\n// setup_completed\n// start_fresh_pending\n';
    fs.writeFileSync(stored, claims);
    assert.equal(run('0').status, 0);
    assert.equal(fs.readFileSync(stored, 'utf8'), claims);
});

test('production startup copies legacy claims into an empty persistent disk', { skip }, (t) => {
    const { app, data, run } = fixture(t);
    fs.writeFileSync(path.join(app, 'Include', 'TelemetryMilestones.php'), '<?php\n// new_install\n');
    assert.equal(run('0').status, 0);
    assert.equal(fs.readFileSync(path.join(data, 'TelemetryMilestones.php'), 'utf8'), '<?php\n// new_install\n');
});

test('the Render adapter still links milestone state for an older base image', { skip }, (t) => {
    const { app, data, run } = fixture(t);
    const live = path.join(app, 'Include', 'TelemetryMilestones.php');
    const stored = path.join(data, 'TelemetryMilestones.php');
    fs.writeFileSync(live, '<?php\n// new_install\n');
    assert.equal(run('1', { CHURCHCRM_TELEMETRY_STATE_DIR: '' }).status, 0);
    assert.equal(fs.readlinkSync(live), stored);
    assert.equal(fs.readFileSync(stored, 'utf8'), '<?php\n// new_install\n');
});
