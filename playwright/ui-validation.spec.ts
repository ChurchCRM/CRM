import { test, type Page } from '@playwright/test';
import { writeFileSync } from 'node:fs';
import path from 'node:path';

import { BASE_URL } from './support/env';
import { settle } from './support/human';

const VIEWPORTS = [
  { width: 1280, height: 900 },
  { width: 820, height: 1180 },
  { width: 375, height: 900 },
];
const THEMES = ['light', 'dark'] as const;

async function signIn(page: Page): Promise<void> {
  await page.goto('/session/begin');
  await page.locator('#UserBox').fill('admin');
  await page.locator('#PasswordBox').fill('changeme');
  await Promise.all([
    page.waitForURL((url) => !url.pathname.startsWith('/session/'), { waitUntil: 'commit' }),
    page.locator('button[type=submit]').click({ noWaitAfter: true }),
  ]);
}

async function loadPage(page: Page, route: string, theme: (typeof THEMES)[number]): Promise<void> {
  const target = new URL(route, BASE_URL);
  const response = await page.goto(target.href, { waitUntil: 'domcontentloaded' });
  if (!response?.ok() || !response.headers()['content-type']?.includes('text/html')) {
    throw new Error(`Expected an HTML page, got HTTP ${response?.status() ?? 'no response'}`);
  }
  await page.evaluate((mode) => {
    const crm = (window as Window & { CRM?: { theme?: { setMode: (value: string) => void } } }).CRM;
    crm?.theme?.setMode(mode);
  }, theme);
  // Dashboard widgets can load after the document. Keep the wait bounded on pages that poll.
  await page.waitForLoadState('networkidle', { timeout: 5000 }).catch(() => undefined);
  await settle(page);
  const actual = new URL(page.url());
  if (actual.origin !== target.origin || actual.pathname !== target.pathname || actual.search !== target.search) {
    throw new Error(`Redirected to ${actual.href}`);
  }
}

test('validate requested pages in both themes at every width', async ({ context }, testInfo) => {
  test.setTimeout(0);
  const pages = process.env.UI_VALIDATION_PAGES!.trimEnd().split('\n');
  const login = await context.newPage();
  await signIn(login);
  await login.close();

  const consoleErrors: string[] = [];
  const horizontalScroll: string[] = [];
  const captureFailures: string[] = [];
  for (const [index, route] of pages.entries()) {
    for (const viewport of VIEWPORTS) {
      for (const theme of THEMES) {
        const label = `${route} (${viewport.width}px, ${theme})`;
        const errors: string[] = [];
        let page: Page | undefined;
        try {
          page = await context.newPage();
          page.on('console', (message) => {
            if (message.type() === 'error') errors.push(message.text());
          });
          page.on('pageerror', (error) => errors.push(error.message));
          await page.setViewportSize(viewport);
          await page.emulateMedia({ colorScheme: theme });
          await loadPage(page, route, theme);
          const pixels = await page.evaluate(() => {
            const root = document.scrollingElement ?? document.documentElement;
            return root.scrollWidth - root.clientWidth;
          });
          if (pixels > 0) {
            horizontalScroll.push(`${label} (+${pixels}px)`);
          }
          const file = testInfo.outputPath(`${index + 1}-${viewport.width}-${theme}.png`);
          await page.screenshot({ path: file, fullPage: true, timeout: 15000 });
        } catch (error) {
          captureFailures.push(label);
          console.error(`${label}: capture failed: ${error}`);
        } finally {
          await page?.close();
        }
        for (const error of errors) {
          consoleErrors.push(label);
          console.error(`${label}: ${error}`);
        }
      }
    }
  }

  const passed = !consoleErrors.length && !horizontalScroll.length && !captureFailures.length;
  const summarize = (findings: string[]) =>
    findings.length ? `${findings.length} — ${[...new Set(findings)].join(', ')}` : 'none';
  writeFileSync(
    path.join(process.env.UI_VALIDATION_SCRATCH!, 'verdict.txt'),
    [
      '## UI validation',
      `- Verdict: ${passed ? 'PASS' : 'FAIL'}`,
      `- Pages checked: ${pages.join(', ')}`,
      `- Widths: ${VIEWPORTS.map(({ width }) => width).join(', ')}`,
      `- Themes: ${THEMES.join(', ')}`,
      `- Console errors: ${summarize(consoleErrors)}`,
      `- Horizontal scroll: ${summarize(horizontalScroll)}`,
      '',
    ].join('\n')
  );
  if (!passed) throw new Error(`UI validation failed. Capture failures: ${summarize(captureFailures)}`);
});
