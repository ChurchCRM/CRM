#!/usr/bin/env node

const { execFileSync } = require('node:child_process');
const { setTimeout: delay } = require('node:timers/promises');
const { anonymousDockerConfig, removeDockerConfig, pullPublicImage } = require('./docker-pull');

async function startTestCompose(args, run = execFileSync, wait = delay) {
    const dockerConfig = anonymousDockerConfig();
    const env = { ...process.env, DOCKER_CONFIG: dockerConfig };
    try {
        const config = run('docker', ['compose', ...args, 'config', '--format', 'json'], {
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'inherit'],
            env,
        });
        // CI loads the buildable webserver image before starting the stack.
        const images = new Set(
            Object.values(JSON.parse(config).services)
                .filter(service => service.image && !service.build)
                .map(service => service.image),
        );

        for (const image of images) {
            await pullPublicImage(image, run, wait, dockerConfig);
        }

        run('docker', ['compose', ...args, 'up', '-d', '--pull', 'never'], { stdio: 'inherit', env });
    } finally {
        removeDockerConfig(dockerConfig);
    }
}

if (require.main === module) {
    startTestCompose(process.argv.slice(2)).catch(error => {
        console.error(error.message);
        process.exitCode = 1;
    });
}

module.exports = { startTestCompose };
