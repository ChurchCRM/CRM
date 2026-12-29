#!/usr/bin/env node
// Shipped code must stand on its own: no pointers to agent files, tests or CI runs.
const { spawnSync } = require('node:child_process');

const pattern = String.raw`\.agents/|cypress/|scripts/ci/docker|(nightly|CI) run [0-9]{6,}`;
const result = spawnSync(
    'git',
    ['grep', '-n', '-I', '-E', pattern, '--', 'src/*.php', 'src/*.js'],
    { encoding: 'utf8' },
);
if (result.status === 1) process.exit(0);
console.error(result.stdout || result.stderr);
console.error('src/ must not refer to .agents/, tests or CI runs. Say why the code behaves as it does.');
process.exit(1);
