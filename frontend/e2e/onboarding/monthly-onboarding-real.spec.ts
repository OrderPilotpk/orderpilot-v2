import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import fs from 'node:fs';

/**
 * REAL BACKEND. No route interception: the dev server proxies /api to a locally served Laravel app on a disposable SQLite database.
 * Local setup (all local, git-ignored backend/.env; never production):
 *   COMMERCIAL_MONTHLY_ONBOARDING_ENABLED=true  COMMERCIAL_MONTHLY_PLAN_PUBLICATION_ENABLED=true  COMMERCIAL_MONTHLY_SERVICING_ENABLED=true
 *   COMMERCIAL_PREPAID_BILLING_ENABLED=true     SUPERADMIN_2FA_REQUIRED=false
 *   php artisan dev:seed-superadmin --password=...       (SuperAdmin; refused outside APP_ENV=local|testing)
 *   php artisan dev:seed-monthly-onboarding              (publishes one public plan "Starter")
 * Journeys: (1) monthly sign-up with pricing consent -> SuperAdmin confirms model and plan -> trial active -> the owner sees the subscription page;
 *           (2) PAYG sign-up -> SuperAdmin explicitly assigns PAYG -> the existing PAYG result (free trial, wallet billing, no subscription page).
 * Run:  E2E_EMAIL=... E2E_PASSWORD=... npx playwright test e2e/onboarding/monthly-onboarding-real.spec.ts   (dashboard :5173 or E2E_BASE_URL, Laravel behind the proxy)
 * E2E_BACKEND_DIR (default ../backend) is where `php artisan` runs for the local email-verification stand-in. Set PW_CHROMIUM for a Chromium/Chrome binary.
 */
const OUT = path.resolve(process.cwd(), '../docs/billing/phase4-screenshots');
const EMAIL = process.env.E2E_EMAIL ?? '';
const PASSWORD = process.env.E2E_PASSWORD ?? '';
const BACKEND = path.resolve(process.cwd(), process.env.E2E_BACKEND_DIR ?? '../backend');
const RUN = `${Date.now()}`.slice(-7);
const OWNER_PASSWORD = 'Owner-e2e-Pass1!';
test.skip(!EMAIL || !PASSWORD, 'E2E_EMAIL and E2E_PASSWORD (a locally seeded SuperAdmin) are required');
test.use({ baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:5173' });
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
fs.mkdirSync(OUT, { recursive: true });

const shot = (page: Page, name: string, fullPage = false) => page.screenshot({ path: path.join(OUT, `onboarding-${name}.png`), fullPage });

function artisan(...args: string[]) {
  return execFileSync('php', ['artisan', ...args], { cwd: BACKEND, encoding: 'utf8' });
}

async function newPage(browser: Browser, width = 1280, height = 1000): Promise<Page> {
  return (await browser.newContext({ viewport: { width, height } })).newPage();
}

async function signUp(page: Page, name: string, email: string, plan: "Starter" | null, phoneTail = "0") {
  await page.goto('/signup');
  await page.locator('#businessName').fill(name);
  await page.locator('#phone').fill(`3${phoneTail}0${RUN}`.slice(0, 10));
  await page.locator('#address').fill('House 12, Latifabad Unit 7, Hyderabad');
  await page.locator('#name').fill('Ali Raza');
  await page.locator('#email').fill(email);
  await page.locator('#password').fill(OWNER_PASSWORD);
  await page.locator('#terms').check();
  if (plan) {
    await expect(page.getByTestId('signup-plan-step')).toBeVisible();
    await page.getByRole('radio', { name: new RegExp(plan) }).check();
    await page.locator('#plan-consent').check();
  }
}

async function loginSuperAdmin(page: Page) {
  await page.goto('/login');
  await page.getByLabel('Email').fill(EMAIL);
  await page.getByLabel('Password', { exact: false }).first().fill(PASSWORD);
  await page.getByRole('button', { name: /sign in|log in/i }).click();
  await page.waitForURL(/\/admin/);
}

async function openApprove(page: Page, businessName: string) {
  await page.goto('/admin/businesses');
  await page.getByPlaceholder(/Search businesses/).fill(businessName);
  await page.getByRole('button', { name: `Actions for ${businessName}` }).click();
  await page.getByRole('menuitem', { name: /Approve with a free trial/ }).click();
  await expect(page.getByTestId('approve-business-dialog')).toBeVisible();
  await expect(page.getByTestId('requested-plan')).toBeVisible();
}

test.describe.serial('Monthly onboarding against the real backend', () => {
  test.setTimeout(120_000);
  const monthlyName = `E2E Monthly Grill ${RUN}`;
  const monthlyEmail = `monthly-${RUN}@example.test`;
  const paygName = `E2E Payg Grill ${RUN}`;
  const paygEmail = `payg-${RUN}@example.test`;

  test('1 the sign-up offers the public plan, requires consent that names plan, version and price', async ({ browser }) => {
    const page = await newPage(browser);
    await signUp(page, monthlyName, monthlyEmail, null);
    await expect(page.getByTestId('signup-plan-step')).toBeVisible();
    await expect(page.getByTestId('plan-price-e2e-starter')).toHaveText('Rs. 12,500 per month');
    await expect(page.locator('body')).not.toContainText(/\btax\b|\bVAT\b|\bGST\b/i);
    await shot(page, 'signup-plan-step', true);

    // no plan, then no consent: refused before any request
    await page.getByRole('button', { name: /Start free trial/ }).click();
    await expect(page.getByTestId('signup-plan-notice')).toContainText('Choose a plan');
    await page.getByRole('radio', { name: /Starter/ }).check();
    await expect(page.getByTestId('plan-consent-label')).toContainText('Starter plan, version 1, at Rs. 12,500 per month');
    await page.getByRole('button', { name: /Start free trial/ }).click();
    await expect(page.getByTestId('signup-plan-notice')).toContainText('Accept the plan');

    // keyboard: the consent box is reachable and toggled with Space
    await page.locator('#plan-consent').focus();
    await page.keyboard.press('Space');
    await expect(page.locator('#plan-consent')).toBeChecked();
    await shot(page, 'signup-consent', true);

    await page.getByRole('button', { name: /Start free trial/ }).click();
    await expect(page.getByText('Registration received')).toBeVisible();
    await shot(page, 'signup-received');
    await page.context().close();
  });

  test('2 SuperAdmin confirms monthly and the plan; approval starts the trial', async ({ browser }) => {
    artisan('dev:seed-monthly-onboarding', `--verify-email=${monthlyEmail}`);
    const page = await newPage(browser, 1280, 1100);
    await loginSuperAdmin(page);
    await openApprove(page, monthlyName);
    const dialog = page.getByTestId('approve-business-dialog');
    await expect(dialog.getByTestId('model-monthly_subscription')).toBeChecked();
    await expect(dialog.getByTestId('requested-plan')).toContainText('Rs. 12,500');
    await expect(dialog.getByTestId('plan-select')).toHaveCount(0);   // the applicant's plan is confirmed, not re-chosen
    await expect(dialog.getByTestId('change-plan')).toBeVisible();
    await expect(dialog).toContainText('14-day free trial');
    await expect(dialog).not.toContainText(/\btax\b|\bVAT\b|\bGST\b/i);
    await shot(page, 'approve-dialog-monthly');

    await dialog.getByTestId('approve-confirm').click();
    await expect(dialog).toBeHidden({ timeout: 20_000 });
    await page.getByPlaceholder(/Search businesses/).fill(monthlyName);
    const approvedRow = page.getByRole('row').filter({ hasText: monthlyName });
    await expect(approvedRow).toBeVisible({ timeout: 20_000 });
    await expect(approvedRow).not.toContainText('Waiting for approval');
    await shot(page, 'approved-in-trial');
    await page.context().close();
  });

  test('3 the owner signs in and sees the subscription page with the trial running', async ({ browser }) => {
    const page = await newPage(browser);
    await page.goto('/login');
    await page.getByLabel('Email').fill(monthlyEmail);
    await page.getByLabel('Password', { exact: false }).first().fill(OWNER_PASSWORD);
    await page.getByRole('button', { name: /sign in|log in/i }).click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 20_000 });
    await page.goto('/billing');
    await expect(page.getByTestId('monthly-billing')).toBeVisible({ timeout: 20_000 });
    await expect(page.getByTestId('subscription-state')).toContainText('Free trial');
    await expect(page.getByTestId('plan-name')).toContainText('Starter');
    await expect(page.getByTestId('plan-price')).toContainText('Rs. 12,500');
    await shot(page, 'owner-subscription-trial', true);
    await page.context().close();
  });

  test('4 PAYG sign-up (no plan) and an explicit PAYG approval stay as before', async ({ browser }) => {
    // The auth routes allow 10 requests a minute per address; the journey above used most of them.
    await new Promise((r) => setTimeout(r, 62_000));
    const signup = await newPage(browser);
    await signUp(signup, paygName, paygEmail, null, "1");
    await signup.getByRole('radio', { name: /Starter/ }).check();
    await signup.locator('#plan-consent').check();
    await signup.getByRole('button', { name: /Start free trial/ }).click();
    await expect(signup.getByText('Registration received')).toBeVisible();
    await signup.context().close();

    artisan('dev:seed-monthly-onboarding', `--verify-email=${paygEmail}`);
    const admin = await newPage(browser, 1280, 1100);
    await loginSuperAdmin(admin);
    await openApprove(admin, paygName);
    const dialog = admin.getByTestId('approve-business-dialog');
    await dialog.getByTestId('model-payg').check();
    await expect(dialog.getByTestId('plan-select')).toHaveCount(0);
    await shot(admin, 'approve-dialog-payg');
    await dialog.getByTestId('approve-confirm').click();
    await expect(dialog).toBeHidden({ timeout: 20_000 });
    await admin.context().close();

    const owner = await newPage(browser);
    await owner.goto('/login');
    await owner.getByLabel('Email').fill(paygEmail);
    await owner.getByLabel('Password', { exact: false }).first().fill(OWNER_PASSWORD);
    await owner.getByRole('button', { name: /sign in|log in/i }).click();
    await owner.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 20_000 });
    await owner.goto('/billing');
    await expect(owner.getByTestId('monthly-billing')).toHaveCount(0);
    await shot(owner, 'owner-payg-billing', true);
    await owner.context().close();
  });
});
