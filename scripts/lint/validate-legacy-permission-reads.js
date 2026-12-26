#!/usr/bin/env node

/**
 * The permission switches from before roles are read in one place: AuthorizationService.
 * Code that reads a switch itself ignores roles, disabled roles and roles-only churches.
 * Ask a User predicate such as isFinanceEnabled(), or AuthorizationService::can().
 */

const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..', '..');

const ALLOWED = new Set([
    'src/ChurchCRM/Authorization/AuthorizationService.php',
    // Writes the switches off, and lists the logins that still have one.
    'src/ChurchCRM/Service/UserService.php',
    // Names the badge of a login that still has the switch.
    'src/admin/views/users.php',
    // The label of a custom field security option.
    'src/ChurchCRM/Utils/CustomFieldUtils.php',
]);
const SKIPPED_DIRS = new Set(['vendor', 'node_modules', 'generated-conf', 'locale', 'skin', 'cache', 'mysql']);
const SKIPPED_PREFIXES = ['src/ChurchCRM/model/ChurchCRM/Base/', 'src/ChurchCRM/model/ChurchCRM/Map/'];

const SWITCHES =
    'Admin|AddRecords|EditRecords|DeleteRecords|ManageGroups|Finance|ManageFundraisers|ManageMinistries|ManageMyMinistries';
const PATTERNS = [
    new RegExp(`\\busr_(${SWITCHES}|Notes)\\b`),
    new RegExp(`(->|::)(get|filterBy)(${SWITCHES})\\s*\\(`),
    /->is(AddRecords|EditRecords|DeleteRecords|ManageGroups|Finance|ManageFundraisers|ManageMinistries|ManageMyMinistries|Notes)\s*\(/,
    // Other records have notes too, so only a user's count.
    /(user|owner|actor)\w*(\(\))?\??->getNotes\s*\(/i,
    /UserQuery::create\(\).*filterByNotes\s*\(/,
    /['"](bAddEvent|bEmailMailto)['"]/,
];

function findViolations(relativePath, source) {
    if (ALLOWED.has(relativePath) || SKIPPED_PREFIXES.some((prefix) => relativePath.startsWith(prefix))) {
        return [];
    }
    return source.split('\n').flatMap((line, index) => {
        const isComment = /^\s*(\*|\/\/|\/\*|#(?!\[))/.test(line);
        return !isComment && PATTERNS.some((pattern) => pattern.test(line)) ? [`${relativePath}:${index + 1}`] : [];
    });
}

function phpFiles(dir) {
    return fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const file = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            return SKIPPED_DIRS.has(entry.name) ? [] : phpFiles(file);
        }
        return entry.name.endsWith('.php') ? [file] : [];
    });
}

if (require.main === module) {
    const violations = phpFiles(path.join(root, 'src')).flatMap((file) =>
        findViolations(path.relative(root, file).split(path.sep).join('/'), fs.readFileSync(file, 'utf8')),
    );
    if (violations.length > 0) {
        console.error('These lines read a permission switch from before roles. Use a User predicate or AuthorizationService::can():');
        console.error(violations.map((violation) => `  ${violation}`).join('\n'));
        process.exit(1);
    }
    console.log('Only the authorization service reads the old permission switches.');
}

module.exports = { findViolations };
