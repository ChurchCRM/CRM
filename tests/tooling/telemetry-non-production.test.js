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
    test(`${file}: dev and test stages disable production telemetry, prod does not`, () => {
        for (const stage of stages(file)) {
            const name = /\sAS\s+(\w+)/.exec(stage.split('\n')[0])[1];
            const sets = new RegExp(`^ENV ${flag}=1$`, 'm').test(stage);
            if (name === 'dev' || name === 'test') {
                assert.ok(sets, `${file} stage ${name} must set ${flag}=1`);
            } else {
                assert.ok(!stage.includes(flag), `${file} stage ${name} must not set ${flag}`);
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
