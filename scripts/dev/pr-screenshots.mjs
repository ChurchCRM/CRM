#!/usr/bin/env node
// PR screenshots of the seeded stack: every page in light and dark, at desktop,
// tablet and phone width. Prints one JSON line per image for pr-check.js, with
// the console errors, horizontal scroll and redirect seen on that load.
// Runs in the Playwright image that matches node_modules/@playwright/test.
//
//   node scripts/dev/pr-screenshots.mjs <baseUrl> <outDir> <path> [path...]
import { chromium } from '@playwright/test';
import { mkdirSync } from 'node:fs';

export const VIEWPORTS = {
    desktop: { width: 1280, height: 900 },
    tablet: { width: 820, height: 1180 },
    phone: { width: 375, height: 900 },
};

export function fileName(pagePath, viewport, scheme) {
    const slug = pagePath.replace(/\W+/g, '_').replace(/^_|_$/g, '') || 'root';
    return `${slug}-${viewport}-${scheme}.png`;
}

async function main([baseUrl, outDir, ...paths]) {
    if (!baseUrl || !outDir || paths.length === 0) {
        console.error('Usage: node scripts/dev/pr-screenshots.mjs <baseUrl> <outDir> <path> [path...]');
        process.exit(2);
    }
    mkdirSync(outDir, { recursive: true });
    const browser = await chromium.launch();
    try {
        for (const scheme of ['light', 'dark']) {
            const context = await browser.newContext({ colorScheme: scheme, baseURL: baseUrl });
            const page = await context.newPage();
            let errors = [];
            page.on('console', (message) => {
                if (message.type() === 'error') errors.push(message.text());
            });
            page.on('pageerror', (error) => errors.push(error.message));
            await page.goto('session/begin');
            await page.fill('#UserBox', 'admin');
            await page.fill('#PasswordBox', 'changeme');
            await Promise.all([page.waitForURL((u) => !u.pathname.includes('/session/')), page.click('button[type=submit]')]);
            for (const pagePath of paths) {
                for (const [viewport, size] of Object.entries(VIEWPORTS)) {
                    await page.setViewportSize(size);
                    errors = [];
                    const response = await page.goto(pagePath.replace(/^\//, ''), { waitUntil: 'networkidle' });
                    // The seeded admin has a saved theme, so set the scheme explicitly.
                    await page.evaluate((mode) => window.CRM?.theme?.setMode(mode), scheme);
                    const file = `${outDir}/${fileName(pagePath, viewport, scheme)}`;
                    await page.screenshot({ path: file, fullPage: true });
                    const hscroll = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
                    const wanted = new URL(pagePath.replace(/^\//, ''), baseUrl);
                    const actual = new URL(page.url());
                    const redirected = actual.pathname === wanted.pathname && actual.search === wanted.search ? null : actual.pathname;
                    const status = response?.status() ?? 0;
                    console.log(JSON.stringify({ file, page: pagePath, viewport, scheme, status, hscroll, redirected, errors }));
                }
            }
            await context.close();
        }
    } finally {
        await browser.close();
    }
}

if (import.meta.url === `file://${process.argv[1]}`) {
    await main(process.argv.slice(2));
}
