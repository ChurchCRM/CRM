import { expect, type Page, test } from '@playwright/test';

import { captureScreen, defineCapture } from '../support/capture';
import { humanClick, settle } from '../support/human';

// The default headless shell has no PDF viewer. The full Chromium build
// renders the generated statement in Chrome's own viewer (the same approach
// as directory-booklet.spec.ts).
test.use({ channel: process.env.BROWSER_CHANNEL || 'chromium' });

const statementsPath = '/finance/reports/giving-statements';

// Demo giving (DemoGivingService) covers the last three calendar years, so
// the previous calendar year is a complete tax year on the demo seed.
const taxYear = new Date().getFullYear() - 1;
const dateStart = `${taxYear}-01-01`;
const dateEnd = `${taxYear}-12-31`;

async function openStatements(page: Page): Promise<void> {
  await page.goto(statementsPath);
  await expect(page.locator('#givingReportForm')).toBeVisible({ timeout: 15000 });
  // The date and family filters live in the "Narrow the list" collapse. The
  // toggle is only rendered when the page opens with a preview summary
  // (preview=1), which starts the filters collapsed; on a plain open the
  // filters start expanded and there is no toggle to click. Expand the
  // section only when the date field is not already visible.
  if (!(await page.locator('#DateStart').isVisible())) {
    await humanClick(page.locator('#narrowListToggle'));
  }
  await page.locator('#DateStart').fill(dateStart);
  await expect(page.locator('#DateStart')).toHaveValue(dateStart);
  await page.locator('#DateEnd').fill(dateEnd);
  await expect(page.locator('#DateEnd')).toHaveValue(dateEnd);
}

/**
 * Run the page's own Preview action and read the summary popup it shows.
 * The popup stays open for the capture: it is the completed preview.
 */
async function previewAll(page: Page): Promise<{ statements: number; gifts: number }> {
  await humanClick(page.locator('#previewReport'));
  const modal = page.locator('#givingPreviewModal');
  await expect(modal).toBeVisible({ timeout: 15000 });
  const statements = Number(await page.locator('#modalStatements').innerText());
  const gifts = Number(await page.locator('#modalGifts').innerText());
  return { statements, gifts };
}

/** Gift count for one family from the same preview endpoint the page posts to. */
async function previewFamilyGifts(page: Page, familyId: string): Promise<number> {
  const response = await page.context().request.post(`${statementsPath}/preview`, {
    form: { DateStart: dateStart, DateEnd: dateEnd, datetype: 'Payment', family: familyId },
  });
  expect(response.ok()).toBeTruthy();
  const summary = (await response.json()) as { gifts: number };
  return summary.gifts;
}

test.describe('Giving statement run', () => {
  const runCapture = defineCapture({
    name: 'giving-statement-run',
    title: 'Generate year-end giving statements',
    category: 'Finance & Giving',
    purpose:
      'Show a treasurer setting the calendar tax year on the Giving Statements page and generating statements for the households that gave',
  });
  test('giving-statement-run', runCapture, async ({ page }, testInfo) => {
    await openStatements(page);
    const { statements, gifts } = await previewAll(page);
    expect(statements).toBeGreaterThan(0);
    expect(gifts).toBeGreaterThan(0);
    // The preview popup is fixed in the viewport; scrolling the form back
    // to the top puts the calendar tax year dates in frame behind it.
    await page.evaluate(() => window.scrollTo(0, 0));
    await settle(page, 700);

    await captureScreen(page, testInfo, runCapture);
  });

  const statementCapture = defineCapture({
    name: 'giving-statement-run-pdf',
    title: 'Finished giving statement',
    category: 'Finance & Giving',
    purpose:
      'Show one finished giving statement with the no goods or services disclosure printed under its totals',
  });
  test('giving-statement-run-pdf', statementCapture, async ({ page }, testInfo) => {
    await openStatements(page);

    // Pick a household whose statement fits on one page, so the disclosure
    // under the totals is in frame: a monthly giver has about twelve gift
    // rows in a year, a weekly giver about fifty-two. The family list comes
    // from the page's own filter; gift counts from its preview endpoint.
    const familyIds = await page
      .locator('#family option')
      .evaluateAll((options) =>
        options.map((option) => (option as HTMLOptionElement).value).filter((value) => value !== '')
      );
    // Search the whole family list: the first families on the demo seed
    // are weekly givers whose statements run to several pages, so a
    // one-page household can sit well past the first screen of options.
    // A household above the gift cap is never used as a fallback: its
    // totals and disclosure land past page one, out of frame.
    let familyId = '';
    for (const candidate of familyIds) {
      const gifts = await previewFamilyGifts(page, candidate);
      if (gifts >= 1 && gifts <= 20) {
        familyId = candidate;
        break;
      }
    }
    expect(familyId, 'a household with 1-20 gifts in the tax year, so its statement fits on one page').not.toBe('');

    const response = await page
      .context()
      .request.get(`${statementsPath}/download?familyId=${familyId}&year=${taxYear}`);
    expect(response.ok()).toBeTruthy();
    expect(response.headers()['content-type']).toContain('application/pdf');
    const pdf = await response.body();
    expect(pdf.subarray(0, 4).toString()).toBe('%PDF');

    // The statement downloads; serve the same file back so the viewer can
    // open it on its only page, where the totals and disclosure sit.
    await page.route('**/giving-statement.pdf', (route) =>
      route.fulfill({ body: pdf, contentType: 'application/pdf' })
    );
    await page.goto('/giving-statement.pdf#page=1&toolbar=0&view=Fit');
    await settle(page, 3000);

    await captureScreen(page, testInfo, statementCapture);
  });
});
