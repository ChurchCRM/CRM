const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const docker = path.join(__dirname, '../../docker');
const flag = 'CHURCHCRM_DISABLE_POSTHOG_TELEMETRY';

function stages(file) {
    const text = fs.readFileSync(path.join(docker, file), 'utf8');
    return text.split(/^(?=FROM )/m).filter((s) => s.startsWith('FROM '));
}

for (const file of fs.readdirSync(docker).filter((f) => f.startsWith('Dockerfile.churchcrm-'))) {
    test(`${file}: ci, test and dev stages disable production telemetry, prod does not`, () => {
        const byName = new Map();
        for (const stage of stages(file)) {
            const [, parent, name] = /^FROM\s+(\S+)\s+AS\s+(\w+)/.exec(stage.split('\n')[0]);
            byName.set(name, { parent, sets: new RegExp(`^ENV ${flag}=1$`, 'm').test(stage) });
        }
        // A stage disables telemetry when it sets the flag itself or inherits
        // it from the stage it builds on (the apache chain is ci -> test -> dev).
        const disables = (name, seen = new Set()) => {
            const stage = byName.get(name);
            if (!stage || seen.has(name)) return false;
            seen.add(name);
            return stage.sets || disables(stage.parent, seen);
        };
        for (const name of byName.keys()) {
            if (name === 'ci' || name === 'test' || name === 'dev') {
                assert.ok(disables(name), `${file} stage ${name} must set or inherit ${flag}=1`);
            } else {
                assert.ok(!disables(name), `${file} stage ${name} must not set or inherit ${flag}`);
            }
        }
    });
}

test('every dev and test compose webserver disables production telemetry', () => {
    for (const file of ['docker-compose.yaml', 'docker-compose.dev.yaml', 'docker-compose.parallel.yaml']) {
        const text = fs.readFileSync(path.join(docker, file), 'utf8');
        const servers = text.split(/^  (?=webserver[\w-]*:)/m).slice(1);
        assert.ok(servers.length > 0, file);
        for (const block of servers) {
            const service = block.split('\n')[0];
            assert.ok(block.split(/^  \S/m)[0].includes(flag), `${file} ${service} must set ${flag}`);
        }
    }
});

test('every script that starts a production image disables production telemetry', () => {
    const folder = path.join(__dirname, '../docker');
    const scripts = { 'test-production-compose.js': 2, 'test-lifecycle.js': 1, 'test-upgrade.js': 1, 'test-production-image.js': 1 };
    const starters = fs.readdirSync(folder).filter((file) => /'run', '-d'|compose\('up'/.test(fs.readFileSync(path.join(folder, file), 'utf8')));
    assert.deepEqual(starters.sort(), Object.keys(scripts).sort());
    for (const [file, count] of Object.entries(scripts)) {
        const text = fs.readFileSync(path.join(folder, file), 'utf8');
        assert.equal(text.split(flag).length - 1, count, `${file} must set ${flag} on every ChurchCRM container it starts`);
    }
});
