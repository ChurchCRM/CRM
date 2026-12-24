#!/usr/bin/env node

const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

// Hosted runners log in to Docker Hub as a shared user. When Docker Hub rejects
// that login, every public pull sends the bad password, and a retry counts as
// another failed login until the account or the runner IP is throttled.
// A fresh client config keeps the preconfigured login out of the request.
// With DOCKERHUB_USERNAME and DOCKERHUB_TOKEN set (every run but a fork pull
// request) it logs in as the project account, whose pull limit is far above the
// anonymous limit that runners sharing an IP reach. A rejected project login
// falls back to one anonymous pull. ghcr.io credentials live in the default
// config and are left alone.
const AUTH_FAILURE = /unauthorized|incorrect username or password|authentication required|too many failed login attempts/i;

function hasProjectLogin(env = process.env) {
    return Boolean(env.DOCKERHUB_USERNAME && env.DOCKERHUB_TOKEN);
}

function pullDockerConfig(env = process.env, anonymous = false) {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'churchcrm-docker-'));
    const auths = {};
    if (!anonymous && hasProjectLogin(env)) {
        const auth = Buffer.from(`${env.DOCKERHUB_USERNAME}:${env.DOCKERHUB_TOKEN}`).toString('base64');
        auths['https://index.docker.io/v1/'] = { auth };
    }
    fs.writeFileSync(path.join(dir, 'config.json'), `${JSON.stringify({ auths })}\n`, { mode: 0o600 });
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

async function pullPublicImage(image, run, wait, configDir, env = process.env) {
    console.error(`Pulling ${image}`);
    let anonymousDir = null;
    try {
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
                if (isPullAuthFailure(error) && !anonymousDir && hasProjectLogin(env)) {
                    console.error(`Docker Hub rejected the project login; pulling ${image} anonymously`);
                    anonymousDir = pullDockerConfig(env, true);
                    configDir = anonymousDir;
                    attempt--;
                    continue;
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
    } finally {
        if (anonymousDir) removeDockerConfig(anonymousDir);
    }
}

module.exports = {
    pullDockerConfig,
    removeDockerConfig,
    pullPublicImage,
    isPullAuthFailure,
    failureText,
};
