import { expect, test } from '@playwright/test';
import { captureScreen, defineCapture } from '../support/capture';
import { ADMIN_PERSON_ID } from '../support/env';

const receipt = defineCapture({
  name: 'canada-official-receipt',
  title: 'Canadian official donation receipt',
  category: 'Finance & Giving',
  purpose: 'Show a Canadian treasurer the numbered official donation receipt issued for a donor family, including the eligible amount and authorized signature.',
  usedIn: ['website'],
});

const register = defineCapture({
  name: 'canada-official-receipt-register',
  title: 'Canadian receipt register',
  category: 'Finance & Giving',
  purpose: 'Show how a treasurer tracks issued and cancelled receipts, with the linked replacement numbers visible in the desktop and tablet register.',
  usedIn: ['website'],
});

test.describe.serial('Canadian official receipts', () => {
  let year: string;
  let serial: string;

  test('canada-official-receipt', receipt, async ({ page, browser }, testInfo) => {
    const imported = await page.request.post('/admin/api/demo/load', {
      data: { force: true, profile: 'canada' },
      timeout: 180000,
    });
    expect(imported.ok()).toBeTruthy();
    const result = await imported.json();
    expect(result.success).toBe(true);
    expect(result.givingFailed).toBe(false);
    expect(result.warnings.filter((warning: string) => warning.startsWith('Canada dataset import failed'))).toEqual([]);
    expect(result.imported.receipts, 'Run on a fresh standard demo before loading the Canada profile').toBe(9);
    expect(result.imported.replacements).toBe(1);
    const locale = await page.request.post(`/api/user/${ADMIN_PERSON_ID}/setting/ui.locale`, {
      data: { value: 'en_US' },
    });
    expect(locale.ok()).toBeTruthy();

    await page.goto('/finance/reports/giving-statements?template=canadian');
    year = await page.locator('#calendarYear').inputValue();
    const families = await page.request.get('/api/families/search/MacDonald');
    expect(families.ok()).toBeTruthy();
    const { Families } = await families.json();
    expect(Families).toHaveLength(1);
    const id = Families[0].Id;
    await page.locator('#canadianFamily').selectOption(String(id));
    await page.locator('#canadianReview').click();
    const editorPromise = page.waitForEvent('popup');
    await page.locator('[data-review-gifts]').click();
    const editor = await editorPromise;
    await editor.locator('button[value="separate-zero"]').click();
    await expect(editor.locator('[data-gift-review-saved]')).toBeVisible();
    await editor.close();
    await page.locator('#canadianReview').click();
    await page.locator(`input[name="family[]"][value="${id}"]`).check();
    await expect(page.locator('#canadianIssue')).toBeEnabled();
    await expect(page.locator('#canadianBlocked, #canadianIssueBlocked, #canadianError')).toHaveCount(0);
    await expect(page.locator(`#donor-${id}`)).toHaveValue(/Ian.*MacDonald|MacDonald.*Ian/);
    await page.locator(`#mixed-${id}`).selectOption('no');
    await page.locator(`input[name="donorVerified[${id}]"]`).check();
    for (const name of ['signerAuthorized', 'monetaryOnly', 'receivedDatesVerified']) {
      await page.locator(`input[name="${name}"]`).check();
    }
    await page.locator('#canadianIssue').click();
    await expect(page.locator('#issueSummary')).toHaveClass(/alert-success/);
    const issued = page.locator('#issueResults tr[data-ok="1"]');
    await expect(issued).toHaveCount(1);
    serial = await issued.locator('td').nth(1).innerText();
    const original = await issued.locator('a[href$="/original"]').getAttribute('href');
    if (!original) {
      throw new Error('Issued receipt has no original PDF link');
    }
    const pdf = await page.request.get(original);
    expect(pdf.ok()).toBeTruthy();
    expect(pdf.headers()['content-type']).toContain('application/pdf');
    const bytes = await pdf.body();
    expect(bytes.subarray(0, 5).toString()).toBe('%PDF-');
    expect(bytes.toString('latin1').match(/\/Type\s*\/Page\b/g)).toHaveLength(1);
    // Chromium's PDF viewer paints at device scale 1. Use physical-sized viewports for the 2x output.
    const pdfContext = await browser.newContext({ deviceScaleFactor: 1, viewport: { width: 2880, height: 1800 } });
    try {
      const pdfPage = await pdfContext.newPage();
      await pdfPage.route('**/canada-official-receipt.pdf', (route) => route.fulfill({ body: bytes, contentType: 'application/pdf' }));
      await pdfPage.goto(new URL('/canada-official-receipt.pdf#toolbar=0&view=Fit', page.url()).href);
      await pdfPage.waitForTimeout(7000);
      await captureScreen(pdfPage, testInfo, receipt, 2);
    } finally {
      await pdfContext.close();
    }
  });

  test('canada-official-receipt-register', register, async ({ page }, testInfo) => {
    await page.goto(`/finance/receipts?year=${year}`);
    const table = page.locator('#receiptRegister');
    await expect(table.locator(`tr[data-serial="${serial}"]`)).toContainText('Issued');
    await expect(table.getByText(/Replaces \d/)).toHaveCount(1);
    await expect(table.getByText(/Replaced by \d/)).toHaveCount(1);
    await expect(page.locator('#archiveProblem')).toHaveCount(0);
    await expect(page.locator('#fab-container .fab-button:visible')).toHaveCount(0, { timeout: 15000 });
    await captureScreen(page, testInfo, register);
  });
});
