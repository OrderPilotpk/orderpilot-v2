import { test, expect, type Browser, type Page } from '@playwright/test';
import path from 'node:path';
import fs from 'node:fs';

/**
 * REAL BACKEND. No route interception: the dev server proxies /api to a locally served Laravel app on a disposable SQLite database seeded by
 *   php artisan dev:seed-monthly-subscription --password=... --tag=ui      (refused outside APP_ENV=local|testing)
 * which creates monthly restaurants in the active, grace, expired, cancelled and trial states plus one PAYG restaurant, through the real
 * services. The backend runs with COMMERCIAL_MONTHLY_SERVICING_ENABLED=true (process env, never a committed file).
 *
 * Run:  E2E_PASSWORD=... E2E_TAG=ui E2E_BASE_URL=http://localhost:5183 npx playwright test e2e/ui-consistency/shell-real.spec.ts
 * Set PW_CHROMIUM to a Chromium/Chrome executable if the bundled one is not installed.
 */
const OUT = path.resolve(process.cwd(), process.env.E2E_SHOT_DIR ?? '../docs/billing/phase4-screenshots');
const PASSWORD = process.env.E2E_PASSWORD ?? '';
const TAG = process.env.E2E_TAG ?? 'ui';
test.skip(!PASSWORD, 'E2E_PASSWORD (the password given to dev:seed-monthly-subscription) is required');
test.use({ baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:5173' });
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
fs.mkdirSync(OUT, { recursive: true });

const shot = (page: Page, name: string) => page.screenshot({ path: path.join(OUT, `shell-${name}.png`), fullPage: false });

async function signIn(browser: Browser, scenario: string): Promise<Page> {
  const page = await (await browser.newContext({ viewport: { width: 1360, height: 900 } })).newPage();
  await page.goto('/login');
  await page.getByLabel('Email').fill(`owner-${scenario}-${TAG}@example.test`);
  await page.getByLabel('Password', { exact: false }).first().fill(PASSWORD);
  await page.getByRole('button', { name: /sign in|log in/i }).click();
  await page.waitForURL((url) => !url.pathname.startsWith('/login'));
  await page.goto('/dashboard');
  await expect(page.getByRole('complementary').first()).toBeVisible({ timeout: 20_000 });
  return page;
}

const WALLET_WORDS = /wallet|commission|top-?up|add funds/i;

async function expectNoWalletOrLegacyCopy(page: Page) {
  const banner = page.getByTestId('monthly-subscription-banner');
  if (await banner.count()) await expect(banner).not.toContainText(WALLET_WORDS);
  await expect(page.locator('body')).not.toContainText(/SaaS subscription|Renew \/ Manage Plan|Add Wallet Funds/);
  await expect(page.getByTestId('wallet-banner')).toHaveCount(0);
  await expect(page.getByTestId('commercial-access-banner')).toHaveCount(0);
}

test.describe.serial('App shell terminology, banners and chip against the real backend', () => {
  test('trial: subscription terms, info banner, validity chip, no wallet copy', async ({ browser }) => {
    const page = await signIn(browser, 'trial');
    const banner = page.getByTestId('monthly-subscription-banner');
    await expect(banner).toHaveAttribute('data-state', 'trialing');
    await expect(banner).toContainText('Your free trial ends on');
    await expect(page.getByTestId('monthly-validity-chip')).toContainText('Trial until');
    await expect(page.getByRole('link', { name: 'Billing', exact: true }).first()).toBeVisible();
    await expect(page.getByText('Wallet & Billing')).toHaveCount(0);
    await expectNoWalletOrLegacyCopy(page);
    await shot(page, 'trial');
    await page.getByTestId('monthly-banner-cta').click();
    await expect(page).toHaveURL(/\/billing$/);
    await expect(page.getByTestId('monthly-billing')).toBeVisible();
    await expect(page.getByRole('heading', { level: 1, name: 'Billing' }).first()).toBeVisible();
    await page.context().close();
  });

  test('active with a renewal invoice: renewal banner, paid-until chip, AI usage where the AI status is', async ({ browser }) => {
    const page = await signIn(browser, 'active');
    const banner = page.getByTestId('monthly-subscription-banner');
    await expect(banner).toHaveAttribute('data-state', 'renewal_due');
    await expect(banner).toContainText('renewal invoice is ready');
    await expect(page.getByTestId('monthly-validity-chip')).toContainText('Paid until');
    await expectNoWalletOrLegacyCopy(page);
    await shot(page, 'active');
    // The compact AI usage line in the AI settings.
    await page.goto('/settings?tab=ai');
    await expect(page.getByTestId('ai-usage-indicator')).toContainText('37 of 100 AI replies used today');
    await expect(page.getByTestId('ai-usage-indicator').getByRole('progressbar')).toHaveAttribute('aria-valuenow', '37');
    await expect(page.locator('body')).not.toContainText(/top up your wallet/i);
    await shot(page, 'ai-usage');
    // A feature that is not in the plan shows a clear locked state with the right reason (no dead controls).
    await page.goto('/knowledge');
    const locked = page.getByTestId('premium-locked');
    await expect(locked).toHaveAttribute('data-monthly-reason', 'not_in_plan', { timeout: 20_000 });
    await expect(locked).toContainText('not included in your current plan');
    await expect(locked).not.toContainText(WALLET_WORDS);
    await shot(page, 'locked-not-in-plan');
    await page.context().close();
  });

  test('grace: warning banner with the pay-by date, chip says pay by', async ({ browser }) => {
    const page = await signIn(browser, 'grace');
    const banner = page.getByTestId('monthly-subscription-banner');
    await expect(banner).toHaveAttribute('data-state', 'grace');
    await expect(banner).toContainText('Your payment is overdue');
    await expect(page.getByTestId('monthly-validity-chip')).toContainText('Pay by');
    await expectNoWalletOrLegacyCopy(page);
    await shot(page, 'grace');
    await page.context().close();
  });

  test('expired: what stops and what continues, locked feature names the inactive subscription', async ({ browser }) => {
    const page = await signIn(browser, 'expired');
    const banner = page.getByTestId('monthly-subscription-banner');
    await expect(banner).toHaveAttribute('data-state', 'expired');
    await expect(banner).toContainText('New orders and the AI assistant are stopped');
    await expect(banner).toContainText('public menu');
    await expect(page.getByTestId('monthly-validity-chip')).toContainText('Ended');
    await expectNoWalletOrLegacyCopy(page);
    await shot(page, 'expired');
    await page.goto('/analytics');
    const locked = page.getByTestId('premium-locked');
    await expect(locked).toHaveAttribute('data-monthly-reason', 'subscription_inactive', { timeout: 20_000 });
    await expect(locked).toContainText('subscription is not active');
    await expect(locked.getByRole('link', { name: 'Open billing' })).toHaveAttribute('href', '/billing');
    await shot(page, 'locked-inactive');
    await page.context().close();
  });

  test('cancelled: cancelled banner and chip', async ({ browser }) => {
    const page = await signIn(browser, 'cancelled');
    const banner = page.getByTestId('monthly-subscription-banner');
    await expect(banner).toHaveAttribute('data-state', 'cancelled');
    await expect(banner).toContainText('Your subscription was cancelled');
    await expect(page.getByTestId('monthly-validity-chip')).toContainText('Cancelled');
    await expectNoWalletOrLegacyCopy(page);
    await shot(page, 'cancelled');
    await page.context().close();
  });

  test('PAYG: wallet experience is unchanged, no subscription banner, chip or call', async ({ browser }) => {
    const page = await signIn(browser, 'payg');
    const subscriptionCalls: string[] = [];
    page.on('request', (r) => {
      const { pathname } = new URL(r.url());
      if (pathname.startsWith('/api/') && pathname.includes('/billing/subscription')) subscriptionCalls.push(pathname);
    });
    await expect(page.getByRole('link', { name: 'Wallet & Billing' }).first()).toBeVisible();
    await expect(page.getByTestId('monthly-subscription-banner')).toHaveCount(0);
    await expect(page.getByTestId('monthly-validity-chip')).toHaveCount(0);
    await shot(page, 'payg');
    await page.getByRole('link', { name: 'Wallet & Billing' }).first().click();
    await expect(page.getByTestId('billing-page')).toBeVisible();
    await expect(page.getByTestId('monthly-billing')).toHaveCount(0);
    await expect(page.getByRole('heading', { level: 1, name: 'Wallet & Billing' }).first()).toBeVisible();
    await page.goto('/settings?tab=ai');
    await expect(page.getByTestId('ai-usage-indicator')).toHaveCount(0);
    expect(subscriptionCalls).toEqual([]);
    await page.context().close();
  });
});
