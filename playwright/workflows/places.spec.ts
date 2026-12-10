import { type APIRequestContext, expect, test } from '@playwright/test';

import { captureScreen } from '../support/capture';
import { adminRequest } from '../support/church-logo';
import { settle } from '../support/human';

const PLACES = [
  { Name: 'Main Sanctuary', Address: '120 Main St', City: 'Springfield', Phone: '555-0100' },
  { Name: 'Fellowship Hall', Address: '124 Main St', City: 'Springfield', Phone: '555-0101' },
  { Name: 'Pine Lake Retreat House', Address: '8 Shoreline Rd', City: 'Pine Lake', ShowAddress: false },
  { Name: 'Old Youth Annex', Address: '300 Oak Ave', City: 'Springfield', IsActive: false },
];

let api: APIRequestContext;
const created: number[] = [];

test.beforeAll(async () => {
  api = await adminRequest();
  for (const place of PLACES) {
    const response = await api.post('/api/locations', { data: place });
    expect(response.status()).toBe(201);
    created.push((await response.json()).Id);
  }
});

test.afterAll(async () => {
  try {
    for (const id of created) {
      await api.delete(`/api/locations/${id}`);
    }
  } finally {
    await api?.dispose();
  }
});

test('places-list', async ({ page }, testInfo) => {
  await page.goto('/locations/');
  await expect(page.locator('#placesTable')).toContainText('Pine Lake Retreat House', { timeout: 15000 });
  await settle(page, 500);

  await captureScreen(page, testInfo, {
    name: 'places-list',
    title: 'Places',
    category: 'Groups & Events',
    purpose:
      'Docs page for Places: one shared list of church buildings and addresses, showing which are inactive and which hide their street address from members.',
    usedIn: ['docs'],
  });
});
