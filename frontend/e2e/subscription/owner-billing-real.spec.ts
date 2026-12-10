import { test, expect, type Browser, type Page } from '@playwright/test';
import path from 'node:path';
import fs from 'node:fs';

/**
 * REAL BACKEND. No route interception: the dev server proxies /api to a locally served Laravel app on a disposable SQLite database seeded by
 *   php artisan dev:seed-monthly-subscription --password=...      (refused outside APP_ENV=local|testing)
 * with COMMERCIAL_MONTHLY_SERVICING_ENABLED=true in the local git-ignored .env. The seeder uses the real services
 * (SubscriptionService::start, SubscriptionInvoiceService::issueDue, SubscriptionPaymentService submit/verify/reject), so the
 * active, grace and expired restaurants below are in those states because of their real coverage periods.
 *
 * Each run pays the expired restaurant's invoice, so seed fresh data per run (a new --tag, passed as E2E_TAG).
 * Run:  E2E_PASSWORD=... npx playwright test e2e/subscription/owner-billing-real.spec.ts   (dashboard on :5173, Laravel on :8000)
 * E2E_BASE_URL overrides the dashboard origin (default http://localhost:5173). Set PW_CHROMIUM to a Chromium/Chrome executable if the bundled one is not installed. E2E_TAG defaults to "e2e".
 */
const OUT = path.resolve(process.cwd(), process.env.E2E_SHOT_DIR ?? '../docs/billing/phase3-screenshots');
const PASSWORD = process.env.E2E_PASSWORD ?? '';
const TAG = process.env.E2E_TAG ?? 'e2e';
test.skip(!PASSWORD, 'E2E_PASSWORD (the password given to dev:seed-monthly-subscription) is required');
test.use({ baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:5173' });
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
fs.mkdirSync(OUT, { recursive: true });

const shot = (page: Page, name: string) => page.screenshot({ path: path.join(OUT, `owner-billing-${name}.png`), fullPage: true });
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
const SHARED_REF = `E2E-REF-${Date.now()}`;

async function signIn(browser: Browser, who: 'owner' | 'manager', scenario: string): Promise<Page> {
  const page = await (await browser.newContext({ viewport: { width: 1280, height: 900 } })).newPage();
  await page.goto('/login');
  await page.getByLabel('Email').fill(`${who}-${scenario}-${TAG}@example.test`);
  await page.getByLabel('Password', { exact: false }).first().fill(PASSWORD);
  await page.getByRole('button', { name: /sign in|log in/i }).click();
  await page.waitForURL((url) => !url.pathname.startsWith('/login'));
  await page.goto('/billing');
  await expect(page.getByTestId('monthly-billing')).toBeVisible({ timeout: 20_000 });
  return page;
}

async function fillPayDialog(page: Page, reference: string) {
  const dialog = page.getByTestId('pay-invoice-dialog');
  await expect(dialog).toBeVisible();
  await dialog.getByRole('radio').first().check();
  await dialog.getByLabel('Transaction reference').fill(reference);
  await dialog.getByTestId('proof-input').setInputFiles({ name: 'proof.png', mimeType: 'image/png', buffer: PNG });
  await dialog.getByTestId('consent').check();
  return dialog;
}

test.describe.serial('Owner subscription billing against the real backend', () => {
  test('active: status, AI usage, open invoice, PDF and receipt downloads, history', async ({ browser }) => {
    const page = await signIn(browser, 'owner', 'active');
    await expect(page.getByTestId('subscription-state')).toContainText('Active');
    await expect(page.getByTestId('plan-name')).toHaveText('Growth, version 1');
    await expect(page.getByTestId('plan-price')).toContainText('Rs. 15,000.00 per month');
    await expect(page.getByTestId('covered-until')).toBeVisible();
    await expect(page.getByTestId('ai-usage-text')).toContainText('37 of 100');
    await expect(page.getByTestId('open-invoice-number')).toBeVisible();
    // Wait for the history queries too, so the screenshot shows the whole page.
    await expect(page.getByTestId('payment-status-verified')).toBeVisible();
    await shot(page, 'active');
    await page.getByTestId('ai-usage-card').screenshot({ path: path.join(OUT, 'owner-billing-ai-usage.png') });

    // Download the open invoice as a PDF (a real PDF from the real renderer).
    const [pdf] = await Promise.all([page.waitForEvent('download'), page.getByTestId('download-open-invoice').click()]);
    expect(pdf.suggestedFilename()).toMatch(/^invoice-.*\.pdf$/);
    const pdfBytes = fs.readFileSync((await pdf.path())!);
    expect(pdfBytes.subarray(0, 4).toString()).toBe('%PDF');

    // History: the verified first payment has a receipt and the period it really activated; the rejected attempt is listed.
    const receiptButton = page.locator('[data-testid^="download-receipt-"]').first();
    await expect(receiptButton).toBeVisible();
    await expect(page.locator('[data-testid="invoice-period"]').filter({ hasText: ' to ' }).first()).toBeVisible();
    await expect(page.getByTestId('payment-status-verified')).toBeVisible();
    await expect(page.getByTestId('payment-status-rejected')).toBeVisible();
    const [receipt] = await Promise.all([page.waitForEvent('download'), receiptButton.click()]);
    expect(receipt.suggestedFilename()).toMatch(/^receipt-.*\.pdf$/);
    expect(fs.readFileSync((await receipt.path())!).subarray(0, 4).toString()).toBe('%PDF');
    await page.getByTestId('invoice-history').scrollIntoViewIfNeeded();
    await shot(page, 'invoices-receipt');

    await expect(page.locator('body')).not.toContainText(/\btax\b/i);
    await page.context().close();
  });

  test('a manager is read-only: no pay action, can still download', async ({ browser }) => {
    const page = await signIn(browser, 'manager', 'active');
    await expect(page.getByTestId('manager-readonly')).toBeVisible();
    await expect(page.getByTestId('pay-invoice')).toHaveCount(0);
    await expect(page.getByTestId('download-open-invoice')).toBeVisible();
    await page.context().close();
  });

  test('grace: overdue copy, the pay action stays', async ({ browser }) => {
    const page = await signIn(browser, 'owner', 'grace');
    await expect(page.getByTestId('subscription-state')).toContainText('Payment overdue');
    await expect(page.getByTestId('grace-ends')).toBeVisible();
    await expect(page.getByTestId('pay-invoice')).toBeVisible();
    await shot(page, 'grace');
    await page.context().close();
  });

  test('expired: what stops is said in words, billing still works, pay with proof, then pending', async ({ browser }) => {
    const page = await signIn(browser, 'owner', 'expired');
    await expect(page.getByTestId('subscription-state')).toContainText('Expired');
    await expect(page.getByTestId('subscription-state-copy')).toContainText('New orders and the AI assistant are stopped');
    await expect(page.getByTestId('pay-invoice')).toBeVisible();
    await shot(page, 'expired');

    // The dialog: validation first, then a real submission.
    await page.getByTestId('pay-invoice').click();
    let dialog = page.getByTestId('pay-invoice-dialog');
    await expect(dialog).toBeVisible();
    await dialog.getByTestId('pay-submit').click();
    await expect(dialog.getByTestId('pay-error')).toContainText(/transaction reference/i);
    dialog = await fillPayDialog(page, SHARED_REF);
    await shot(page, 'pay-dialog');
    await dialog.getByTestId('pay-submit').click();
    await expect(dialog.getByTestId('pay-invoice-done')).toContainText('waiting to be verified');
    await dialog.getByRole('button', { name: 'Done' }).click();
    await expect(dialog).toHaveCount(0);

    await expect(page.getByTestId('payment-pending-notice')).toBeVisible();
    await expect(page.getByTestId('pay-invoice')).toHaveCount(0);
    await expect(page.getByTestId('payment-status-pending_verification')).toBeVisible();
    await expect(page.getByTestId('subscription-state')).toContainText('Expired');   // a pending payment never extends access
    await shot(page, 'pending');
    await page.context().close();
  });

  test('a bank reference already used is refused with a clear message', async ({ browser }) => {
    const page = await signIn(browser, 'owner', 'grace');
    await page.getByTestId('pay-invoice').click();
    const dialog = await fillPayDialog(page, SHARED_REF);
    await dialog.getByTestId('pay-submit').click();
    await expect(dialog.getByTestId('pay-error')).toContainText('already been used');
    await expect(dialog.getByTestId('pay-error')).not.toContainText('PAYMENT_REFERENCE_ALREADY_CLAIMED');
    await shot(page, 'pay-dialog-reference-used');
    await page.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByTestId('pay-invoice')).toBeFocused();
    await page.context().close();
  });
});
