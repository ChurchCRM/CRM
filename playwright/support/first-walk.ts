import type { Page } from '@playwright/test';

import { ADMIN_PERSON_ID } from './env';

/**
 * Marks the first-walk welcome tour as skipped for the capture admin, via
 * the same user-settings API the tour panel itself saves through
 * (POST /api/user/{id}/setting/ui.first.walk — see the data-save-url in
 * src/Include/partials/first-walk.php and FirstWalkService::SETTING).
 *
 * A fresh install starts the tour at the admin's first sign-in
 * (FirstWalkService::startForNewAccount seeds the setting to step "0"),
 * and while the state is a step number the #firstWalk offcanvas is
 * rendered on every staff page and auto-opens on DOMContentLoaded,
 * intercepting pointer events: the marketing-capture-check run
 * 47873738495 (Dec 7, 2026) failed 19 recordings and screenshots with
 * locator.hover timeouts against the open panel. The Cypress suite
 * dismisses the panel page by page when a spec is not about the tour
 * (PR #12836), but a capture run spans dozens of pages across several
 * projects, so the harness settles the state once here instead: with
 * the setting at "skipped" (the value the panel's own Skip tour button
 * saves) the partial renders nothing at all, on any page.
 *
 * Call this once, after the demo data import lands the admin on the
 * People dashboard and before the storageState() save in
 * bootstrap.setup.ts's 'setup-demo-dashboards' test, so the dashboard
 * captures in that test and every downstream recordings/screenshots
 * project inherit a session whose account has no tour to open. This
 * writes only the capture account's own setting, exactly as clicking
 * Skip tour would; product behavior for real users is untouched.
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
