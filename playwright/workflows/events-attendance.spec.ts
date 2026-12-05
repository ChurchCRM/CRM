import { expect, test } from '@playwright/test';

import { captureScreen, defineCapture } from '../support/capture';
import { humanPause, humanSelect, settle } from '../support/human';

test.describe('Events & Attendance', () => {
  test('events-calendar-overview', async ({ page }, testInfo) => {
    // A church user checking the event calendar.
    await page.goto('/event/calendars');
    // FullCalendar v7 hashes its class names, sets no grid role and translates its aria-labels.
    await expect(page.locator('#calendar button').first()).toBeVisible({ timeout: 20000 });
    await settle(page, 800);

    await captureScreen(page, testInfo, {
      name: 'events-calendar-overview',
      title: 'Events Calendar',
      category: 'Groups & Events',
      purpose: 'Show the event calendar',
      usedIn: ['docs'],
    });
  });

  const eventsAttendanceOverviewCapture = defineCapture({
    name: 'events-attendance-overview',
    locales: 'all',
    title: 'Check-In & Attendance',
    category: 'Groups & Events',
    purpose: 'Show the event check-in / attendance workflow',
    usedIn: ['website'],
  });
  test('events-attendance-overview', eventsAttendanceOverviewCapture, async ({ page }, testInfo) => {
    // A church user reviewing attendance already recorded for a past event.
    // The picker is newest-first and starts with upcoming services, which have no check-ins.
    await page.goto('/event/checkin');

    const eventSelector = page.locator('#EventSelector');
    await expect(eventSelector.locator('option')).not.toHaveCount(1, { timeout: 15000 });
    await humanPause(page, 500);

    const eventValue = await eventSelector.locator('option').evaluateAll((options) => {
      const today = new Date().setHours(0, 0, 0, 0);
      const latestPast = (options as HTMLOptionElement[]).find((option) => {
        const match = option.text.match(/Sunday Worship Service\s*\((.+)\)/);
        return match !== null && Date.parse(match[1]) < today;
      });
      return latestPast?.value;
    });
    if (!eventValue) {
      throw new Error('No past "Sunday Worship Service" found in the demo data\'s event list.');
    }
    await humanSelect(eventSelector, { value: eventValue });

    await page.waitForURL(/\/event\/checkin\/\d+/, { timeout: 15000 });
    await expect(page.locator('.card', { has: page.locator('.fa-calendar-check') })).toBeVisible({ timeout: 10000 });
    await expect(page.locator('#checkedinTable tbody tr[data-person-id]').first()).toBeVisible({ timeout: 10000 });
    await settle(page, 600);

    await captureScreen(page, testInfo, eventsAttendanceOverviewCapture);
  });
});
