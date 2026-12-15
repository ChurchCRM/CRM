#!/usr/bin/env node

const { execFileSync } = require('node:child_process');
const { setTimeout: delay } = require('node:timers/promises');

async function startTestCompose(args, run = execFileSync, wait = delay) {
    const config = run('docker', ['compose', ...args, 'config', '--format', 'json'], {
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'inherit'],
    });
    // CI loads the buildable webserver image before starting the stack.
    const images = new Set(
        Object.values(JSON.parse(config).services)
            .filter(service => service.image && !service.build)
            .map(service => service.image),
    );

    for (const image of images) {
        for (let attempt = 1; attempt <= 3; attempt++) {
            try {
                run('docker', ['pull', image], { stdio: 'inherit' });
                break;
            } catch (error) {
                if (attempt === 3) {
                    throw new Error(`Failed to pull ${image} after 3 attempts`, { cause: error });
                }
                const seconds = attempt * 20;
                console.error(`Pull of ${image} failed (attempt ${attempt} of 3); retrying in ${seconds}s`);
                await wait(seconds * 1000);
            }
        }
    }

    run('docker', ['compose', ...args, 'up', '-d', '--pull', 'never'], { stdio: 'inherit' });
}

if (require.main === module) {
    startTestCompose(process.argv.slice(2)).catch(error => {
        console.error(error.message);
        process.exitCode = 1;
    });
}

module.exports = { startTestCompose };
