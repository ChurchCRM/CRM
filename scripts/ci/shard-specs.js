/**
 * Splits the specs of one Cypress run across CI shards by recorded duration.
 *
 * The CI matrix sets SPLIT (shard count) and SPLIT_INDEX (zero-based shard). applyShard() narrows
 * config.specPattern to this shard's specs. Durations come from cypress/split-timings.json, keyed by
 * repo-relative path; a spec missing from the file gets the average, and a missing file weighs every
 * spec the same. Nothing is written back: scripts/ci/split-timings.js refreshes the file.
 */

const fs = require('fs');
const path = require('path');

const DEFAULT_TIMINGS = path.join('cypress', 'split-timings.json');

function readDurations(file) {
    let text;
    try {
        text = fs.readFileSync(file, 'utf8');
    } catch (error) {
        if (error.code === 'ENOENT') {
            return {};
        }
        throw error;
    }
    const { durations = [] } = JSON.parse(text);
    return Object.fromEntries(durations.map(({ spec, duration }) => [spec, duration]));
}

// Longest spec first onto the lightest shard. Ties go to the lowest shard index and the
// lowest path, so every shard computes the same split.
function partition(specs, durations, total, index) {
    const known = Object.values(durations);
    const average = known.length ? known.reduce((sum, value) => sum + value, 0) / known.length : 1;
    const weighted = specs
        .map((spec) => ({ spec, weight: durations[spec] ?? average }))
        .sort((a, b) => b.weight - a.weight || (a.spec < b.spec ? -1 : 1));

    const shards = Array.from({ length: total }, () => ({ weight: 0, specs: [] }));
    weighted.forEach(({ spec, weight }) => {
        const lightest = shards.reduce((best, shard) => (shard.weight < best.weight ? shard : best));
        lightest.weight += weight;
        lightest.specs.push(spec);
    });
    return { specs: shards[index].specs.sort(), weight: shards[index].weight };
}

function findSpecs(root, patterns) {
    // Loaded here: the CI summary job calls partition() without node_modules installed.
    const { minimatch } = require('minimatch');
    const found = [];
    const walk = (dir) =>
        fs.readdirSync(dir, { withFileTypes: true }).forEach((entry) => {
            const full = path.join(dir, entry.name);
            const relative = path.relative(root, full).split(path.sep).join('/');
            if (entry.isDirectory()) {
                walk(full);
            } else if (patterns.some((pattern) => minimatch(relative, pattern))) {
                found.push(relative);
            }
        });
    walk(path.join(root, 'cypress', 'e2e'));
    return found.sort();
}

// Pull request CI passes the specs a pull request runs as comma-separated patterns in
// CYPRESS_SPEC_PATTERNS (#14197). Without it, the config's own specPattern applies.
function specPatterns(config, env = process.env) {
    const selected = (env.CYPRESS_SPEC_PATTERNS || '').split(',').map((pattern) => pattern.trim()).filter(Boolean);
    return selected.length ? selected : [].concat(config.specPattern);
}

// True when this shard has no specs but the selection itself is not empty, which
// happens when a pull request runs fewer specs than the group has shards.
function shardIsEmpty(root, env = process.env) {
    const total = Number(env.SPLIT || 0);
    if (!(total > 1)) return false;
    const index = Number(env.SPLIT_INDEX || 0);
    const specs = findSpecs(root, specPatterns({ specPattern: [] }, env));
    if (!specs.length) return false;
    return partition(specs, {}, total, index).specs.length === 0;
}

function applyShard(config, env = process.env) {
    const selected = specPatterns(config, env);
    if (selected !== config.specPattern && (env.CYPRESS_SPEC_PATTERNS || '').trim()) {
        config.specPattern = selected;
    }
    const total = Number(env.SPLIT || 0);
    if (!(total > 1)) {
        return config;
    }
    const index = Number(env.SPLIT_INDEX || 0);
    if (!Number.isInteger(index) || index < 0 || index >= total) {
        throw new Error(`SPLIT_INDEX ${env.SPLIT_INDEX} is outside 0..${total - 1}`);
    }

    const root = config.projectRoot;
    const patterns = [].concat(config.specPattern);
    const specs = findSpecs(root, patterns);
    if (!specs.length) {
        throw new Error(`No specs matched ${patterns.join(', ')}`);
    }
    const timings = [env.SPLIT_FILE, DEFAULT_TIMINGS].filter(Boolean).map((file) => path.join(root, file));
    const durations = readDurations(timings.find((file) => fs.existsSync(file)) ?? timings.at(-1));
    const matched = specs.filter((spec) => spec in durations).length;
    const shard = partition(specs, durations, total, index);
    if (!shard.specs.length) {
        throw new Error(`Shard ${index + 1} of ${total} has no specs; ${patterns.join(', ')} matched ${specs.length}`);
    }

    console.log(
        `shard ${index + 1} of ${total}: ${shard.specs.length} of ${specs.length} specs, ` +
            `about ${Math.round(shard.weight / 1000)} s; ${matched} of ${specs.length} specs have a recorded duration`,
    );
    config.specPattern = shard.specs.map((spec) => path.join(root, spec));
    return config;
}

if (require.main === module && process.argv[2] === 'shard-empty') {
    process.exitCode = shardIsEmpty(process.cwd()) ? 0 : 1;
}

module.exports = { applyShard, findSpecs, partition, readDurations, shardIsEmpty };
