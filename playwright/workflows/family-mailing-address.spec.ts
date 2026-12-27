import { expect, type Page, test } from '@playwright/test';

import { captureScreen } from '../support/capture';
import { humanClick, humanPause, humanSelect, humanType, settle } from '../support/human';

// captureScreen() resizes the viewport for each device, so scroll the section
// between `top` and `bottom` into view again after every resize, below the
// sticky top bar. A section taller than the viewport keeps its bottom in view.
async function keepInFrame(page: Page, top: string, bottom: string): Promise<void> {
  await page.evaluate(
    ([topSelector, bottomSelector]) => {
      const frame = () => {
        const first = document.querySelector(topSelector);
        const last = document.querySelector(bottomSelector);
        if (!first || !last) {
          return;
        }
        const bar = document.querySelector('header.navbar.sticky-top')?.getBoundingClientRect().height ?? 0;
        const start = first.getBoundingClientRect().top + window.scrollY - bar - 16;
        const end = last.getBoundingClientRect().bottom + window.scrollY + 16;
        const target = end - start <= window.innerHeight - bar ? start : end - window.innerHeight;
        window.scrollTo({ top: target, behavior: 'instant' });
      };
      frame();
      window.addEventListener('resize', frame);
    },
    [top, bottom]
  );
}

test.describe('Family mailing address', () => {
  test('family-view-mailing-address', async ({ page }, testInfo) => {
    // A new family, saved and then removed. The Robinson editor capture stays
    // unsaved so it does not rewrite that shared demo record.
    await page.goto('/people/family/new');
    await expect(page.locator('#FamilyName')).toBeVisible({ timeout: 15000 });
    await humanType(page.locator('#FamilyName'), 'Ellison');
    await humanType(page.locator('#Address1'), '18 Oak Street');
    await humanType(page.locator('#City'), 'Springfield');
    await humanSelect(page.locator('#State'), 'IL');
    await humanType(page.locator('#Zip'), '62704');
    const firstMember = page.locator('#familyMembersList .family-member').first();
    await humanType(firstMember.locator('input[name="FirstName1"]'), 'Lena');
    await humanType(firstMember.locator('input[name="LastName1"]'), 'Ellison');

    const section = page.locator('#secondAddressSection');
    if (!(await section.isVisible())) {
      await humanClick(page.locator('#secondAddressToggle'));
    }
    await expect(section).toBeVisible();
    await humanType(page.locator('#SecondAddress1'), 'PO Box 880');
    await humanType(page.locator('#SecondCity'), 'Springfield');
    const state = page.locator('#SecondState + .ts-wrapper');
    await expect(state).toBeVisible({ timeout: 60000 });
    await humanClick(state.locator('.ts-control'));
    await page.keyboard.type('Illinois');
    await humanClick(page.locator('.ts-dropdown .option:visible', { hasText: /^Illinois$/ }));
    await humanType(page.locator('#SecondZip'), '62705');
    await humanClick(page.locator('#SecondIsMailing'));
    await expect(page.locator('#SecondIsMailing')).toBeChecked();
    await humanPause(page, 400);
    await humanClick(page.locator('button[name="FamilySubmit"]'));
    await page.waitForURL(/\/people\/family\/(\d+)/, { timeout: 15000 });
    const familyId = Number(page.url().match(/\/people\/family\/(\d+)/)?.[1]);

    try {
      await expect(page.locator('#second-address-card')).toBeVisible({ timeout: 15000 });
      await expect(page.locator('#fab-container .fab-button:visible')).toHaveCount(0, { timeout: 15000 });
      await keepInFrame(page, '#family-address-card .card-header', '#second-address-card');
      await settle(page, 800);

      await captureScreen(page, testInfo, {
        name: 'family-view-mailing-address',
        title: 'Family View Mailing Address',
        category: 'People & Families',
        purpose: 'Show the family page with the home address and map on the Address card and the PO Box listed under it as the Mailing Address',
        usedIn: ['docs'],
      });
    } finally {
      if (familyId) {
        await page.request.delete(`/api/family/${familyId}?deleteMembers=true`);
      }
    }
  });
});
