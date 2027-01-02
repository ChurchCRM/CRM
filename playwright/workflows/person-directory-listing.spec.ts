import { expect, type Page, test } from '@playwright/test';

import { captureScreen, defineCapture } from '../support/capture';
import { humanClick, humanType, settle } from '../support/human';

// From src/admin/demo/people.json. No other capture or spec names this person.
const SUBJECT = 'Donna Parker';
// No demo person has a cell phone, so the dialog captures add one and take it off again.
const CELL_PHONE = '5550104477';

async function findPersonId(page: Page): Promise<string> {
  await page.goto('/people/list');
  await humanType(page.locator('.dt-search input'), SUBJECT);
  const profile = page.locator('#members tbody a[href*="/people/view/"]', { hasText: new RegExp(`^${SUBJECT}$`) });
  await expect(profile).toBeVisible();
  const personId = (await profile.getAttribute('href'))?.match(/\/people\/view\/(\d+)$/)?.[1];
  if (!personId) {
    throw new Error(`Missing person ID for ${SUBJECT}`);
  }
  return personId;
}

/** Saves the cell phone in the person editor and returns the one it replaced. */
async function saveCellPhone(page: Page, personId: string, cellPhone: string): Promise<string> {
  await page.goto(`/people/person/${personId}/edit`);
  const field = page.locator('#CellPhone');
  const previous = await field.inputValue();
  await humanType(field, cellPhone);
  await humanClick(page.locator('button[name="PersonSubmit"]'));
  await page.waitForURL(new RegExp(`/people/view/${personId}\\b`));
  return previous;
}

async function openActionsMenu(page: Page, personId: string): Promise<void> {
  await page.goto(`/people/view/${personId}`);
  // The Add Person / Add Family buttons (Footer.js initializeFAB) show for the first five seconds.
  await expect(page.locator('#fab-container .fab-button:visible')).toHaveCount(0, { timeout: 15000 });
  await settle(page, 800);
  await humanClick(page.locator('#person-actions-dropdown'));
  await expect(page.locator('#person-directory-edit')).toBeVisible();
}

async function openDirectoryDialog(page: Page, personId: string): Promise<void> {
  await openActionsMenu(page, personId);
  await humanClick(page.locator('#person-directory-edit'));
  await expect(page.locator('#person-directory-modal')).toBeVisible();
  await settle(page, 800);
}

async function saveListed(page: Page, personId: string, listed: boolean): Promise<void> {
  await openDirectoryDialog(page, personId);
  await page.locator('#person-directory-listed').setChecked(listed);
  await humanClick(page.locator('#person-directory-save'));
  await expect(page.locator('#person-directory-status')).toHaveAttribute('data-listed', listed ? '1' : '0');
  await expect(page.locator('#person-directory-modal')).toBeHidden();
}

test.describe('Person Directory Listing', () => {
  const menuCapture = defineCapture({
    name: 'person-directory-listing-menu',
    title: 'Directory Listing in the Actions Menu',
    category: 'People & Families',
    purpose:
      "Persons guide, staff setting who is listed in the church directory: where to find Directory Listing in a person's Actions menu",
    usedIn: ['docs'],
  });
  test('person-directory-listing-menu', menuCapture, async ({ page }, testInfo) => {
    await openActionsMenu(page, await findPersonId(page));
    // The menu runs below the fold on narrow screens, and captureScreen() resizes between shots.
    await page.locator('#person-directory-edit').evaluate((item) => {
      const reveal = () => item.scrollIntoView({ block: 'center', behavior: 'instant' });
      window.addEventListener('resize', reveal);
      reveal();
    });
    // The pointer is still over the menu and would leave one item highlighted.
    await page.mouse.move(0, 0);

    await captureScreen(page, testInfo, menuCapture);
  });

  const dialogCapture = defineCapture({
    name: 'person-directory-listing-dialog',
    title: 'Directory Listing Dialog',
    category: 'People & Families',
    purpose: 'Persons guide, staff setting who is listed in the church directory: a listed person, and each detail that shows with its current value',
    usedIn: ['docs'],
  });
  test('person-directory-listing-dialog', dialogCapture, async ({ page }, testInfo) => {
    const personId = await findPersonId(page);
    const previousCellPhone = await saveCellPhone(page, personId, CELL_PHONE);

    try {
      await openDirectoryDialog(page, personId);
      await expect(page.locator('#person-directory-listed')).toBeChecked();
      for (const field of ['cellPhone', 'email', 'birthday']) {
        await expect(page.locator(`#person-directory-show-${field}`)).toBeChecked();
        await expect(page.locator(`label[for="person-directory-show-${field}"] span`)).not.toBeEmpty();
      }

      await captureScreen(page, testInfo, dialogCapture);
    } finally {
      await saveCellPhone(page, personId, previousCellPhone);
    }
  });

  const notListedCapture = defineCapture({
    name: 'person-directory-listing-not-listed',
    title: 'Directory Listing for a Person Not Listed',
    category: 'People & Families',
    purpose: 'Persons guide, staff setting who is listed in the church directory: a person who is not listed, with the details grayed out and their ticks kept',
    usedIn: ['docs'],
  });
  test('person-directory-listing-not-listed', notListedCapture, async ({ page }, testInfo) => {
    const personId = await findPersonId(page);
    const previousCellPhone = await saveCellPhone(page, personId, CELL_PHONE);

    try {
      // Saved, not only unticked, so the dialog's status reads as not listed too.
      await saveListed(page, personId, false);
      await openDirectoryDialog(page, personId);
      await expect(page.locator('#person-directory-status')).toHaveAttribute('data-listed', '0');
      await expect(page.locator('#person-directory-listed')).not.toBeChecked();
      for (const field of ['cellPhone', 'email', 'birthday']) {
        await expect(page.locator(`#person-directory-show-${field}`)).toBeDisabled();
        await expect(page.locator(`#person-directory-show-${field}`)).toBeChecked();
      }

      await captureScreen(page, testInfo, notListedCapture);
    } finally {
      try {
        await saveListed(page, personId, true);
      } finally {
        await saveCellPhone(page, personId, previousCellPhone);
      }
    }
  });
});
