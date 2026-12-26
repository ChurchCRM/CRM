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

const themes = {
    forma: ['blue', 'green', 'purple', 'red'],
    breezy: ['amber', 'emerald', 'indigo', 'rose'],
    monarch: ['blue', 'green', 'purple', 'red', 'yellow'],
    pulse: ['blue', 'green', 'purple', 'red'],
    classic: [],
};

for (const [theme, palettes] of Object.entries(themes)) {
    const srcTheme = path.join(sourceRoot, theme);
    const dstTheme = path.join(targetRoot, theme);
    fs.mkdirSync(dstTheme, { recursive: true });
    fs.copyFileSync(path.join(srcTheme, 'theme.css'), path.join(dstTheme, 'theme.css'));
    if (palettes.length === 0) {
        fs.copyFileSync(path.join(srcTheme, 'palette.css'), path.join(dstTheme, 'palette.css'));
        continue;
    }
    const dstPalettes = path.join(dstTheme, 'palettes');
    fs.mkdirSync(dstPalettes, { recursive: true });
    for (const color of palettes) {
        fs.copyFileSync(path.join(srcTheme, 'palettes', `${color}.css`), path.join(dstPalettes, `${color}.css`));
    }
}
