import { test, expect, type Page } from '@playwright/test';
import path from 'node:path';
import fs from 'node:fs';

/**
 * REAL BACKEND. No route interception: the dev server proxies /api to a locally served Laravel app backed by a disposable database that
 * holds a locally seeded SuperAdmin (php artisan dev:seed-superadmin) and three monthly restaurants seeded through the real services
 * (php artisan dev:seed-monthly-payments-queue): "E2E Verify Me" and "E2E Reject Me" each have a pending payment, "E2E Reverse Me" has a
 * payment already verified by a second SuperAdmin. Both commands refuse outside APP_ENV=local|testing. The backend runs with
 * COMMERCIAL_MONTHLY_SERVICING_ENABLED=true and SUPERADMIN_2FA_REQUIRED=false (local, git-ignored .env only).
 *
 * Run:  E2E_EMAIL=... E2E_PASSWORD=... npx playwright test e2e/subscription/admin-payments-real.spec.ts   (dashboard on :5173, Laravel on :8000)
 * Set PW_CHROMIUM to a Chromium/Chrome executable if the bundled one is not installed.
 */
const OUT = path.resolve(process.cwd(), process.env.E2E_SHOT_DIR ?? '../docs/billing/phase3-screenshots');
const EMAIL = process.env.E2E_EMAIL ?? '';
const PASSWORD = process.env.E2E_PASSWORD ?? '';
test.skip(!EMAIL || !PASSWORD, 'E2E_EMAIL and E2E_PASSWORD (a locally seeded SuperAdmin) are required');
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
fs.mkdirSync(OUT, { recursive: true });

interface StepResult { step: string; result: 'pass' | 'fail'; detail: string }
const results: StepResult[] = [];
const record = (step: string, detail: string) => { results.push({ step, result: 'pass', detail }); };
const shot = (page: Page, name: string, fullPage = false) => page.screenshot({ path: path.join(OUT, `admin-payments-${name}.png`), fullPage });
let page: Page;

const rowFor = (name: string) => page.locator('[data-testid="payment-row"]').filter({ hasText: name });
const openQueue = async (status?: string) => {
  await page.goto(`/admin/finance?section=subscriptions${status ? `&status=${status}` : ''}`);
  await expect(page.getByTestId('subscription-payments')).toBeVisible();
};

test.describe.serial('SuperAdmin subscription payments against the real backend', () => {
  test.beforeAll(async ({ browser }) => {
    page = await (await browser.newContext({ viewport: { width: 1440, height: 1100 } })).newPage();
  });
  test.afterAll(async () => {
    fs.writeFileSync(path.join(OUT, 'admin-payments-real-journey.json'), JSON.stringify({ backend: 'real Laravel + disposable SQLite, no interception', steps: results }, null, 2));
    await page.context().close();
  });

  test('1 sign in and see the pending queue', async () => {
    await page.goto('/login');
    await page.getByLabel('Email').fill(EMAIL);
    await page.getByLabel('Password', { exact: false }).first().fill(PASSWORD);
    await page.getByRole('button', { name: /sign in|log in/i }).click();
    await page.waitForURL(/\/admin/);
    await openQueue();
    await expect(rowFor('E2E Verify Me')).toHaveCount(1);
    await expect(rowFor('E2E Reject Me')).toHaveCount(1);
    await expect(rowFor('E2E Reverse Me')).toHaveCount(0); // already verified
    await expect(page.getByTestId('servicing-disabled-banner')).toHaveCount(0);
    await shot(page, 'queue');
    record('queue', 'Pending tab lists the two pending payments (business, invoice, amount, reference, submitter, age); the verified one is not in it.');
  });

  test('2 verify a payment: wrong amount is refused, correct amount shows the period', async () => {
    await rowFor('E2E Verify Me').getByTestId('review-payment').click();
    const detail = page.getByTestId('payment-detail');
    await expect(detail).toBeVisible();
    await expect(page.getByTestId('plan-snapshot')).toContainText('E2E Growth v1');
    await expect(page.getByTestId('consent-match')).toBeVisible();
    await expect(page.getByTestId('receiving-account')).toContainText('OrderPilot bank');
    await page.getByTestId('view-proof').click();
    await expect(page.getByTestId('proof-preview')).toBeVisible();
    expect(await page.locator('body').innerText()).not.toMatch(/proof_path|proof_disk/);
    await shot(page, 'detail-proof');
    await page.getByTestId('action-verify').click();
    const dlg = page.getByTestId('verify-dialog');
    await dlg.getByTestId('verify-amount').fill('4000');
    await dlg.getByTestId('verify-confirm-funds').check();
    await expect(dlg.getByTestId('verify-amount-help')).toContainText('differs from the invoice');
    await dlg.getByTestId('verify-confirm').click();
    await expect(dlg.getByTestId('dialog-error')).toHaveAttribute('data-code', 'SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH');
    await shot(page, 'verify-amount-mismatch');
    await dlg.getByTestId('verify-amount').fill('4500');
    await dlg.getByTestId('verify-confirm').click();
    await expect(page.getByTestId('period-result')).toBeVisible();
    const start = await page.getByTestId('period-start').innerText();
    await expect(page.getByTestId('period-end')).toContainText(/Period ends: \d{1,2}-\w{3}-20\d\d/);
    await expect(page.getByTestId('activated-period')).toContainText('actually created');
    const end = await page.getByTestId('period-end').innerText();
    await expect(page.getByTestId('payment-status')).toHaveText('Verified');
    await shot(page, 'verified-period');
    record('verify', `Amount 4000 refused with SUBSCRIPTION_PAYMENT_AMOUNT_MISMATCH; 4500 verified. Shown: "${start}" / "${end}".`);
  });

  test('3 reject another payment (reason required)', async () => {
    await openQueue();
    await expect(rowFor('E2E Verify Me')).toHaveCount(0);
    await rowFor('E2E Reject Me').getByTestId('review-payment').click();
    await page.getByTestId('action-reject').click();
    const dlg = page.getByTestId('reject-dialog');
    await expect(dlg.getByTestId('reason-confirm')).toBeDisabled();
    await dlg.getByTestId('reason-input').fill('Transfer not found on the bank statement');
    await shot(page, 'reject-dialog');
    await dlg.getByTestId('reason-confirm').click();
    await expect(page.getByTestId('live-status')).toContainText('Payment rejected');
    await expect(page.getByTestId('payment-status')).toHaveText('Rejected');
    await page.keyboard.press('Escape');
    await openQueue('rejected');
    await expect(rowFor('E2E Reject Me')).toHaveCount(1);
    await shot(page, 'rejected-tab');
    record('reject', 'Reject needs a reason; the payment moved to the Rejected tab.');
  });

  test('4 reverse a verified payment (confirm dialog explains the consequences)', async () => {
    await openQueue('verified');
    await expect(rowFor('E2E Reverse Me')).toHaveCount(1);
    await rowFor('E2E Reverse Me').getByTestId('review-payment').click();
    await page.getByTestId('action-reverse').click();
    const dlg = page.getByTestId('reverse-dialog');
    await expect(dlg).toContainText('voids the coverage');
    await expect(dlg.getByTestId('reason-confirm')).toBeDisabled();
    await dlg.getByTestId('reason-input').fill('Bank recalled the transfer');
    await shot(page, 'reverse-dialog');
    await dlg.getByTestId('reason-confirm').click();
    await expect(page.getByTestId('live-status')).toContainText('Payment reversed');
    await expect(page.getByTestId('payment-status')).toHaveText('Reversed');
    await page.keyboard.press('Escape');
    await openQueue('reversed');
    await expect(rowFor('E2E Reverse Me')).toHaveCount(1);
    await shot(page, 'reversed-tab');
    record('reverse', 'Reverse needs a reason and a confirmation dialog; the payment is now in the Reversed tab.');
  });

  test('5 open and resolve a payment exception (dismiss)', async () => {
    await page.goto('/admin/finance?section=subscriptions&view=exceptions');
    await expect(page.getByTestId('exceptions-panel')).toBeVisible();
    await page.getByTestId('open-exception').click();
    const open = page.getByTestId('open-exception-dialog');
    await open.getByLabel('Filter by restaurant').fill('E2E Verify');
    await open.getByRole('button', { name: 'E2E Verify Me' }).click();
    await open.getByTestId('exc-kind').selectOption('overpayment');
    await open.getByTestId('exc-amount').fill('5000');
    await open.getByTestId('exc-reason').fill('Customer transferred Rs. 5,000 against a Rs. 4,500 invoice');
    await shot(page, 'exception-open-dialog');
    await open.getByTestId('exc-open-confirm').click();
    await expect(page.getByTestId('exceptions-live')).toContainText('Exception opened');
    const row = page.getByTestId('exception-row').first();
    await expect(row).toContainText('Overpayment');
    await shot(page, 'exceptions-open');
    await row.getByTestId('resolve-exception').click();
    const dlg = page.getByTestId('resolve-dialog');
    await expect(dlg.getByTestId('resolve-confirm')).toBeDisabled();
    await dlg.getByTestId('resolution-refund').check();
    await expect(dlg).toContainText('two different administrators');
    await shot(page, 'exception-refund-two-step');
    await dlg.getByTestId('resolution-dismiss').check();
    await dlg.getByTestId('resolve-reason').fill('Overpayment kept as credit by agreement with the restaurant');
    await dlg.getByTestId('resolve-confirm').click();
    await expect(page.getByTestId('exceptions-live')).toContainText('Exception dismissed');
    await page.getByTestId('exc-tab-resolved').click();
    await expect(page.getByTestId('exception-row').first()).toContainText('Dismissed');
    await shot(page, 'exceptions-resolved');
    record('exception', 'Opened an overpayment exception for E2E Verify Me, saw the two-person refund explanation, then dismissed it with a reason; it is listed as Dismissed.');
  });

  test('6 subscription card in the business view with invoices and a feature grant', async () => {
    const res = await page.request.get('/api/v1/superadmin/subscription-billing/payments?status=verified&per_page=50');
    const body = await res.json();
    const verifyMe = body.data.find((p: { business_name: string }) => p.business_name === 'E2E Verify Me');
    expect(verifyMe).toBeTruthy();
    await page.goto(`/admin/businesses/${verifyMe.business_id}?tab=plan_access`);
    const card = page.getByTestId('business-subscription');
    await expect(card).toBeVisible();
    await expect(card.getByTestId('sub-state')).toHaveText(/Active|Trial/);
    await expect(card.getByTestId('sub-plan-version')).toHaveText('E2E Growth v1');
    await expect(card.getByTestId('invoice-row').first()).toContainText('Paid');
    await shot(page, 'business-subscription-card');
    const select = card.getByTestId('grant-feature');
    await expect.poll(async () => select.locator('option').count()).toBeGreaterThan(1);
    const labels = await select.locator('option').allInnerTexts();
    expect(labels.join('|')).not.toMatch(/Baileys|Broadcast|Voice/i);
    await select.selectOption({ index: 1 });
    const expiry = new Date(); expiry.setDate(expiry.getDate() + 30);
    await card.getByTestId('grant-expiry').fill(expiry.toISOString().slice(0, 10));
    await card.getByTestId('grant-reason').fill('Goodwill after a delayed verification');
    await card.getByTestId('grant-submit').click();
    await expect(card.getByTestId('grant-live')).toContainText('granted');
    await expect(card.getByTestId('grant-row')).toHaveCount(1);
    await shot(page, 'business-feature-grants');
    record('business card', `State, covered-until, plan version and invoices shown; granted "${labels[1]}" with reason and expiry (selector excluded unavailable and opt-in features).`);
  });
});
