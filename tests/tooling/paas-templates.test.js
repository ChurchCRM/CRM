const { describe, it } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const YAML = require('yaml');

// These templates configure ChurchCRM from the environment, so the public
// address never shows the setup wizard and no install starts with `changeme`.
const paas = path.join(__dirname, '..', '..', 'docker', 'paas');
const read = (file) => fs.readFileSync(path.join(paas, file), 'utf8');

function environment(service) {
    const env = service.environment;
    if (!Array.isArray(env)) {
        return env;
    }
    return Object.fromEntries(env.map((entry) => {
        const equals = entry.indexOf('=');
        return equals < 0 ? [entry, undefined] : [entry.slice(0, equals), entry.slice(equals + 1)];
    }));
}

const templates = [
    { platform: 'Coolify', file: 'coolify/churchcrm.yaml', app: 'churchcrm', db: 'mariadb', host: 'mariadb' },
    { platform: 'Dokploy', file: 'dokploy/docker-compose.yml', app: 'churchcrm', db: 'mariadb', host: 'mariadb' },
    { platform: 'CapRover', file: 'caprover/churchcrm.yml', app: '$$cap_appname', db: '$$cap_appname-db', host: 'srv-captain--$$cap_appname-db' },
];

describe('PaaS templates configured from the environment', () => {
    for (const { platform, file, app, db, host } of templates) {
        it(`${platform} passes the settings of its own database service`, () => {
            const services = YAML.parse(read(file)).services;
            const env = environment(services[app]);
            const database = environment(services[db]);
            assert.equal(env.CHURCHCRM_DB_HOST, host);
            assert.equal(env.CHURCHCRM_DB_NAME, database.MARIADB_DATABASE);
            assert.equal(env.CHURCHCRM_DB_USER, database.MARIADB_USER);
            assert.equal(env.CHURCHCRM_DB_PASSWORD, database.MARIADB_PASSWORD);
            assert.ok(env.CHURCHCRM_URL, 'CHURCHCRM_URL is set');
            assert.ok(env.CHURCHCRM_ADMIN_PASSWORD, 'CHURCHCRM_ADMIN_PASSWORD is set');
        });
    }

    it('Coolify routes to port 8080 but gives the app its public URL without the port', () => {
        const env = environment(YAML.parse(read('coolify/churchcrm.yaml')).services.churchcrm);
        assert.ok('SERVICE_URL_CHURCHCRM_8080' in env);
        // Coolify appends the port to the value of a port-suffixed URL variable.
        assert.equal(env.CHURCHCRM_URL, '${SERVICE_URL_CHURCHCRM}');
        assert.match(env.CHURCHCRM_ADMIN_PASSWORD, /^\$\{SERVICE_PASSWORD_[A-Z0-9]+\}$/);
    });

    it('Dokploy generates the Admin password and uses the https domain', () => {
        const toml = read('dokploy/template.toml');
        assert.match(toml, /^admin_password = "\$\{password:32\}"$/m);
        assert.match(toml, /^CHURCHCRM_ADMIN_PASSWORD = "\$\{admin_password\}"$/m);
        assert.match(toml, /^CHURCHCRM_URL = "https:\/\/\$\{main_domain\}\/"$/m);
    });

    it('CapRover generates the Admin password and uses the https app address', () => {
        const template = YAML.parse(read('caprover/churchcrm.yml'));
        const env = environment(template.services.$$cap_appname);
        const variable = template.caproverOneClickApp.variables.find((entry) => entry.id === env.CHURCHCRM_ADMIN_PASSWORD);
        assert.match(variable.defaultValue, /^\$\$cap_gen_random_hex\(\d+\)$/);
        assert.equal(env.CHURCHCRM_URL, 'https://$$cap_appname.$$cap_root_domain/');
    });
});