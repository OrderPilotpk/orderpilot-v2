import { test, expect, type Browser, type Page } from '@playwright/test';
import path from 'node:path';
import fs from 'node:fs';

/**
 * REAL BACKEND with monthly servicing switched OFF (COMMERCIAL_MONTHLY_SERVICING_ENABLED=false for the API process; default). The screens must
 * learn it up front from the status reads (owner `servicing.enabled`, SuperAdmin `GET /superadmin/subscription-billing/status`), disable and
 * explain the money actions, and never need a refused mutation to find out. Seeded like admin-payments-real.spec.ts / owner-billing-real.spec.ts.
 *
 * Run:  E2E_EMAIL=... E2E_PASSWORD=... E2E_TAG=... npx playwright test e2e/subscription/servicing-off-real.spec.ts
 */
const OUT = path.resolve(process.cwd(), process.env.E2E_SHOT_DIR ?? '../docs/billing/phase3-screenshots');
const EMAIL = process.env.E2E_EMAIL ?? '';
const PASSWORD = process.env.E2E_PASSWORD ?? '';
const TAG = process.env.E2E_TAG ?? 'e2e';
test.skip(!EMAIL || !PASSWORD, 'E2E_EMAIL and E2E_PASSWORD are required');
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
fs.mkdirSync(OUT, { recursive: true });

async function signIn(browser: Browser, email: string): Promise<Page> {
  const page = await (await browser.newContext({ viewport: { width: 1280, height: 900 } })).newPage();
  await page.goto('/login');
  await page.getByLabel('Email').fill(email);
  await page.getByLabel('Password', { exact: false }).first().fill(PASSWORD);
  await page.getByRole('button', { name: /sign in|log in/i }).click();
  return page;
}

test('SuperAdmin: servicing off is explained up front and no money action is offered', async ({ browser }) => {
  const page = await signIn(browser, EMAIL);
  await page.waitForURL(/\/admin/);
  const status = await page.request.get('/api/v1/superadmin/subscription-billing/status');
  expect((await status.json()).data.servicing_enabled).toBe(false);
  await page.goto('/admin/finance?section=subscriptions');
  await expect(page.getByTestId('subscription-payments')).toBeVisible({ timeout: 30_000 });
  await expect(page.getByTestId('servicing-disabled-banner')).toBeVisible();
  await page.getByTestId('review-payment').first().click();
  await expect(page.getByTestId('payment-detail')).toBeVisible();
  await expect(page.getByTestId('action-verify')).toBeDisabled();
  await expect(page.getByTestId('action-reject')).toBeDisabled();
  await expect(page.getByTestId('actions-disabled-note')).toBeVisible();
  await page.screenshot({ path: path.join(OUT, 'servicing-off-admin-detail.png') });
  await page.keyboard.press('Escape');
  await page.getByTestId('sub-view-exceptions').click();
  await expect(page.getByTestId('open-exception')).toBeDisabled();
  await page.screenshot({ path: path.join(OUT, 'servicing-off-admin-exceptions.png') });
  await page.context().close();
});

test('Owner: Pay is disabled with an explanation while reading and downloading still work', async ({ browser }) => {
  const page = await signIn(browser, `owner-grace-${TAG}@example.test`);
  await page.waitForURL((url) => !url.pathname.startsWith('/login'));
  await page.goto('/billing');
  await expect(page.getByTestId('monthly-billing')).toBeVisible({ timeout: 20_000 });
  const pay = page.getByTestId('pay-invoice');
  await expect(pay).toBeVisible();
  await expect(pay).toBeDisabled();
  await expect(page.getByTestId('servicing-off-notice')).toContainText('temporarily unavailable');
  await expect(page.getByTestId('download-open-invoice')).toBeEnabled();
  await page.screenshot({ path: path.join(OUT, 'servicing-off-owner-billing.png'), fullPage: true });
  await page.context().close();
});
