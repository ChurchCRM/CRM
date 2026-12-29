#!/usr/bin/env node

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

// Hosted runners log in to Docker Hub as a shared user. When Docker Hub rejects
// that login, every public pull sends the bad password, and a retry counts as
// another failed login until the account or the runner IP is throttled.
// An empty client config keeps the preconfigured login out of the request.
// ghcr.io credentials live in the default config and are left alone.
//
// Anonymous pulls share one quota per runner IP (100 per 6 hours). Parallel
// Cypress jobs exhaust it pulling the same database image. mirror.gcr.io serves
// a cache of public Docker Hub images outside that quota. A miss falls back.
const AUTH_FAILURE = /unauthorized|incorrect username or password|authentication required|too many failed login attempts/i;
// A mirror that lacks a tag answers not found; retrying cannot change that.
const NOT_FOUND = /manifest unknown|not found|name unknown|repository does not exist|no such manifest/i;
const MIRROR_HOST = 'mirror.gcr.io';

function anonymousDockerConfig() {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-docker-'));
    fs.writeFileSync(path.join(dir, 'config.json'), '{"auths":{}}\n');
    return dir;
}

function removeDockerConfig(dir) {
    fs.rmSync(dir, { recursive: true, force: true });
}

function failureText(error) {
    const stderr = error.stderr?.toString?.() ?? '';
    const stdout = error.stdout?.toString?.() ?? '';
    return [error.outputText, stdout, stderr, error.message].filter(Boolean).join('\n');
}

function isPullAuthFailure(error) {
    return AUTH_FAILURE.test(failureText(error));
}

function authDetail(error) {
    const line = failureText(error)
        .split('\n')
        .map(entry => entry.trim())
        .find(entry => AUTH_FAILURE.test(entry));
    return line || 'authentication rejected';
}

function pullEnv(configDir) {
    return {
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'pipe'],
        env: { ...process.env, DOCKER_CONFIG: configDir },
    };
}

// docker.io/library/mariadb:10.11 and ghcr.io/... already name a registry.
// mariadb:10.11 is an official image. The colon there is the tag, not a
// registry port. axllent/mailpit:v1 is a user image.
function dockerHubMirror(image) {
    const slash = image.indexOf('/');
    // A tag can contain a dot (mariadb:10.11). That dot is not a registry host.
    const first = slash === -1 ? image.split(':')[0] : image.slice(0, slash);
    if (first.includes('.') || first === 'localhost' || (slash !== -1 && first.includes(':'))) {
        return '';
    }
    const name = slash === -1 ? `library/${image}` : image;
    return `${MIRROR_HOST}/${name}`;
}

async function pullRef(image, run, wait, configDir, mirror = false) {
    console.error(`Pulling ${image}`);
    for (let attempt = 1; attempt <= 3; attempt++) {
        try {
            const output = run('docker', ['pull', image], pullEnv(configDir));
            if (output) {
                process.stdout.write(output.endsWith('\n') ? output : `${output}\n`);
            }
            console.error(`Pulled ${image}`);
            return;
        } catch (error) {
            const text = failureText(error);
            if (text) {
                process.stderr.write(text.endsWith('\n') ? text : `${text}\n`);
            }
            // The mirror is anonymous and best effort: a miss or an auth-style
            // rejection there says nothing about Docker Hub, so fall back at once.
            if (mirror && (NOT_FOUND.test(text) || isPullAuthFailure(error))) {
                throw new Error(`${image} is not served by the mirror`, { cause: error });
            }
            if (isPullAuthFailure(error)) {
                throw new Error(
                    `Docker Hub rejected the pull of ${image} (${authDetail(error)}). Stopping here keeps this failure from counting as another login attempt.`,
                    { cause: error },
                );
            }
            if (attempt === 3) {
                throw new Error(`Failed to pull ${image} after 3 attempts`, { cause: error });
            }
            const seconds = attempt * 20;
            console.error(`Pull of ${image} failed (attempt ${attempt} of 3); retrying in ${seconds}s`);
            await wait(seconds * 1000);
        }
    }
}

async function pullPublicImage(image, run, wait, configDir) {
    const mirror = dockerHubMirror(image);
    if (mirror) {
        try {
            await pullRef(mirror, run, wait, configDir, true);
            run('docker', ['tag', mirror, image], pullEnv(configDir));
            console.error(`Tagged ${mirror} as ${image}`);
            return;
        } catch (error) {
            console.error(`${error.message}; pulling ${image} from Docker Hub`);
        }
    }
    await pullRef(image, run, wait, configDir);
}

module.exports = {
    anonymousDockerConfig,
    removeDockerConfig,
    dockerHubMirror,
    pullPublicImage,
    isPullAuthFailure,
    failureText,
};
