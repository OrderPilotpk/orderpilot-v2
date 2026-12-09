import { test, expect, type Page } from '@playwright/test';
import path from 'node:path';
import fs from 'node:fs';

/**
 * REAL BACKEND. No route interception: the dev server proxies /api to a locally served Laravel app backed by a disposable SQLite database that
 * holds a locally seeded SuperAdmin (php artisan dev:seed-superadmin) and four restaurants seeded by `php artisan dev:seed-monthly-admin-controls`
 * ("CTL Assign Me" monthly without a subscription, "CTL Cancel Me" and "CTL Plan Me" covered by two complimentary months, "CTL Payg Shop" PAYG).
 * Both seeders refuse outside APP_ENV=local|testing. The backend runs with COMMERCIAL_MONTHLY_SERVICING_ENABLED=true and SUPERADMIN_2FA_REQUIRED=false
 * (local, git-ignored .env only).
 *
 * Run:  E2E_EMAIL=... E2E_PASSWORD=... E2E_CTL_IDS='{"Assign Me":"<uuid>","Cancel Me":"<uuid>","Plan Me":"<uuid>","Payg Shop":"<uuid>"}' \
 *       npx playwright test e2e/subscription/admin-controls-real.spec.ts
 * Set PW_CHROMIUM to a Chromium/Chrome executable if the bundled one is not installed.
 */
const OUT = path.resolve(process.cwd(), '../docs/billing/phase4-screenshots');
const EMAIL = process.env.E2E_EMAIL ?? '';
const PASSWORD = process.env.E2E_PASSWORD ?? '';
const IDS: Record<string, string> = JSON.parse(process.env.E2E_CTL_IDS ?? '{}');
test.skip(!EMAIL || !PASSWORD || !IDS['Assign Me'], 'E2E_EMAIL, E2E_PASSWORD and E2E_CTL_IDS (from dev:seed-monthly-admin-controls) are required');
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
fs.mkdirSync(OUT, { recursive: true });

interface StepResult { step: string; result: 'pass' | 'fail'; detail: string }
const results: StepResult[] = [];
const record = (step: string, detail: string) => { results.push({ step, result: 'pass', detail }); };
const shot = (page: Page, name: string, fullPage = false) => page.screenshot({ path: path.join(OUT, `controls-${name}.png`), fullPage });
let page: Page;

const card = () => page.getByTestId('business-subscription');
const open = async (name: string) => {
  await page.goto(`/admin/businesses/${IDS[name]}`);
  await page.getByRole('button', { name: 'Plan and access' }).click();
  await expect(page.getByTestId('business-subscription')).toBeVisible({ timeout: 20_000 });
};
const confirmDialog = async (testId: string, reason: string, tickConfirm = false) => {
  const dlg = page.getByTestId(testId);
  await dlg.getByTestId('reason-input').fill(reason);
  if (tickConfirm) await dlg.getByTestId('control-confirm').check();
  await dlg.getByTestId('reason-confirm').click();
};

test.describe.serial('SuperAdmin subscription controls against the real backend', () => {
  test.beforeAll(async ({ browser }) => {
    page = await (await browser.newContext({ viewport: { width: 1440, height: 1200 } })).newPage();
  });
  test.afterAll(async () => {
    fs.writeFileSync(path.join(OUT, 'controls-real-journey.json'), JSON.stringify({ backend: 'real Laravel + disposable SQLite, no interception', steps: results }, null, 2));
    await page.context().close();
  });

  test('1 sign in; a restaurant without a subscription can be assigned one (reason and plan required)', async () => {
    await page.goto('/login');
    await page.getByLabel('Email').fill(EMAIL);
    await page.getByLabel('Password', { exact: false }).first().fill(PASSWORD);
    await page.getByRole('button', { name: /sign in|log in/i }).click();
    await page.waitForURL(/\/admin/);
    await open('Assign Me');
    await expect(page.getByTestId('no-subscription')).toBeVisible();
    await shot(page, 'no-subscription');
    await page.getByTestId('action-assign').click();
    const dlg = page.getByTestId('assign-dialog');
    await expect(dlg).toBeVisible();
    await expect(dlg.getByTestId('reason-confirm')).toBeDisabled();
    await expect(dlg.getByTestId('assign-version').locator('option')).toHaveCount(3);        // placeholder + the two seeded plans
    const versions = await dlg.getByTestId('assign-version').locator('option').allTextContents();
    await dlg.getByTestId('assign-version').selectOption({ label: versions.find((o) => o.includes('CTL Growth')) });
    await expect(dlg.getByTestId('assign-version')).not.toHaveValue('');
    await expect(dlg.getByTestId('reason-confirm')).toBeDisabled();          // reason still missing
    await shot(page, 'assign-dialog');
    await confirmDialog('assign-dialog', 'Onboarded after a support call');
    await expect(page.getByTestId('subscription-live')).toContainText('Subscription assigned');
    await expect(page.getByTestId('sub-state')).not.toHaveText('No subscription');
    await expect(page.getByTestId('action-assign')).toHaveCount(0);        // now it has a current subscription
    await expect(page.getByTestId('invoice-row')).toHaveCount(1);          // the initial invoice was issued
    await shot(page, 'assigned');
    record('assign', 'Assign needs a plan version and a reason; after it the card shows a subscription and the initial invoice, the assign button is gone.');
  });

  test('2 cancel at period end, withdraw the cancellation, then cancel immediately (closed: no way back)', async () => {
    await open('Cancel Me');
    await expect(page.getByTestId('period-row')).toHaveCount(1);
    await expect(page.getByTestId('period-row').first()).toHaveAttribute('data-source', 'complimentary');
    await page.getByTestId('action-cancel').click();
    let dlg = page.getByTestId('cancel-dialog');
    await expect(dlg.getByTestId('cancel-mode-period-end')).toBeChecked();
    await shot(page, 'cancel-dialog');
    await confirmDialog('cancel-dialog', 'Customer asked to stop at the end of the period');
    await expect(page.getByTestId('subscription-live')).toContainText('Cancellation scheduled');
    await expect(page.getByTestId('cancellation-pending')).toBeVisible();
    await expect(page.getByTestId('sub-state')).toHaveText('Active');
    await shot(page, 'cancellation-pending');

    await page.getByTestId('action-uncancel').click();
    dlg = page.getByTestId('uncancel-dialog');
    await expect(dlg).toContainText('cannot be reopened');
    await shot(page, 'uncancel-dialog');
    await confirmDialog('uncancel-dialog', 'Customer changed their mind');
    await expect(page.getByTestId('subscription-live')).toContainText('Cancellation withdrawn');
    await expect(page.getByTestId('cancellation-pending')).toHaveCount(0);
    await expect(page.getByTestId('action-uncancel')).toBeDisabled();
    record('cancel-uncancel', 'Cancel at period end then withdraw: the pending notice appears and disappears; the subscription stays Active.');

    await page.getByTestId('action-cancel').click();
    dlg = page.getByTestId('cancel-dialog');
    await dlg.getByTestId('cancel-mode-immediate').check();
    await dlg.getByTestId('reason-input').fill('Closed at the owner request');
    await expect(dlg.getByTestId('reason-confirm')).toBeDisabled();          // explicit confirmation still missing
    await shot(page, 'cancel-immediate-confirmation');
    await dlg.getByTestId('control-confirm').check();
    await dlg.getByTestId('reason-confirm').click();
    await expect(page.getByTestId('subscription-live')).toContainText('cancelled now');
    await expect(page.getByTestId('sub-state')).toHaveText('Cancelled');
    for (const id of ['action-cancel', 'action-uncancel', 'action-complimentary', 'action-schedule']) await expect(page.getByTestId(id)).toBeDisabled();
    await expect(page.getByTestId('action-assign')).toBeEnabled();           // a NEW subscription is the only way forward
    await shot(page, 'closed-no-resurrection');
    record('immediate-cancel', 'Immediate cancel needs an explicit confirmation; afterwards the state is Cancelled, every control is disabled and only "Assign subscription" is offered.');
  });

  test('3 free months appear on the timeline; a plan change shows the price difference, is scheduled and then cancelled', async () => {
    await open('Plan Me');
    await expect(page.getByTestId('period-row')).toHaveCount(1);
    await page.getByTestId('action-complimentary').click();
    const comp = page.getByTestId('complimentary-dialog');
    await comp.getByTestId('complimentary-months').selectOption('1');
    await comp.getByTestId('reason-input').fill('Goodwill after an outage');
    await expect(comp.getByTestId('reason-confirm')).toBeDisabled();
    await shot(page, 'complimentary-dialog');
    await comp.getByTestId('control-confirm').check();
    await comp.getByTestId('reason-confirm').click();
    await expect(page.getByTestId('subscription-live')).toContainText('1 free month granted');
    await expect(page.getByTestId('period-row')).toHaveCount(2);
    await shot(page, 'timeline-complimentary');

    await page.getByTestId('action-schedule').click();
    const dlg = page.getByTestId('schedule-dialog');
    await expect(dlg.getByTestId('schedule-version').locator('option')).toHaveCount(2);      // placeholder + the plan it is not already on
    const options = await dlg.getByTestId('schedule-version').locator('option').allTextContents();
    await dlg.getByTestId('schedule-version').selectOption({ label: options.find((o) => o.includes('CTL Pro')) });
    await expect(dlg.getByTestId('price-delta')).toContainText('Upgrade: +Rs. 3,000 per month');
    await expect(dlg.getByTestId('schedule-day')).not.toHaveValue('');
    await dlg.getByTestId('reason-input').fill('Upgrade agreed with the owner');
    await expect(dlg.getByTestId('reason-confirm')).toBeDisabled();          // price difference not confirmed yet
    await dlg.getByTestId('control-confirm').check();
    await shot(page, 'schedule-dialog');
    await dlg.getByTestId('reason-confirm').click();
    await expect(page.getByTestId('subscription-live')).toContainText('Plan change scheduled');
    await expect(page.getByTestId('scheduled-change')).toContainText('+Rs. 3,000');
    await expect(page.getByTestId('action-schedule')).toBeDisabled();
    await shot(page, 'scheduled-change');

    await page.getByTestId('action-unschedule').click();
    await confirmDialog('unschedule-dialog', 'Owner decided to stay on Growth');
    await expect(page.getByTestId('subscription-live')).toContainText('Scheduled plan change cancelled');
    await expect(page.getByTestId('scheduled-change')).toHaveCount(0);
    record('plan-change', 'Complimentary month added a second timeline row; the Pro upgrade preview showed +Rs. 3,000 per month and needed confirmation; it was scheduled, shown, then cancelled.');
  });

  test('4 a PAYG restaurant shows no subscription controls; keyboard: Escape returns focus to the opener', async () => {
    await page.goto(`/admin/businesses/${IDS['Payg Shop']}`);
    await expect(page.getByRole('heading', { name: /CTL Payg Shop/ }).first()).toBeVisible({ timeout: 20_000 });
    await page.getByRole('button', { name: 'Plan and access' }).click();
    await expect(page.getByText('Trial / Period Ends')).toBeVisible();
    await expect(card()).toHaveCount(0);
    await shot(page, 'payg-no-controls');

    await open('Plan Me');
    const opener = page.getByTestId('action-complimentary');
    await opener.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('complimentary-dialog')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('complimentary-dialog')).toHaveCount(0);
    await expect(opener).toBeFocused();
    record('keyboard-and-payg', 'PAYG restaurant has no controls card; the dialog opens with Enter and Escape returns focus to its button.');
  });
});
