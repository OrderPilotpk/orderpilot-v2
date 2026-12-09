import { test, expect, type Browser, type Locator, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import fs from 'node:fs';

/**
 * REAL BACKEND + axe-core (WCAG 2.0/2.1 A and AA, including colour-contrast). No route interception. Fails on serious or critical violations.
 * Local setup: disposable SQLite DB seeded with dev:seed-superadmin, dev:seed-monthly-subscription (--tag=ui), dev:seed-monthly-payments-queue
 * (--tag=PQ), dev:seed-monthly-admin-controls (--tag=CTL), dev:seed-billing-model-transitions (--tag=TR), dev:seed-monthly-onboarding; the backend runs with
 * COMMERCIAL_MONTHLY_{SERVICING,ONBOARDING,PLAN_PUBLICATION}_ENABLED=true, COMMERCIAL_PREPAID_BILLING_ENABLED=true, SUPERADMIN_2FA_REQUIRED=false (process env).
 *
 * Run:  E2E_PASSWORD=... E2E_EMAIL=e2e-superadmin@example.test E2E_TAG=ui E2E_DB=<sqlite path> E2E_BASE_URL=http://localhost:5183 \
 *       npx playwright test e2e/ui-consistency/a11y-real.spec.ts
 * The full list of findings (every impact level) is written to docs/billing/phase4-a11y-axe.json.
 */
const PASSWORD = process.env.E2E_PASSWORD ?? '';
const EMAIL = process.env.E2E_EMAIL ?? 'e2e-superadmin@example.test';
const TAG = process.env.E2E_TAG ?? 'ui';
const BACKEND = path.resolve(process.cwd(), process.env.E2E_BACKEND_DIR ?? '../backend');
const RUN = `${Date.now()}`.slice(-7);
test.skip(!PASSWORD, 'E2E_PASSWORD is required');
test.use({ baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:5173' });
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });

interface Finding { screen: string; id: string; impact: string; help: string; nodes: number; targets: string[] }
const findings: Finding[] = [];
const scanned: string[] = [];
const keyboard: { dialog: string; result: string }[] = [];

async function scan(page: Page, screen: string) {
  await page.waitForTimeout(400);
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
  scanned.push(screen);
  for (const v of result.violations) {
    findings.push({ screen, id: v.id, impact: String(v.impact), help: v.help, nodes: v.nodes.length, targets: v.nodes.slice(0, 4).map((n) => n.target.join(' ')) });
  }
  const blocking = result.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical');
  expect(blocking.map((v) => `${v.id}: ${v.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(' | ')}`), `${screen}: serious/critical axe violations`).toEqual([]);
}

/** Opens a dialog with its trigger, then checks the keyboard contract: focus inside, Tab/Shift+Tab never leave, Escape closes, focus returns. */
async function keyboardCheck(page: Page, name: string, trigger: Locator, dialog: Locator) {
  await trigger.focus();
  await page.keyboard.press('Enter');
  await expect(dialog).toBeVisible();
  const inside = async () => dialog.evaluate((el) => el.contains(document.activeElement));
  await expect.poll(inside, { message: `${name}: focus moves into the dialog` }).toBe(true);
  for (let i = 0; i < 14; i++) { await page.keyboard.press('Tab'); expect(await inside(), `${name}: Tab ${i} stays in the dialog`).toBe(true); }
  for (let i = 0; i < 4; i++) { await page.keyboard.press('Shift+Tab'); expect(await inside(), `${name}: Shift+Tab stays in the dialog`).toBe(true); }
  expect(await dialog.getAttribute('role'), `${name}: has a dialog role`).toMatch(/dialog|alertdialog/);
  const label = (await dialog.getAttribute('aria-labelledby')) ?? (await dialog.getAttribute('aria-label'));
  expect(label, `${name}: has an accessible name`).toBeTruthy();
  await scan(page, `${name} (open)`);
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(trigger, `${name}: focus returns to the trigger`).toBeFocused();
  keyboard.push({ dialog: name, result: 'focus enters, Tab and Shift+Tab are trapped, labelled, Escape closes, focus returns to the trigger' });
}

async function owner(browser: Browser, scenario: string, who = 'owner'): Promise<Page> {
  const page = await (await browser.newContext({ viewport: { width: 1360, height: 900 } })).newPage();
  await page.goto('/login');
  await page.getByLabel('Email').fill(`${who}-${scenario}-${TAG}@example.test`);
  await page.getByLabel('Password', { exact: false }).first().fill(PASSWORD);
  await page.getByRole('button', { name: /sign in|log in/i }).click();
  await page.waitForURL((url) => !url.pathname.startsWith('/login'));
  return page;
}

async function superAdmin(browser: Browser): Promise<Page> {
  const page = await (await browser.newContext({ viewport: { width: 1440, height: 1200 } })).newPage();
  await page.goto('/login');
  await page.getByLabel('Email').fill(EMAIL);
  await page.getByLabel('Password', { exact: false }).first().fill(PASSWORD);
  await page.getByRole('button', { name: /sign in|log in/i }).click();
  await page.waitForURL(/\/admin/);
  return page;
}

test.afterAll(() => {
  const out = path.resolve(process.cwd(), '../docs/billing/phase4-a11y-axe.json');
  fs.writeFileSync(out, JSON.stringify({ engine: 'axe-core via @axe-core/playwright', tags: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'], scannedScreens: scanned, findings, keyboardChecks: keyboard }, null, 2));
});

test.describe.serial('Owner financial screens', () => {
  for (const scenario of ['active', 'grace', 'expired', 'cancelled', 'trial']) {
    test(`billing page and shell: ${scenario}`, async ({ browser }) => {
      const page = await owner(browser, scenario);
      await page.goto('/billing');
      await expect(page.getByTestId('monthly-billing')).toBeVisible({ timeout: 25_000 });
      await expect(page.getByTestId('invoice-history')).toBeVisible();
      await expect(page.getByTestId('monthly-subscription-banner')).toBeVisible({ timeout: scenario === 'active' ? 15_000 : 5_000 });
      await scan(page, `owner billing + shell banner and chip (${scenario})`);
      if (scenario === 'active') {
        await page.goto('/settings?tab=ai');
        await expect(page.getByTestId('ai-usage-indicator')).toBeVisible({ timeout: 25_000 });
        await scan(page, 'owner AI settings with usage indicator (active)');
        await page.goto('/knowledge');
        await expect(page.getByTestId('premium-locked')).toBeVisible({ timeout: 25_000 });
        await scan(page, 'locked feature, not in plan (active)');
      }
      if (scenario === 'expired') {
        await page.goto('/analytics');
        await expect(page.getByTestId('premium-locked')).toBeVisible({ timeout: 25_000 });
        await scan(page, 'locked feature, subscription inactive (expired)');
        await page.goto('/billing');
        await expect(page.getByTestId('pay-invoice')).toBeVisible({ timeout: 25_000 });
        await keyboardCheck(page, 'owner pay-invoice dialog', page.getByTestId('pay-invoice'), page.getByTestId('pay-invoice-dialog'));
      }
      await page.context().close();
    });
  }
});

test.describe.serial('SuperAdmin financial screens', () => {
  let page: Page;
  test.beforeAll(async ({ browser }) => { page = await superAdmin(browser); });
  test.afterAll(async () => { await page.context().close(); });

  async function businessId(name: string): Promise<string> {
    const res = await page.request.get(`/api/v1/superadmin/businesses?search=${encodeURIComponent(name)}&per_page=50`);
    const body = await res.json();
    const list = (body.data?.data ?? body.data ?? []) as Array<{ id: string; name: string }>;
    const found = list.find((b) => b.name === name);
    expect(found, `business ${name}`).toBeTruthy();
    return found!.id;
  }
  async function openPlanAccess(name: string) {
    await page.goto(`/admin/businesses/${await businessId(name)}?tab=plan_access`);
    await expect(page.getByTestId('business-subscription').or(page.getByTestId('billing-model-panel')).first()).toBeVisible({ timeout: 45_000 });
  }

  test('subscription payments queue and payment detail', async () => {
    await page.goto('/admin/finance?section=subscriptions');
    await expect(page.getByTestId('subscription-payments')).toBeVisible({ timeout: 25_000 });
    await expect(page.locator('[data-testid="payment-row"]').first()).toBeVisible();
    await scan(page, 'SuperAdmin subscription payments queue');
    const review = page.locator('[data-testid="payment-row"]').first().getByTestId('review-payment');
    await review.click();
    await expect(page.getByTestId('payment-detail')).toBeVisible();
    await scan(page, 'SuperAdmin payment detail (open)');
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('payment-detail')).toBeHidden();
    await expect(review, 'payment detail: focus returns to its trigger').toBeFocused();
    keyboard.push({ dialog: 'SuperAdmin payment detail sheet', result: 'Escape closes, focus returns to the Review button' });
  });

  test('exceptions view', async () => {
    await page.goto('/admin/finance?section=subscriptions&view=exceptions');
    await page.waitForTimeout(1500);
    await scan(page, 'SuperAdmin subscription exceptions');
  });

  test('Business 360 subscription card and control dialogs', async () => {
    await openPlanAccess('CTL Cancel Me');
    await expect(page.getByTestId('business-subscription')).toBeVisible();
    await scan(page, 'Business 360 subscription card (CTL Cancel Me)');
    await keyboardCheck(page, 'cancel subscription dialog', page.getByTestId('action-cancel'), page.getByTestId('cancel-dialog'));
    await keyboardCheck(page, 'complimentary months dialog', page.getByTestId('action-complimentary'), page.getByTestId('complimentary-dialog'));
    await keyboardCheck(page, 'schedule plan change dialog', page.getByTestId('action-schedule'), page.getByTestId('schedule-dialog'));
    await openPlanAccess('CTL Assign Me');
    await keyboardCheck(page, 'assign subscription dialog', page.getByTestId('action-assign'), page.getByTestId('assign-dialog'));
  });

  test('billing-model transitions panel and switch dialog', async () => {
    await openPlanAccess('TR Ready Payg');
    await expect(page.getByTestId('billing-model-panel')).toBeVisible();
    await scan(page, 'billing-model transitions panel (PAYG ready)');
    await expect(page.getByTestId('open-switch')).toBeEnabled();
    await page.getByTestId('open-switch').click();
    const dialog = page.getByRole('dialog').first();
    await expect(dialog).toBeVisible();
    await scan(page, 'billing-model switch dialog (open)');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(page.getByTestId('open-switch')).toBeFocused();
    keyboard.push({ dialog: 'billing-model switch dialog', result: 'Escape closes, focus returns to the Switch button' });
    await openPlanAccess('TR Addon Payg');
    await scan(page, 'billing-model transitions panel (blocked by add-on)');
  });

  test('Plan Builder list and editor', async () => {
    await page.goto('/admin/finance?section=plans');
    await expect(page.getByTestId('plan-builder')).toBeVisible({ timeout: 25_000 });
    await scan(page, 'Plan Builder list');
    await keyboardCheck(page, 'plan editor', page.getByTestId('new-plan'), page.getByTestId('plan-editor'));
  });
});

test('onboarding: sign-up plan step and the approval dialog', async ({ browser }) => {
  test.setTimeout(120_000);
  const name = `A11y Grill ${RUN}`;
  const email = `a11y-${RUN}@example.test`;
  const page = await (await browser.newContext({ viewport: { width: 1280, height: 1000 } })).newPage();
  await page.goto('/signup');
  await page.locator('#businessName').fill(name);
  await page.locator('#phone').fill(`3${'1'}0${RUN}`.slice(0, 10));
  await page.locator('#address').fill('House 12, Latifabad Unit 7, Hyderabad');
  await page.locator('#name').fill('Ali Raza');
  await page.locator('#email').fill(email);
  await page.locator('#password').fill('Owner-e2e-Pass1!');
  await page.locator('#terms').check();
  await expect(page.getByTestId('signup-plan-step')).toBeVisible({ timeout: 25_000 });
  await scan(page, 'sign-up plan step (nothing chosen)');
  await page.getByRole('button', { name: /Start free trial/ }).click();
  await expect(page.getByTestId('signup-plan-notice')).toBeVisible();
  await scan(page, 'sign-up plan step (validation notice)');
  await page.getByRole('radio', { name: /Starter/ }).check();
  await page.locator('#plan-consent').check();
  await scan(page, 'sign-up plan step (plan chosen, consent given)');
  await page.getByRole('button', { name: /Start free trial/ }).click();
  await expect(page.getByText('Registration received')).toBeVisible({ timeout: 25_000 });
  await page.context().close();

  execFileSync('php', ['artisan', 'dev:seed-monthly-onboarding', `--verify-email=${email}`], {
    cwd: BACKEND, encoding: 'utf8', env: { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: process.env.E2E_DB ?? '' },
  });
  const admin = await superAdmin(browser);
  await admin.goto('/admin/businesses');
  await admin.getByPlaceholder(/Search businesses/).fill(name);
  await admin.getByRole('button', { name: `Actions for ${name}` }).click();
  await admin.getByRole('menuitem', { name: /Approve with a free trial/ }).click();
  const dialog = admin.getByTestId('approve-business-dialog');
  await expect(dialog).toBeVisible();
  await expect(dialog.getByTestId('requested-plan')).toBeVisible();
  const inside = () => dialog.evaluate((el) => el.contains(document.activeElement));
  for (let i = 0; i < 14; i++) { await admin.keyboard.press('Tab'); expect(await inside(), `approval dialog: Tab ${i} stays inside`).toBe(true); }
  await scan(admin, 'approval dialog (open)');
  await admin.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  keyboard.push({ dialog: 'approval dialog', result: 'Tab trapped, Escape closes (focus return to the row action menu is not asserted)' });
  await admin.context().close();
});
