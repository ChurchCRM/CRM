#!/usr/bin/env node

/**
 * Copies FullCalendar v7 theme and palette stylesheets into src/skin/v2/fc-themes/
 * so each calendar page loads only its active theme and colour stylesheet.
 */

const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..', '..');
const sourceRoot = path.join(root, 'node_modules', 'fullcalendar', 'themes');
const targetRoot = path.join(root, 'src', 'skin', 'v2', 'fc-themes');

for (const theme of fs.readdirSync(sourceRoot)) {
    fs.cpSync(path.join(sourceRoot, theme), path.join(targetRoot, theme), {
        recursive: true,
        filter: (file) => fs.statSync(file).isDirectory() || file.endsWith('.css'),
    });
}
