import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import path from 'node:path';

import { type CaptureOptions, captureScreen, defineCapture } from '../support/capture';
import { LOCALE, LOCALE_UI_VALUE } from '../support/env';
import { settle } from '../support/human';

/**
 * One shot per module dashboard, all populated by the demo data import —
 * distinct from dashboard-hero (the default landing page reached via `/dashboard`).
 * `/people/email` and `/people/text` are deliberately excluded:
 * both only ever show a "disabled" warning banner on this demo instance
 * (no real SMTP/SMS server configured — see communication.spec.ts's
 * comment), which isn't a usable dashboard shot.
 */
test.describe('Module Dashboards', () => {
  const dashboards: Array<Omit<CaptureOptions, 'category'> & { path: string }> = [
    {
      name: 'dashboard-people',
      locales: 'all',
      title: 'People Dashboard',
      path: '/people/dashboard',
      purpose: 'Show the People module dashboard',
      usedIn: ['website'],
    },
    { name: 'dashboard-groups', title: 'Groups Dashboard', path: '/groups/dashboard', purpose: 'Show the Groups module dashboard' },
    {
      name: 'dashboard-sundayschool',
      locales: 'all',
      title: 'Sunday School Dashboard',
      path: '/groups/sundayschool/dashboard',
      purpose: 'Show the Sunday School dashboard — classes, teachers, students, attendance',
      usedIn: ['website'],
    },
    { name: 'dashboard-events', title: 'Events Dashboard', path: '/event/dashboard', purpose: 'Show the Events module dashboard' },
    {
      name: 'dashboard-finance',
      locales: 'all',
      title: 'Finance Dashboard',
      path: '/finance/',
      purpose: 'Show a treasurer the open deposit to continue, payment totals and giving by fund in one view',
      usedIn: ['website'],
    },
    {
      name: 'dashboard-fundraiser',
      title: 'Fundraiser Dashboard',
      path: '/fundraiser/',
      purpose: 'Show the Fundraiser module dashboard',
    },
    {
      name: 'dashboard-admin',
      locales: 'all',
      title: 'Admin Dashboard',
      path: '/admin/',
      purpose: 'Show the Admin dashboard — church overview, plugins and system health',
      usedIn: ['website'],
    },
  ];

  for (const { name, title, path: dashboardPath, purpose, usedIn, locales } of dashboards) {
    const capture = defineCapture({ name, title, category: 'Dashboards', purpose, usedIn, locales });
    test(name, capture, async ({ page }, testInfo) => {
      await page.goto(dashboardPath);
      await expect(page.locator('h2').first()).toBeVisible({ timeout: 15000 });
      if (name === 'dashboard-people' && LOCALE !== 'en' && LOCALE_UI_VALUE) {
        const catalogPath = path.join(__dirname, '../../src/locale/i18n', `${LOCALE_UI_VALUE}.json`);
        const catalog = JSON.parse(readFileSync(catalogPath, 'utf8'));
        await expect(page.locator('#sidebar').getByText(catalog.People, { exact: true })).toBeVisible();
        await expect(page.locator('h2.page-title')).toContainText(catalog['Welcome to'].trim());
        await expect(page.locator('a.btn[href$="/people/verify"]')).toHaveText(catalog['Verify People']);
      }
      if (name === 'dashboard-finance') {
        // Payments by Fund covers the selected period only: when it holds no
        // payments (the demo data sits in the prior year just after a year
        // boundary) the card renders its empty state and the chart container
        // is never emitted. Accept either terminal state — the rendered
        // chart, or no chart container at all — so a chart that exists but
        // never renders still fails.
        const chart = page.locator('#payments-by-fund-chart .apexcharts-svg');
        const chartSlot = page.locator('#payments-by-fund-chart');
        await expect
          .poll(async () => (await chart.count()) > 0 || (await chartSlot.count()) === 0, { timeout: 15000 })
          .toBe(true);
      }
      await settle(page, 700);

      await captureScreen(page, testInfo, capture);
    });
  }
});
