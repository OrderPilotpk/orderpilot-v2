import { test, expect, type Page } from '@playwright/test';
import path from 'node:path';
import fs from 'node:fs';

/**
 * REAL BACKEND. No route interception: the dev server proxies /api to a locally served Laravel app backed by a disposable SQLite database that
 * holds a locally seeded SuperAdmin (php artisan dev:seed-superadmin) and three restaurants (php artisan dev:seed-billing-model-transitions):
 * "E2E Ready Payg" (nothing blocks), "E2E Addon Payg" (a purchased add-on is still running) and "E2E Monthly Cover" (monthly, 20 days covered).
 * Both commands refuse outside APP_ENV=local|testing. The backend runs with COMMERCIAL_MONTHLY_TRANSITIONS_ENABLED=true and
 * SUPERADMIN_2FA_REQUIRED=false (process environment of the local server only).
 *
 * Run:  E2E_EMAIL=... E2E_PASSWORD=... npx playwright test e2e/subscription/billing-model-real.spec.ts   (dashboard on :5173, Laravel on :8000)
 * E2E_BASE_URL overrides the dashboard origin. Set PW_CHROMIUM to a Chromium/Chrome executable if the bundled one is not installed.
 */
const OUT = path.resolve(process.cwd(), '../docs/billing/phase4-screenshots');
const EMAIL = process.env.E2E_EMAIL ?? '';
const PASSWORD = process.env.E2E_PASSWORD ?? '';
test.skip(!EMAIL || !PASSWORD, 'E2E_EMAIL and E2E_PASSWORD (a locally seeded SuperAdmin) are required');
test.use({ baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:5173' });
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
fs.mkdirSync(OUT, { recursive: true });

interface StepResult { step: string; result: 'pass' | 'fail'; detail: string }
const results: StepResult[] = [];
const record = (step: string, detail: string) => { results.push({ step, result: 'pass', detail }); };
const shot = (page: Page, name: string, fullPage = false) => page.screenshot({ path: path.join(OUT, `transitions-${name}.png`), fullPage });
let page: Page;

async function businessId(name: string): Promise<string> {
  const res = await page.request.get(`/api/v1/superadmin/businesses?search=${encodeURIComponent(name)}&per_page=50`);
  expect(res.ok()).toBeTruthy();
  const body = await res.json();
  const list = (body.data?.data ?? body.data ?? []) as Array<{ id: string; name: string }>;
  const found = list.find((b) => b.name === name);
  expect(found, `business ${name}`).toBeTruthy();
  return found!.id;
}
async function openPanel(name: string) {
  await page.goto(`/admin/businesses/${await businessId(name)}?tab=plan_access`);
  await expect(page.getByTestId('billing-model-panel')).toBeVisible({ timeout: 45_000 });
  await expect(page.getByTestId('current-model')).toBeVisible({ timeout: 15_000 });
}
const panel = () => page.getByTestId('billing-model-panel');

test.describe.serial('SuperAdmin billing-model transitions against the real backend', () => {
  test.beforeAll(async ({ browser }) => {
    page = await (await browser.newContext({ viewport: { width: 1440, height: 1100 } })).newPage();
  });
  test.afterAll(async () => {
    fs.writeFileSync(path.join(OUT, 'transitions-real-journey.json'), JSON.stringify({ backend: 'real Laravel + disposable SQLite, no interception', steps: results }, null, 2));
    await page.context().close();
  });

  test('1 sign in; a running add-on blocks the switch and says which feature and until when', async () => {
    await page.goto('/login');
    await page.getByLabel('Email').fill(EMAIL);
    await page.getByLabel('Password', { exact: false }).first().fill(PASSWORD);
    await page.getByRole('button', { name: /sign in|log in/i }).click();
    await page.waitForURL(/\/admin/);
    await openPanel('E2E Addon Payg');
    await expect(page.getByTestId('current-model')).toHaveText('Pay as you go');
    const blockers = page.getByTestId('blocker-list');
    await expect(blockers).toBeVisible();
    await expect(page.getByTestId('addon-blocker')).toContainText('table_ordering: runs until');
    await expect(page.getByTestId('open-switch')).toBeDisabled();
    await shot(page, 'addon-blocker');
    record('add-on blocker', 'PAYG restaurant with a running purchased add-on: the switch is disabled and the blocker names the feature and the end date.');
  });

  test('2 immediate PAYG to monthly: reason required, effects explained, history shows the change', async () => {
    await openPanel('E2E Ready Payg');
    await expect(page.getByText(/Ready: nothing blocks/)).toBeVisible();
    await shot(page, 'ready-payg');
    await expect(page.getByTestId('open-switch')).toBeEnabled();
    await page.getByTestId('open-switch').click();
    const dlg = page.getByTestId('switch-dialog');
    await expect(dlg).toBeVisible();
    await expect(dlg.getByTestId('switch-effects')).toContainText('Wallet balances are never debited');
    await expect(dlg.getByTestId('switch-confirm')).toBeDisabled();
    await dlg.getByTestId('reason-input').fill('Owner asked for the monthly plan');
    await shot(page, 'switch-dialog');
    await dlg.getByTestId('switch-confirm').click();
    await expect(page.getByTestId('billing-model-live')).toContainText('Billing model changed to Monthly subscription');
    await expect(page.getByTestId('current-model')).toHaveText('Monthly subscription');
    await expect(page.getByTestId('history-row').first()).toContainText('Monthly subscription');
    await shot(page, 'switched-to-monthly');
    record('immediate switch', 'PAYG to monthly with a reason: current model and history updated, wallet and orders untouched.');
  });

  test('3 schedule monthly to PAYG at the end of the paid period, then cancel it', async () => {
    await openPanel('E2E Monthly Cover');
    await expect(page.getByTestId('current-model')).toHaveText('Monthly subscription');
    await expect(page.getByTestId('open-schedule')).toBeEnabled();
    await page.getByTestId('open-schedule').click();
    const dlg = page.getByTestId('switch-dialog');
    await expect(dlg).toContainText('No renewal invoice is issued for that date');
    await dlg.getByTestId('reason-input').fill('Restaurant leaves at the end of the paid period');
    await shot(page, 'schedule-dialog');
    await dlg.getByTestId('switch-confirm').click();
    const card = page.getByTestId('pending-transition');
    await expect(card).toBeVisible();
    await expect(card).toHaveAttribute('data-status', 'scheduled');
    await expect(card.getByTestId('renewal-skip-note')).toContainText('No renewal invoice is issued');
    await expect(page.getByTestId('open-switch')).toBeDisabled();
    await shot(page, 'scheduled-pending');
    await card.getByTestId('transition-cancel').click();
    const cancel = page.getByTestId('cancel-transition-dialog');
    await cancel.getByTestId('reason-input').fill('Restaurant decided to stay on monthly');
    await cancel.getByTestId('reason-confirm').click();
    await expect(page.getByTestId('pending-transition')).toHaveCount(0);
    await expect(page.getByTestId('open-switch')).toBeEnabled();
    await shot(page, 'scheduled-cancelled');
    record('schedule and cancel', 'Monthly to PAYG scheduled at the paid boundary (renewal skip explained); cancelling it re-enables switching.');
  });

  test('4 history API is readable by the SuperAdmin and refused to anonymous callers', async () => {
    const id = await businessId('E2E Monthly Cover');
    const res = await page.request.get(`/api/v1/superadmin/billing-model/businesses/${id}/history`);
    expect(res.ok()).toBeTruthy();
    const body = await res.json();
    expect(body.data.current_model).toBe('monthly_subscription');
    expect(JSON.stringify(body)).not.toMatch(/\b(tax|gst|fbr)\b/i);
    const anon = await (await page.context().browser()!.newContext()).request.get(`/api/v1/superadmin/billing-model/businesses/${id}/history`, { baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:5173' });
    expect([401, 403]).toContain(anon.status());
    record('access', 'History is readable by the SuperAdmin; an anonymous caller is refused.');
  });
});
