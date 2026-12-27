#!/usr/bin/env node

/**
 * Application log messages at warning and above are sent to PostHog, so each one is fixed text.
 * Names, ids, paths and exception text go in the log context, which stays on the server.
 */

const fs = require('fs');
const path = require('path');

const CALL = /->\s*(?:warning|error|critical|alert|emergency)\s*\(|\$this->log\s*\(/g;
// These loggers write to the server only.
const LOCAL_LOGGER = /(?:auth|csp|slim)logger(?:\(\))?\s*$/i;
// Shipped upgrade scripts are frozen; TelemetryService sends only the text before their colon.
const FROZEN = new Set(['mysql/upgrade/2.9.0-InnoDB.php', 'mysql/upgrade/6.6.0.php']);
const SKIPPED = /(?:^|\/)(?:vendor|node_modules|community|Base|Map|locale|skin)(?:\/|$)/;

function firstArgument(source, start) {
    let depth = 0;
    let quote = '';
    for (let i = start; i < source.length; i++) {
        const char = source[i];
        if (quote) {
            if (char === '\\') i++;
            else if (char === quote) quote = '';
        } else if (char === "'" || char === '"') quote = char;
        else if ('([{'.includes(char)) depth++;
        else if (')]}'.includes(char) && depth-- === 0) return source.slice(start, i);
        else if (char === ',' && depth === 0) return source.slice(start, i);
    }
    return source.slice(start);
}

/** Single-quoted text, double-quoted text without a variable, and the dots that join them. */
function isFixedText(argument) {
    return /^[\s.]*$/.test(argument.replace(/'(?:[^'\\]|\\.)*'|"(?:[^"\\$]|\\.)*"/gs, ''));
}

function findViolations(source) {
    return [...source.matchAll(CALL)]
        .filter((match) => !LOCAL_LOGGER.test(source.slice(0, match.index)))
        .map((match) => ({ index: match.index, argument: firstArgument(source, match.index + match[0].length).trim() }))
        .filter(({ argument }) => argument !== '' && !isFixedText(argument))
        .map(({ index, argument }) => ({ line: source.slice(0, index).split('\n').length, argument }));
}

function main() {
    const root = path.join(__dirname, '..', '..');
    const files = fs
        .readdirSync(path.join(root, 'src'), { recursive: true })
        .map((file) => file.replaceAll('\\', '/'))
        .filter((file) => file.endsWith('.php') && !SKIPPED.test(file) && !FROZEN.has(file));
    const found = files.flatMap((file) =>
        findViolations(fs.readFileSync(path.join(root, 'src', file), 'utf8')).map((item) => ({ file, ...item }))
    );
    if (found.length === 0) return;
    for (const { file, line, argument } of found) {
        console.error(`src/${file}:${line}: ${argument.replace(/\s+/g, ' ').slice(0, 160)}`);
    }
    console.error(
        '\nThese log messages are sent to PostHog, so they must be fixed text. Move the variable part to the log context, which is never sent. See .agents/skills/churchcrm/telemetry.md.'
    );
    process.exit(1);
}

module.exports = { findViolations };
if (require.main === module) main();
