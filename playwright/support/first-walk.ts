import type { Page } from '@playwright/test';

import { ADMIN_PERSON_ID } from './env';

/**
 * Marks the welcome tour as skipped for the capture admin, through the same
 * user-settings API the tour's Skip button saves to. With the setting at
 * "skipped" the docked tour card is not rendered on any page, so it never
 * sits over the sidebar or page content in a capture.
 *
 * Call this once after the demo import, before bootstrap.setup.ts saves the
 * storage state that every downstream project reuses.
 */
export async function skipFirstWalk(page: Page): Promise<void> {
  const response = await page.request.post(`/api/user/${ADMIN_PERSON_ID}/setting/ui.first.walk`, {
    data: { value: 'skipped' },
  });

  if (!response.ok()) {
    throw new Error(
      `Failed to set ui.first.walk to "skipped" for user ${ADMIN_PERSON_ID}: ${response.status()} ${await response.text()}`
    );
  }
}
