import { test, expect, type Page } from '@playwright/test';
import { artisan, Journey, readState, signInAdmin, signInOwner } from './harness';

/**
 * Journey 6 (f): PAYG <-> monthly switching through the SuperAdmin "Billing model" panel.
 *  - PAYG -> monthly is BLOCKED by a running purchased add-on (feature + end date named, switch disabled); the blocker disappears when
 *    the add-on period ends (a short add-on is seeded through the guarded seeder and the REAL clock runs out), and the switch then works.
 *  - PAYG -> monthly immediate switch (ready restaurant); monthly -> PAYG scheduled at the paid boundary and cancelled.
 *  - A scheduled monthly -> PAYG transition whose boundary passed with an order still in progress is BLOCKED by the real executor job
 *    (`commercial:execute-transitions`); recovery in the browser: the owner cancels the order, the SuperAdmin retries and it executes.
 */
const j = new Journey('billing-model-transitions');
test.afterAll(() => j.write());
test.setTimeout(300_000);
let admin: Page;

const panel = () => admin.getByTestId('billing-model-panel');
async function openPanel(businessId: string) {
  await admin.goto(`/admin/businesses/${businessId}?tab=plan_access`);
  await expect(panel()).toBeVisible({ timeout: 45_000 });
  await expect(admin.getByTestId('current-model')).toBeVisible({ timeout: 15_000 });
}

test.describe.serial('billing model transitions', () => {
  test.beforeAll(async ({ browser }) => { admin = await signInAdmin(browser, 1440, 1200); });
  test.afterAll(async () => { await admin.context().close(); });

  test('PAYG to monthly is blocked by a running purchased add-on', async () => {
    const s = readState().seeded.switchaddon;
    await openPanel(s.business_id);
    await expect(admin.getByTestId('current-model')).toHaveText('Pay as you go');
    await expect(admin.getByTestId('blocker-list')).toBeVisible();
    await expect(admin.getByTestId('addon-blocker')).toContainText('table_ordering: runs until');
    await expect(admin.getByTestId('open-switch')).toBeDisabled();
    await j.shot(admin, 'addon-blocker');
    j.pass('addon-blocker', 'PAYG restaurant with a running add-on: the switch is disabled, the blocker names table_ordering and its end date.');
  });

  test('blocker recovery: the add-on period ends, the same panel then allows the switch', async () => {
    const { password, tag } = readState();
    const out = `${process.env.TEMP ?? '.'}/oi-addonshort-${Date.now()}.json`;
    artisan(['dev:seed-monthly-integration', `--password=${password}`, `--tag=${tag}`, '--only=addonshort', '--addon-seconds=50', `--out=${out}`]);
    const seeded = JSON.parse((await import('node:fs')).readFileSync(out, 'utf8')).addonshort as { business_id: string; addon_ends_at: string };
    await openPanel(seeded.business_id);
    await expect(admin.getByTestId('addon-blocker')).toContainText('table_ordering');
    await expect(admin.getByTestId('open-switch')).toBeDisabled();
    await j.shot(admin, 'short-addon-blocked');
    j.pass('short-addon-blocked', 'Same blocker, add-on ends in under a minute.');
    const wait = new Date(seeded.addon_ends_at).getTime() - Date.now() + 3000;
    if (wait > 0) await admin.waitForTimeout(wait);
    await openPanel(seeded.business_id);
    await expect(admin.getByTestId('blocker-list')).toHaveCount(0);
    await expect(admin.getByTestId('open-switch')).toBeEnabled();
    await admin.getByTestId('open-switch').click();
    const dlg = admin.getByTestId('switch-dialog');
    await dlg.getByTestId('reason-input').fill('Add-on ended; owner asked for the monthly plan');
    await j.shot(admin, 'recovered-switch-dialog');
    await dlg.getByTestId('switch-confirm').click();
    await expect(admin.getByTestId('billing-model-live')).toContainText('Billing model changed to Monthly subscription', { timeout: 20_000 });
    await expect(admin.getByTestId('current-model')).toHaveText('Monthly subscription');
    await j.shot(admin, 'recovered-switched');
    j.pass('recovery', 'After the real add-on period ended the blocker is gone and the immediate PAYG to monthly switch succeeds.');
  });

  test('immediate PAYG to monthly for a ready restaurant', async () => {
    await openPanel(readState().seeded.switchready.business_id);
    await expect(admin.getByText(/Ready: nothing blocks/)).toBeVisible();
    await admin.getByTestId('open-switch').click();
    const dlg = admin.getByTestId('switch-dialog');
    await expect(dlg.getByTestId('switch-effects')).toContainText('Wallet balances are never debited');
    await dlg.getByTestId('reason-input').fill('Owner asked for the monthly plan');
    await dlg.getByTestId('switch-confirm').click();
    await expect(admin.getByTestId('current-model')).toHaveText('Monthly subscription', { timeout: 20_000 });
    await expect(admin.getByTestId('history-row').first()).toContainText('Monthly subscription');
    await j.shot(admin, 'payg-to-monthly');
    j.pass('payg-to-monthly', 'Immediate switch with a reason: current model and history updated.');
  });

  test('monthly to PAYG scheduled at the paid boundary, then cancelled', async () => {
    await openPanel(readState().seeded.switchmonthly.business_id);
    await admin.getByTestId('open-schedule').click();
    const dlg = admin.getByTestId('switch-dialog');
    await expect(dlg).toContainText('No renewal invoice is issued for that date');
    await dlg.getByTestId('reason-input').fill('Restaurant leaves at the end of the paid period');
    await dlg.getByTestId('switch-confirm').click();
    const card = admin.getByTestId('pending-transition');
    await expect(card).toHaveAttribute('data-status', 'scheduled');
    await j.shot(admin, 'scheduled-to-payg');
    j.pass('schedule', 'Monthly to PAYG scheduled for the end of the paid period; renewal invoicing is suppressed (note shown).');
    await card.getByTestId('transition-cancel').click();
    const cancel = admin.getByTestId('cancel-transition-dialog');
    await cancel.getByTestId('reason-input').fill('Restaurant decided to stay on monthly');
    await cancel.getByTestId('reason-confirm').click();
    await expect(admin.getByTestId('pending-transition')).toHaveCount(0);
    j.pass('cancel-schedule', 'Cancelling it clears the pending change.');
  });

  test('scheduled transition blocked by the executor (order in progress); owner finishes it, SuperAdmin retries', async ({ browser }) => {
    const s = readState().seeded.blocked;
    const summary = artisan(['commercial:execute-transitions']);
    j.pass('executor-job', `commercial:execute-transitions: ${summary.replace(/\s+/g, ' ').trim().slice(0, 200)}`);
    await openPanel(s.business_id);
    const card = admin.getByTestId('pending-transition');
    await expect(card).toHaveAttribute('data-status', 'blocked');
    await expect(admin.getByTestId('recovery')).toBeVisible();
    await expect(admin.getByTestId('blocker').first()).toHaveAttribute('data-code', 'IN_PROGRESS_ORDERS');
    await expect(admin.getByTestId('transition-retry')).toBeDisabled();
    await j.shot(admin, 'blocked-recovery', true);
    j.pass('blocked', 'Pending transition is Blocked with IN_PROGRESS_ORDERS; the recovery plan is shown and Retry is disabled while it still blocks.');

    // Recovery: the owner cancels the open order in the dashboard.
    const owner = await signInOwner(browser, 'blocked');
    await owner.goto('/orders');
    await owner.getByTitle(/Filter Orders by Date Range/).first().click();
    await owner.getByTestId('date-filter-popover').getByText('All Dates').click();
    await owner.keyboard.press('Escape');
    await owner.getByRole('button', { name: 'List' }).click();
    await owner.getByText('Seed Customer').first().click();
    await owner.getByRole('button', { name: /cancel order|cancel/i }).first().click();
    await owner.getByRole('textbox').last().fill('Customer called to cancel');
    await owner.getByRole('button', { name: /confirm|cancel order/i }).last().click();
    await expect(owner.getByRole('heading', { name: /Cancel Order/ })).toHaveCount(0, { timeout: 20_000 });
    await expect(owner.getByText('Cancelled').first()).toBeVisible({ timeout: 20_000 });
    await j.shot(owner, 'owner-cancelled-order');
    j.pass('owner-recovers', 'Owner cancels the order that was still in progress.');
    await owner.context().close();

    await openPanel(s.business_id);
    await expect(admin.getByTestId('transition-retry')).toBeEnabled();
    await admin.getByTestId('transition-retry').click();
    await admin.getByRole('dialog').getByRole('button', { name: /retry|confirm|run/i }).last().click();
    await expect(admin.getByTestId('current-model')).toHaveText('Pay as you go', { timeout: 20_000 });
    await j.shot(admin, 'retry-executed');
    j.pass('retry', 'SuperAdmin retries: the transition executes, the restaurant is now Pay as you go.');
  });
});
