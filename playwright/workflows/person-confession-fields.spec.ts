import { expect, type Page, test } from '@playwright/test';

import { captureScreen } from '../support/capture';
import { ADMIN_PERSON_ID } from '../support/env';
import { humanClick, humanSelect, humanType } from '../support/human';

const EDITOR = '/admin/people/custom-fields';
const CONFESSOR = { name: 'Confessor', type: '9' };
const LAST_CONFESSION = { name: 'Last Confession Date', type: '2' };
const NOTES_PERMISSION = '9';

function fieldRow(page: Page, name: string) {
  return page.locator('tr').filter({ has: page.locator(`input[value="${name}"]`) });
}

async function prepareField(page: Page, field: typeof CONFESSOR): Promise<void> {
  await humanSelect(page.locator('#newFieldType'), field.type);
  await humanType(page.locator('#newFieldName'), field.name);
  await humanSelect(page.locator('select[name="newFieldSec"]'), NOTES_PERMISSION);
}

async function addField(page: Page, name: string, fieldIds: string[]): Promise<void> {
  await humanClick(page.locator('button[name="addField"]'));
  const id = await fieldRow(page, name).locator('.js-delete-field').getAttribute('data-field-id');
  if (!id) {
    throw new Error(`Missing custom field ID for ${name}`);
  }
  fieldIds.push(id);
}

async function frameCard(page: Page, anchor: string): Promise<void> {
  await page.locator(anchor).evaluate((element) => {
    const align = () => element.closest('.card')?.scrollIntoView({ block: 'center', behavior: 'instant' });
    window.addEventListener('resize', align);
    align();
  });
}

const shots = [
  {
    stage: 'confessor',
    light: { name: 'person-confessor-field-create', usedIn: ['website'] },
    dark: { name: 'person-confessor-field-create-dark', usedIn: ['website'] },
    title: 'Create the Confessor Field',
    purpose: 'Show blog readers how to choose Person from Group and restrict the confessor field to users with Notes access',
  },
  {
    stage: 'date',
    light: { name: 'person-confession-date-field-create', usedIn: ['website'] },
    dark: { name: 'person-confession-date-field-create-dark', usedIn: ['website'] },
    title: 'Create the Last Confession Date Field',
    purpose: 'Show blog readers how to add a Date field with the same Notes permission',
  },
  {
    stage: 'configuration',
    light: { name: 'person-confession-fields-configured', usedIn: ['website'] },
    dark: { name: 'person-confession-fields-configured-dark', usedIn: ['website'] },
    title: 'Configure the Confession Fields',
    purpose: 'Show blog readers where to set Clergy as the source of confessor choices and check the permission on both fields',
  },
  {
    stage: 'person-editor',
    light: { name: 'person-confession-fields-in-editor', usedIn: ['website'] },
    dark: { name: 'person-confession-fields-in-editor-dark', usedIn: ['website'] },
    title: 'Record Confession Details in the Person Editor',
    purpose: 'Show blog readers where to select a confessor and enter the last confession date on a person record',
  },
] as const;

for (const shot of shots) {
  for (const dark of [false, true]) {
    const capture = dark ? shot.dark : shot.light;
    test(capture.name, async ({ page }, testInfo) => {
      const fieldIds: string[] = [];
      const themeSetting = `/api/user/${ADMIN_PERSON_ID}/setting/ui.style`;
      await page.goto(EDITOR);
      const previousTheme = await page.locator('html').getAttribute('data-theme-mode');

      try {
        await expect(await page.request.post(themeSetting, { data: { value: dark ? 'dark' : 'default' } })).toBeOK();
        await page.reload();
        await expect(page.locator('html')).toHaveAttribute('data-theme-mode', dark ? 'dark' : 'default');

        await prepareField(page, CONFESSOR);
        if (shot.stage !== 'confessor') {
          await addField(page, CONFESSOR.name, fieldIds);
          await prepareField(page, LAST_CONFESSION);
        }
        if (shot.stage === 'configuration' || shot.stage === 'person-editor') {
          await addField(page, LAST_CONFESSION.name, fieldIds);
          const clergy = fieldRow(page, CONFESSOR.name).locator('select[name$="[special]"]');
          await humanSelect(clergy, { label: 'Clergy' });
          await humanClick(page.locator('button[name="saveChanges"]'));
          await expect(clergy.locator('option:checked')).toHaveText('Clergy');
          for (const field of [CONFESSOR, LAST_CONFESSION]) {
            await expect(fieldRow(page, field.name).locator('select[name$="[fieldSecurity]"]')).toHaveValue(NOTES_PERMISSION);
          }
        }

        if (shot.stage === 'person-editor') {
          await page.goto('/people/list');
          await humanType(page.locator('.dt-search input'), 'Andrew Baker');
          const profile = page.locator('#members tbody a[href*="/people/view/"]', { hasText: /^Andrew Baker$/ });
          await expect(profile).toBeVisible();
          const personId = (await profile.getAttribute('href'))?.match(/\/people\/view\/(\d+)$/)?.[1];
          expect(personId).toBeTruthy();
          await page.goto(`/PersonEditor.php?PersonID=${personId}`);

          const confessor = page.getByLabel(CONFESSOR.name, { exact: true });
          const date = page.getByLabel(LAST_CONFESSION.name, { exact: true });
          await humanSelect(confessor, { label: 'Andrew Adams' });
          await humanType(date, '2026-11-15');
          await date.press('Tab');
          await expect(page.locator('.datepicker-dropdown')).toBeHidden();
          await expect(confessor.locator('option:checked')).toHaveText('Andrew Adams');
          await expect(date).toHaveValue('2026-11-15');
          await frameCard(page, `#${fieldIds[0]}`);
        } else {
          await frameCard(
            page,
            shot.stage === 'configuration' ? `.js-delete-field[data-field-id="${fieldIds[0]}"]` : '#newFieldType'
          );
          if (shot.stage === 'configuration') {
            await page.addStyleTag({
              content: `
                @media (max-width: 575px) {
                  form[data-custom-field-type="person"] table { width: 600px; zoom: 0.6; }
                  form[data-custom-field-type="person"] table input[type="text"] { min-width: 150px; }
                }
              `,
            });
          }
        }

        await captureScreen(page, testInfo, {
          ...capture,
          title: shot.title,
          purpose: shot.purpose,
          ...(dark ? {} : { dark: shot.dark.name }),
          category: 'People & Families',
        });
      } finally {
        try {
          for (const id of fieldIds) {
            await expect(await page.request.delete(`/admin/api/system/custom-fields/person/${id}`)).toBeOK();
          }
        } finally {
          await expect(await page.request.post(themeSetting, { data: { value: previousTheme ?? 'auto' } })).toBeOK();
        }
      }
    });
  }
}
