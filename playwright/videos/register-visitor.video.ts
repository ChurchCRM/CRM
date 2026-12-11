import { expect, test } from '@playwright/test';

import { captureScreen } from '../support/capture';
import { humanClick, humanPause, humanSelect, humanType, settle } from '../support/human';

test('register-first-time-visitor', async ({ page }, testInfo) => {
  await page.goto('/people/person/new');
  await humanPause(page, 1000);
  await humanType(page.locator('#FirstName'), 'Avery');
  await humanType(page.locator('#LastName'), 'Morgan');
  await humanType(page.locator('#Email'), 'avery.morgan@demo.churchcrm.io');
  await humanSelect(page.locator('#Classification'), { label: 'Guest' });
  await humanClick(page.locator('button[name="PersonSubmit"]'));
  await page.waitForURL(/\/people\/view\/\d+/);
  await expect(page.locator('h2')).toContainText('Avery Morgan');
  await expect(page.getByText('Guest', { exact: true }).first()).toBeVisible();
  await expect(page.locator('#person-deactivated')).toBeHidden();
  await humanPause(page, 1500);

  await humanClick(page.getByRole('button', { name: 'Add Note' }));
  // The modal takes focus when its opening transition finishes; keystrokes
  // typed before then land on the modal element and are lost (one run saved
  // a note holding only the first two typed characters). Wait for the shown
  // modal and the initialized editor before typing: the same settle the
  // Cypress person-profile spec waits for before typing in this editor.
  await expect(page.locator('#noteWhyCameModal')).toBeFocused();
  await expect(page.locator('#noteText')).toHaveClass(/ql-container/);
  await expect(page.locator('#noteWhyCameModal .ql-toolbar')).toBeVisible();
  const followUp = 'Welcome team: call Avery this week to thank them for visiting and invite them to Sunday coffee.';
  await humanType(page.locator('#noteText .ql-editor'), followUp);
  await expect(page.locator('#noteText .ql-editor')).toContainText(followUp);
  // Save posts the note, then reloads the person page after the click has
  // already returned. Wait for that load before touching the notes tab.
  const reloaded = page.waitForEvent('load');
  await humanClick(page.locator('#noteWhyCameSave'));
  await reloaded;
  await humanClick(page.locator('#nav-item-notes'));
  const savedNote = page.locator('#notes .note-preview').filter({ hasText: followUp });
  await expect(savedNote).toBeVisible();
  await savedNote.scrollIntoViewIfNeeded();
  await settle(page, 2500);

  await captureScreen(page, testInfo, {
    name: 'register-first-time-visitor',
    title: 'Welcome a First-Time Visitor',
    category: 'People & Families',
    purpose: 'Help a front-desk volunteer register a visitor and save a welcome-team follow-up note on their record',
  });
});
