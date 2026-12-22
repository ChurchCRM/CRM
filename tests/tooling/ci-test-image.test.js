const { test } = require('node:test');
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const root = path.join(__dirname, '../..');
const script = path.join(root, 'scripts/ci/ci-test-image.sh');
// From PowerShell or cmd, bash is the WSL launcher or nothing: only a Git Bash terminal has one that runs this.
const skip = process.platform === 'win32' && 'the script needs a POSIX shell';

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8');
}

function run(args) {
    return spawnSync('bash', [script, ...args], {
        encoding: 'utf8',
        env: { ...process.env, CI_TEST_IMAGE_REGISTRY: '' },
    });
}

// Runs the helper against a fake docker that records each call; FAKE_PULL_STATUS sets the exit code of a pull.
function runWithFakeDocker(t, args, env = {}) {
    const bin = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-ci-image-'));
    t.after(() => fs.rmSync(bin, { recursive: true, force: true }));
    const log = path.join(bin, 'calls.log');
    // login must read the token: under pipefail an unread pipe can fail the script.
    const fake = `#!/bin/sh
printf '%s\\n' "$*" >> "$FAKE_DOCKER_LOG"
case "$1" in
  login) cat > /dev/null ;;
  pull) exit "$FAKE_PULL_STATUS" ;;
esac
`;
    fs.writeFileSync(path.join(bin, 'docker'), fake, { mode: 0o755 });
    const result = spawnSync('bash', [script, ...args], {
        encoding: 'utf8',
        env: {
            ...process.env,
            PATH: `${bin}:${process.env.PATH}`,
            CI_TEST_IMAGE_REGISTRY: '',
            GHCR_TOKEN: '',
            FAKE_DOCKER_LOG: log,
            FAKE_PULL_STATUS: '0',
            ...env,
        },
    });
    // The log is missing when the helper fails before its first docker call.
    const calls = fs.existsSync(log) ? fs.readFileSync(log, 'utf8').trim().split('\n') : [];
    return { ...result, calls };
}

test('pins PHP 8.4 and leaves 8.5 on the Dockerfile default', { skip }, () => {
    const pinned = run(['php-image', '8.4']);
    assert.equal(pinned.status, 0, pinned.stderr);
    assert.match(pinned.stdout, /^php:8\.4\.27-apache-trixie@sha256:[a-f0-9]{64}$/);
    const fallback = run(['php-image', '8.5']);
    assert.equal(fallback.status, 0, fallback.stderr);
    assert.equal(fallback.stdout, '');
    const rejected = run(['php-image', '8.3']);
    assert.notEqual(rejected.status, 0);
});

test('names each image from the Dockerfile, Apache config, and PHP pin', { skip }, () => {
    const first = run(['ref', '8.4']);
    const second = run(['ref', '8.4']);
    const other = run(['ref', '8.5']);
    assert.equal(first.status, 0, first.stderr);
    assert.equal(first.stdout, second.stdout);
    assert.match(first.stdout, /^ghcr\.io\/churchcrm\/ci-test-image:8\.4-[a-f0-9]{12}$/);
    assert.match(other.stdout, /^ghcr\.io\/churchcrm\/ci-test-image:8\.5-[a-f0-9]{12}$/);
    assert.notEqual(first.stdout, other.stdout);
});

test('a successful pull reuses the image without building', { skip }, (t) => {
    const ref = run(['ref', '8.4']).stdout;
    const { status, stderr, calls } = runWithFakeDocker(t, ['ensure', '8.4']);
    assert.equal(status, 0, stderr);
    assert.deepEqual(calls, [`pull ${ref}`, `tag ${ref} churchcrm/crm:php8.4-test`]);
});

test('an unavailable image is built locally', { skip }, (t) => {
    const ref = run(['ref', '8.4']).stdout;
    const { status, stderr, calls } = runWithFakeDocker(t, ['ensure', '8.4'], { FAKE_PULL_STATUS: '1' });
    assert.equal(status, 0, stderr);
    assert.equal(calls.length, 2, calls.join('\n'));
    assert.equal(calls[0], `pull ${ref}`);
    assert.match(calls[1], /^build --target ci .*-t churchcrm\/crm:php8\.4-test /);
});

test('a strict pull fails instead of building', { skip }, (t) => {
    const ref = run(['ref', '8.4']).stdout;
    const { status, calls } = runWithFakeDocker(t, ['pull', '8.4'], { FAKE_PULL_STATUS: '1' });
    assert.notEqual(status, 0);
    assert.deepEqual(calls, [`pull ${ref}`]);
});

test('publish pushes the content-hash tag and the PHP version tag', { skip }, (t) => {
    const ref = run(['ref', '8.4']).stdout;
    const versionTag = 'ghcr.io/churchcrm/ci-test-image:8.4';
    const { status, stderr, calls } = runWithFakeDocker(t, ['publish', '8.4'], { GHCR_TOKEN: 'fake-token' });
    assert.equal(status, 0, stderr);
    assert.match(calls[0], /^build --target ci /);
    assert.deepEqual(
        calls.filter((call) => /^(tag|push) /.test(call)),
        [`tag churchcrm/crm:php8.4-test ${ref}`, `tag churchcrm/crm:php8.4-test ${versionTag}`, `push ${ref}`, `push ${versionTag}`],
    );
});

test('the publish workflow pushes both PHP versions and keeps credentials out of the checkout', () => {
    const workflow = read('.github/workflows/ci-image-publish.yml');
    assert.match(workflow, /version: \["8\.4", "8\.5"\]/);
    assert.match(workflow, /persist-credentials: false/);
    assert.match(workflow, /packages: write/);
    assert.match(workflow, /ci-test-image\.sh publish "\$PHP_VERSION"/);
    assert.equal(workflow.includes('pull_request:'), false);
    const runLine = workflow.split('\n').find((line) => line.includes('run: bash scripts/ci/ci-test-image.sh'));
    assert.equal(runLine.includes('${{'), false);
});

test('a CI image build pulls the PHP base image without the runner Docker Hub login', () => {
    const script = read('scripts/ci/ci-test-image.sh');
    assert.match(script, /with_anonymous_docker_config\(\)/);
    assert.match(script, /DOCKER_CONFIG="\$dir"/);
    assert.equal(script.match(/with_anonymous_docker_config docker build/g).length, 2);
});

test('CI jobs pull the hashed image and build on a miss', () => {
    const quick = read('.github/workflows/build-test-package.yml');
    const full = read('.github/workflows/build-test-full.yml');
    const locale = read('.github/workflows/locale-generate-terms.yml');
    const capture = read('.github/actions/marketing-capture/action.yml');
    for (const text of [quick, full, locale, capture]) {
        assert.equal(text.includes('ci-test-image:latest'), false, text.slice(0, 40));
        assert.equal(text.includes('${{ github.token }}') && text.includes('docker login'), false);
    }
    assert.match(quick, /ci-test-image\.sh ensure "8\.4"/);
    assert.match(quick, /packages: read/);
    assert.match(full, /ci-test-image\.sh ensure "\$version"/);
    assert.match(full, /for version in 8\.4 8\.5/);
    assert.match(locale, /ci-test-image\.sh pull-compose 8\.5/);
    assert.match(capture, /ci-test-image\.sh pull-compose 8\.5/);
    assert.equal(quick.includes('--build-arg PHP_VERSION'), false);
    assert.equal(full.includes('--build-arg PHP_VERSION'), false);
});

test('the CI image builds the slim ci stage and the parallel compose files use it', () => {
    const script = read('scripts/ci/ci-test-image.sh');
    assert.equal(script.includes('--target test'), false);
    assert.equal(script.match(/--target ci/g).length, 2);

    const dockerfile = read('docker/Dockerfile.churchcrm-apache-php8');
    const ciStage = dockerfile.split(/^FROM /m).find((stage) => stage.startsWith('base AS ci'));
    assert.ok(ciStage, 'Dockerfile must define a ci stage');
    for (const tooling of ['nvm', 'composer', 'python3', 'make', 'node', 'xdebug']) {
        assert.equal(ciStage.toLowerCase().includes(tooling), false, `ci stage must not install ${tooling}`);
    }

    const testStage = dockerfile.split(/^FROM /m).find((stage) => stage.startsWith('ci AS test'));
    assert.ok(testStage, 'Dockerfile must define a test stage built on the ci stage');
    assert.match(testStage, /pecl install xdebug/);
    assert.match(testStage, /XDEBUG_MODE=off/);
    for (const tooling of ['nvm', 'composer', 'python3', 'make', 'node']) {
        assert.equal(testStage.toLowerCase().includes(tooling), false, `test stage must not install ${tooling}`);
    }

    const devStage = dockerfile.split(/^FROM /m).find((stage) => stage.startsWith('test AS dev'));
    assert.ok(devStage, 'Dockerfile must define a dev stage built on the test stage');
    for (const tooling of ['nvm', 'composer', 'python3', 'make']) {
        assert.ok(devStage.toLowerCase().includes(tooling), `dev stage must install ${tooling}`);
    }

    const parallel = read('docker/docker-compose.parallel.yaml');
    assert.equal(parallel.includes('target: test'), false);
    assert.equal(parallel.match(/target: ci/g).length, 3);

    const devCompose = read('docker/docker-compose.dev.yaml');
    assert.ok(devCompose.includes('target: dev'), 'dev compose must build the dev stage');

    const env = read('docker/.env');
    assert.match(env, /^XDEBUG_MODE="off"$/m, 'docker/.env must ship Xdebug off so no compose stack forces it on');
});

test('both production Dockerfiles upgrade base packages to current Debian security releases', () => {
    for (const file of ['docker/Dockerfile.churchcrm-apache-php8', 'docker/Dockerfile.churchcrm-fpm-php8']) {
        const dockerfile = read(file);
        const prodStage = dockerfile.split(/^FROM /m).find((stage) => stage.startsWith('${PHP_IMAGE} AS prod'));
        assert.ok(prodStage, `${file} must define a prod stage`);
        const update = prodStage.indexOf('apt-get update');
        const upgrade = prodStage.indexOf('apt-get upgrade -y');
        const install = prodStage.indexOf('apt-get install');
        assert.ok(update !== -1 && upgrade > update, `${file} prod stage must upgrade installed packages after apt-get update`);
        assert.ok(install > upgrade, `${file} prod stage must upgrade before its runtime installs, in the same layer`);
    }
});

test('no Actions workflow or CI helper builds a webserver from the test target', () => {
    const offenders = [];
    const walk = (dir) => {
        for (const entry of fs.readdirSync(path.join(root, dir), { withFileTypes: true })) {
            const rel = `${dir}/${entry.name}`;
            if (entry.isDirectory()) walk(rel);
            else if (/\.(yml|yaml|js|sh)$/.test(entry.name) && /--target[ =]test\b|target:\s*test\b/.test(read(rel))) offenders.push(rel);
        }
    };
    walk('.github');
    walk('scripts/ci');
    assert.deepEqual(offenders, [], 'Actions webservers must build the ci target, not the test target');
});

test('compose start reuses a local image and the build scripts still rebuild', () => {
    const scripts = JSON.parse(read('package.json')).scripts;
    for (const name of ['docker:ci:root:start', 'docker:ci:subdir:start', 'docker:ci:new-system:start', 'docker:ci:new-system:subdir:start']) {
        assert.equal(scripts[name].includes('--build'), false, name);
    }
    for (const name of ['docker:ci:root:build', 'docker:ci:subdir:build', 'docker:ci:new-system:build', 'docker:ci:new-system:subdir:build']) {
        assert.match(scripts[name], / compose .* build$/);
    }
});
