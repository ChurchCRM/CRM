import { expect, type Page, test } from '@playwright/test';

import { captureScreen } from '../support/capture';
import { settle } from '../support/human';

const ROLE_NAME = 'Welcome Desk';
const ROLES = '/admin/system/roles';

async function deleteRole(page: Page): Promise<void> {
  await page.goto(ROLES);
  const card = page.locator('#customRoles [data-cy="role"]').filter({ hasText: ROLE_NAME });
  if ((await card.count()) === 0) {
    return;
  }
  await card.locator('[data-cy="role-edit"]').click();
  const token = await page.locator('#roleDeleteForm input[name="csrf_token"]').inputValue();
  const action = await page.locator('#roleDeleteForm').getAttribute('action');
  await page.request.post(String(action), { form: { csrf_token: token } });
}

async function createRole(page: Page): Promise<void> {
  await page.goto(`${ROLES}/new`);
  await page.locator('#roleName').fill(ROLE_NAME);
  for (const area of ['people.add', 'events.add', 'email']) {
    await page.locator(`[data-cy="role-card"][data-role="${area}"] label`).click();
  }
  await page.locator('#saveRole').click();
  await expect(page.locator('#customRoles [data-cy="role"]').filter({ hasText: ROLE_NAME })).toBeVisible();
}

test.describe('Roles', () => {
  test.afterEach(async ({ page }) => deleteRole(page));

  test('admin-roles', async ({ page }, testInfo) => {
    await deleteRole(page);
    await createRole(page);
    await page.goto(ROLES);
    await expect(page.locator('[data-role="finance-manager"]')).toBeVisible();
    await settle(page, 600);

    await captureScreen(page, testInfo, {
      name: 'admin-roles',
      title: 'Roles for Your Church Team',
      category: 'Admin & Settings',
      purpose: 'Blog post on roles: ready-made roles for a pastor, office staff and treasurer, each saying who it is for',
      usedIn: ['website'],
    });
  });

  test('admin-role-builder', async ({ page }, testInfo) => {
    await deleteRole(page);
    await createRole(page);
    await page.locator('#customRoles [data-cy="role"]').filter({ hasText: ROLE_NAME }).locator('[data-cy="role-edit"]').click();
    await expect(page.locator('#accessPreviewBody [data-permission="people.create"][data-allowed="true"]')).toBeVisible();
    await settle(page, 600);

    await captureScreen(page, testInfo, {
      name: 'admin-role-builder',
      title: 'Build Your Own Role',
      category: 'Admin & Settings',
      purpose: 'Blog post on roles: a church builds a Welcome Desk role and sees what it allows before saving',
      usedIn: ['website'],
    });
  });

  test('admin-user-roles', async ({ page }, testInfo) => {
    await page.goto('/admin/system/users');
    await page.locator('.dt-search input').fill('steven.thompson');
    const row = page.locator('#user-listing-table tbody tr').filter({ hasText: 'steven.thompson' });
    const href = await row.locator('a[href*="/admin/system/users/"]').first().getAttribute('href');
    await page.goto(`${String(href).replace(/\/edit$/, '')}/edit`);
    await expect(page.locator('#role-pastor')).toBeChecked();
    await expect(page.locator('#accessPreviewBody [data-permission="notes.read"][data-allowed="true"]')).toBeVisible();
    await page.locator('[data-cy="role-card"][data-role="administrator"]').scrollIntoViewIfNeeded();
    await settle(page, 600);

    await captureScreen(page, testInfo, {
      name: 'admin-user-roles',
      title: 'Give Someone More Than One Role',
      category: 'Admin & Settings',
      purpose: 'Blog post on roles: a small-church pastor who also runs the system holds two roles, with the result listed beside them',
      usedIn: ['website'],
    });
  });
});
