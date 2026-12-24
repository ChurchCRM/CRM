const YAML = require('yaml');
const assert = require('node:assert/strict');
const { test } = require('node:test');
const { isPullAuthFailure, pullPublicImage } = require('../../scripts/ci/docker-pull');

test('a rejected login is an auth failure and a pull-rate limit is not', () => {
    assert.equal(isPullAuthFailure(new Error('unauthorized: incorrect username or password')), true);
    assert.equal(isPullAuthFailure(new Error('toomanyrequests: too many failed login attempts for username or IP address')), true);
    assert.equal(isPullAuthFailure(new Error('authentication required - incorrect username or password')), true);
    assert.equal(isPullAuthFailure(new Error('toomanyrequests: You have reached your pull rate limit')), false);
    assert.equal(isPullAuthFailure(new Error('registry unavailable')), false);
});

test('an auth failure does not retry the pull', async () => {
    const calls = [];
    const run = (command, parameters) => {
        calls.push([command, parameters]);
        const error = new Error('pull failed');
        error.stderr = 'Head "https://registry-1.docker.io/v2/library/mysql/manifests/5.7": unauthorized: incorrect username or password\n';
        throw error;
    };
    await assert.rejects(
        () => pullPublicImage('mysql:5.7', run, async () => {}, '/tmp/unused'),
        /Docker Hub rejected the pull of mysql:5\.7 \(Head "https:\/\/registry-1\.docker\.io\/v2\/library\/mysql\/manifests\/5\.7": unauthorized: incorrect username or password\)/,
    );
    assert.deepEqual(calls, [['docker', ['pull', 'mysql:5.7']]]);
});

const fs = require('node:fs');
const path = require('node:path');
const { pullDockerConfig } = require('../../scripts/ci/docker-pull');
const login = { DOCKERHUB_USERNAME: 'churchcrm', DOCKERHUB_TOKEN: 'token' };
const readConfig = (dir) => JSON.parse(fs.readFileSync(path.join(dir, 'config.json'), 'utf8'));

test('pulls log in as the project account when its secrets are set, and anonymously otherwise', () => {
    const auth = readConfig(pullDockerConfig(login)).auths['https://index.docker.io/v1/'].auth;
    assert.equal(Buffer.from(auth, 'base64').toString(), 'churchcrm:token');
    assert.deepEqual(readConfig(pullDockerConfig({ DOCKERHUB_USERNAME: '', DOCKERHUB_TOKEN: '' })), { auths: {} });
    assert.deepEqual(readConfig(pullDockerConfig(login, true)), { auths: {} });
});

test('a rejected project login falls back to one anonymous pull', async () => {
    const configs = [];
    const run = (command, parameters, options) => {
        configs.push(readConfig(options.env.DOCKER_CONFIG));
        if (configs.length === 1) {
            const error = new Error('pull failed');
            error.stderr = 'unauthorized: incorrect username or password\n';
            throw error;
        }
        return '';
    };
    await pullPublicImage('mariadb:11.8', run, async () => {}, pullDockerConfig(login), login);
    assert.equal(configs.length, 2);
    assert.ok(configs[0].auths['https://index.docker.io/v1/']);
    assert.deepEqual(configs[1], { auths: {} });
});

test('every workflow that pulls test images gets the Docker Hub secrets', () => {
    const read = (file) => fs.readFileSync(path.join(__dirname, '../../.github/workflows', file), 'utf8');
    const pulls = /start-service-database\.js|start-test-compose\.js|\.\/\.github\/actions\/cypress-shard/;
    for (const file of ['build-test-package.yml', 'test-cypress.yml', 'test-full-only.yml']) {
        const workflow = YAML.parse(read(file));
        assert.equal(workflow.env, undefined, `${file}: no workflow-level env`);
        for (const [name, job] of Object.entries(workflow.jobs)) {
            assert.equal(job.env?.DOCKERHUB_TOKEN, undefined, `${file} ${name}: no job-level secret`);
            for (const step of job.steps ?? []) {
                if (!pulls.test(`${step.run ?? ''} ${step.uses ?? ''}`)) continue;
                const where = `${file} ${name}: ${step.name ?? step.uses}`;
                assert.equal(step.env?.DOCKERHUB_USERNAME, '${{ secrets.DOCKERHUB_USERNAME }}', where);
                assert.equal(step.env?.DOCKERHUB_TOKEN, '${{ secrets.DOCKERHUB_TOKEN }}', where);
            }
        }
    }
    for (const called of ['test-cypress.yml', 'test-full-only.yml']) {
        assert.match(read('build-test-package.yml'), new RegExp(`uses: \\./\\.github/workflows/${called.replace('.', '\\.')}\\n {4}secrets:\\n {6}DOCKERHUB_USERNAME: .+\\n {6}DOCKERHUB_TOKEN: .+\\n`), called);
    }
});
