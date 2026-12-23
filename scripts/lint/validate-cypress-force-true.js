#!/usr/bin/env node

/**
 * Caps `{ force: true }` usage in Cypress tests and support helpers so new
 * actions do not bypass visibility/interactability checks (#14044, #14155).
 *
 * Counts actual `force: true` option properties (including quoted `'force'`
 * and `"force"` keys) while ignoring comments, plain string literals, regex
 * literals, ternary expressions, and template text (while still scanning
 * `${...}` substitutions).
 */

const fs = require('fs');
const path = require('path');

const defaultRoot = path.join(__dirname, '..', '..');
const MAX_FORCE_TRUE = 351;
const IDENT_CHAR = /[A-Za-z0-9_$]/;
const REGEX_PRECEDING_KEYWORDS = new Set([
    'return', 'throw', 'case', 'delete', 'void', 'typeof', 'yield', 'await',
    'in', 'instanceof', 'new', 'of', 'do', 'else',
]);
const CONTROL_HEADER_KEYWORDS = new Set(['if', 'while', 'for', 'with']);
const REGEX_ALLOWED_AFTER_PUNCT = new Set([
    '(', '[', '{', ',', ';', ':', '=', '!', '&', '|', '?', '+', '-', '*', '%',
    '^', '~', '<', '>',
]);

function isWordBoundary(source, index) {
    return index < 0 || index >= source.length || !IDENT_CHAR.test(source[index]);
}

function skipWhitespaceAndComments(source, start) {
    let i = start;
    while (i < source.length) {
        const ch = source[i];
        const next = source[i + 1];
        if (/\s/.test(ch)) {
            i++;
        } else if (ch === '/' && next === '/') {
            i += 2;
            while (i < source.length && source[i] !== '\n') i++;
        } else if (ch === '/' && next === '*') {
            i += 2;
            while (i < source.length && !(source[i] === '*' && source[i + 1] === '/')) i++;
            i += 2;
        } else {
            break;
        }
    }
    return i;
}

function matchesColonTrue(source, afterKeyIndex) {
    const colonIdx = skipWhitespaceAndComments(source, afterKeyIndex);
    if (source[colonIdx] !== ':') return false;
    const valIdx = skipWhitespaceAndComments(source, colonIdx + 1);
    return source.startsWith('true', valIdx) && isWordBoundary(source, valIdx + 4);
}

function skipRegexLiteral(source, startSlash) {
    let i = startSlash + 1;
    let inCharClass = false;
    while (i < source.length) {
        const ch = source[i];
        if (ch === '\\' && i + 1 < source.length) {
            i += 2;
            continue;
        }
        if (ch === '[') {
            inCharClass = true;
            i++;
            continue;
        }
        if (ch === ']') {
            inCharClass = false;
            i++;
            continue;
        }
        if (ch === '/' && !inCharClass) {
            i++;
            while (i < source.length && /[A-Za-z]/.test(source[i])) i++;
            return i;
        }
        if (ch === '\n' && !inCharClass) {
            return i;
        }
        i++;
    }
    return i;
}

function countForceTrueOptions(source) {
    let count = 0;
    let i = 0;
    const len = source.length;
    let canStartRegex = true;
    let prevToken = '';
    // Stack of active `${...}` substitution brace depths inside template literals
    const templateBraceDepths = [];
    // Stack of booleans tracking whether an open `(` belongs to if/while/for/with
    const parenIsControlHeader = [];
    let inTemplateText = false;

    while (i < len) {
        const ch = source[i];
        const next = source[i + 1];

        if (inTemplateText) {
            if (ch === '\\' && i + 1 < len) {
                i += 2;
                continue;
            }
            if (ch === '`') {
                inTemplateText = false;
                canStartRegex = false;
                prevToken = '`';
                i++;
                continue;
            }
            if (ch === '$' && next === '{') {
                templateBraceDepths.push(1);
                inTemplateText = false;
                canStartRegex = true;
                prevToken = '{';
                i += 2;
                continue;
            }
            i++;
            continue;
        }

        // Skip whitespace
        if (/\s/.test(ch)) {
            i++;
            continue;
        }

        // Skip line comments
        if (ch === '/' && next === '/') {
            i += 2;
            while (i < len && source[i] !== '\n') i++;
            continue;
        }

        // Skip block comments
        if (ch === '/' && next === '*') {
            i += 2;
            while (i < len && !(source[i] === '*' && source[i + 1] === '/')) i++;
            i += 2;
            continue;
        }

        // Regex literal (must run before string branch so quotes inside regex do not invert state)
        if (ch === '/' && canStartRegex) {
            i = skipRegexLiteral(source, i);
            canStartRegex = false;
            prevToken = 'regex';
            continue;
        }

        // String literals: ignore content unless it is a quoted property key 'force' / "force"
        if (ch === "'" || ch === '"') {
            const quote = ch;
            let value = '';
            i++;
            while (i < len && source[i] !== quote) {
                if (source[i] === '\\' && i + 1 < len) {
                    value += source[i + 1];
                    i += 2;
                    continue;
                }
                value += source[i];
                i++;
            }
            i++; // consume closing quote
            if (value === 'force' && (prevToken === '{' || prevToken === ',') && matchesColonTrue(source, i)) {
                count++;
            }
            canStartRegex = false;
            prevToken = 'string';
            continue;
        }

        // Template literal start
        if (ch === '`') {
            inTemplateText = true;
            i++;
            continue;
        }

        // Paren tracking so `if (cond) /regex/` is recognized as a regex literal
        if (ch === '(') {
            parenIsControlHeader.push(CONTROL_HEADER_KEYWORDS.has(prevToken));
            canStartRegex = true;
            prevToken = '(';
            i++;
            continue;
        }
        if (ch === ')') {
            const closesControlHeader = parenIsControlHeader.length > 0 ? parenIsControlHeader.pop() : false;
            canStartRegex = closesControlHeader;
            prevToken = ')';
            i++;
            continue;
        }

        // Brace tracking for template literal substitutions
        if (ch === '{') {
            if (templateBraceDepths.length > 0) {
                templateBraceDepths[templateBraceDepths.length - 1]++;
            }
            canStartRegex = true;
            prevToken = '{';
            i++;
            continue;
        }
        if (ch === '}') {
            if (templateBraceDepths.length > 0) {
                templateBraceDepths[templateBraceDepths.length - 1]--;
                if (templateBraceDepths[templateBraceDepths.length - 1] === 0) {
                    templateBraceDepths.pop();
                    inTemplateText = true;
                    i++;
                    continue;
                }
            }
            canStartRegex = false;
            prevToken = '}';
            i++;
            continue;
        }

        // Identifiers (check `force: true` and update regex context)
        if (IDENT_CHAR.test(ch)) {
            const start = i;
            while (i < len && IDENT_CHAR.test(source[i])) i++;
            const ident = source.slice(start, i);
            if (
                ident === 'force' &&
                (prevToken === '{' || prevToken === ',') &&
                isWordBoundary(source, start - 1) &&
                matchesColonTrue(source, i)
            ) {
                count++;
            }
            canStartRegex = REGEX_PRECEDING_KEYWORDS.has(ident);
            prevToken = ident;
            continue;
        }

        canStartRegex = REGEX_ALLOWED_AFTER_PUNCT.has(ch);
        prevToken = ch;
        i++;
    }

    return count;
}

function walk(dir) {
    const files = [];
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            files.push(...walk(full));
        } else if (/\.(js|ts)$/.test(entry.name)) {
            files.push(full);
        }
    }
    return files;
}

function countInRoot(rootDir) {
    let count = 0;
    for (const subdir of ['cypress/e2e', 'cypress/support']) {
        const dir = path.join(rootDir, subdir);
        if (!fs.existsSync(dir)) continue;
        for (const file of walk(dir)) {
            count += countForceTrueOptions(fs.readFileSync(file, 'utf8'));
        }
    }
    return count;
}

function runCli(argv = process.argv.slice(2)) {
    let rootDir = defaultRoot;
    let maxAllowed = MAX_FORCE_TRUE;

    for (let i = 0; i < argv.length; i++) {
        if (argv[i] === '--root' && i + 1 < argv.length) {
            rootDir = path.resolve(argv[++i]);
        } else if (argv[i] === '--root') {
            console.error('✖ Missing value for --root: expected a directory path.');
            return 1;
        } else if (argv[i] === '--max' && i + 1 < argv.length) {
            const rawMax = argv[++i];
            if (!/^\d+$/.test(rawMax)) {
                console.error(`✖ Invalid --max value "${rawMax}": expected a non-negative integer.`);
                return 1;
            }
            maxAllowed = Number(rawMax);
        } else if (argv[i] === '--max') {
            console.error('✖ Missing value for --max: expected a non-negative integer.');
            return 1;
        }
    }

    if (!Number.isInteger(maxAllowed) || maxAllowed < 0) {
        console.error(`✖ Invalid cap "${maxAllowed}": expected a non-negative integer.`);
        return 1;
    }

    const count = countInRoot(rootDir);
    if (count > maxAllowed) {
        console.error(`✖ Found ${count} occurrences of \`force: true\` in Cypress files (cap is ${maxAllowed}).`);
        console.error('  Remove unnecessary `force: true` calls or add a brief comment explaining why a real user cannot interact normally.');
        return 1;
    }

    console.log(`✓ Cypress \`force: true\` count is ${count} (cap: ${maxAllowed}).`);
    if (count < maxAllowed) {
        console.log(`  Tip: lower MAX_FORCE_TRUE to ${count} in scripts/lint/validate-cypress-force-true.js so cleanup cannot rebound.`);
    }
    return 0;
}

if (require.main === module) {
    process.exit(runCli());
}

module.exports = {
    MAX_FORCE_TRUE,
    countForceTrueOptions,
    countInRoot,
    runCli,
};
