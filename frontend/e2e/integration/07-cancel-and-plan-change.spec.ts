import { test, expect, type Page } from '@playwright/test';
import { Journey, readState, signInAdmin } from './harness';

/**
 * Journey 6 (c)+(d), SuperAdmin in the browser against seeded past-dated restaurants:
 *  (c) cancel at period end and withdraw it; an immediate cancellation while a payment waits for verification turns that payment into an
 *      automatic exception shown in the exceptions queue (the same ActivationBlocker rule also routes a payment SUBMITTED after the
 *      cancellation; see the note in the journey file);
 *  (d) a scheduled plan UPGRADE (Basic -> Pro) and DOWNGRADE (Pro -> Basic).
 */
const j = new Journey('cancel-and-plan-change');
test.afterAll(() => j.write());
test.setTimeout(240_000);
let page: Page;

const open = async (scenario: string) => {
  await page.goto(`/admin/businesses/${readState().seeded[scenario].business_id}?tab=plan_access`);
  await expect(page.getByTestId('business-subscription')).toBeVisible({ timeout: 30_000 });
};
const confirmDialog = async (testId: string, reason: string, tick = false) => {
  const dlg = page.getByTestId(testId);
  await dlg.getByTestId('reason-input').fill(reason);
  if (tick) await dlg.getByTestId('control-confirm').check();
  await dlg.getByTestId('reason-confirm').click();
};

test.describe.serial('SuperAdmin cancellation and plan changes', () => {
  test.beforeAll(async ({ browser }) => { page = await signInAdmin(browser); });
  test.afterAll(async () => { await page.context().close(); });

  test('cancel at period end shows a pending notice, withdraw restores it', async () => {
    await open('cancelme');
    await page.getByTestId('action-cancel').click();
    await expect(page.getByTestId('cancel-dialog').getByTestId('cancel-mode-period-end')).toBeChecked();
    await confirmDialog('cancel-dialog', 'Owner asked to stop at the end of the period');
    await expect(page.getByTestId('subscription-live')).toContainText('Cancellation scheduled');
    await expect(page.getByTestId('cancellation-pending')).toBeVisible();
    await expect(page.getByTestId('sub-state')).toHaveText('Active');
    await j.shot(page, 'cancellation-pending');
    j.pass('cancel-period-end', 'Cancel at period end: the pending cancellation notice appears, the subscription stays Active.');
    await page.getByTestId('action-uncancel').click();
    await confirmDialog('uncancel-dialog', 'Owner changed their mind');
    await expect(page.getByTestId('subscription-live')).toContainText('Cancellation withdrawn');
    await expect(page.getByTestId('cancellation-pending')).toHaveCount(0);
    await j.shot(page, 'cancellation-withdrawn');
    j.pass('uncancel', 'Uncancel: the notice is gone and the subscription continues.');
  });

  test('immediate cancellation with a payment waiting: the payment becomes an automatic exception in the queue', async () => {
    const s = readState().seeded.cancelexc;
    await page.goto('/admin/finance?section=subscriptions');
    await expect(page.getByRole('row').filter({ hasText: s.name })).toBeVisible({ timeout: 30_000 });
    j.pass('pending-before', 'Before: the restaurant has a payment waiting for verification in the Pending queue.');
    await open('cancelexc');
    await page.getByTestId('action-cancel').click();
    const dlg = page.getByTestId('cancel-dialog');
    await dlg.getByTestId('cancel-mode-immediate').check();
    await dlg.getByTestId('reason-input').fill('Closed at the owner request');
    await dlg.getByTestId('control-confirm').check();
    await dlg.getByTestId('reason-confirm').click();
    await expect(page.getByTestId('sub-state')).toHaveText('Cancelled', { timeout: 20_000 });
    await j.shot(page, 'cancelled-immediately');
    await page.goto('/admin/finance?section=subscriptions&view=exceptions');
    await expect(page.getByTestId('exceptions-panel')).toBeVisible({ timeout: 30_000 });
    const row = page.getByTestId('exception-row').filter({ has: page.locator(`a[href$="${s.business_id}"]`) });
    await expect(row).toHaveCount(1, { timeout: 20_000 });
    await j.shot(page, 'exception-in-queue', true);
    j.pass('auto-exception', `After the immediate cancellation an exception row for the restaurant is open in the queue: "${(await row.innerText()).replace(/\s+/g, ' ').slice(0, 200)}"`);
    // The payment is no longer waiting in the pending queue.
    await page.goto('/admin/finance?section=subscriptions');
    await expect(page.getByTestId('subscription-payments')).toBeVisible();
    await expect(page.getByRole('row').filter({ hasText: s.name })).toHaveCount(0);
    j.pass('left-pending', 'The payment left the Pending queue (system-rejected as "cannot activate", held as an exception).');
  });

  test('scheduled plan UPGRADE (Basic to Pro) and DOWNGRADE (Pro to Basic)', async () => {
    for (const [scenario, target, label] of [['schedup', 'Pro', 'Upgrade'], ['scheddown', 'Basic', 'Downgrade']] as const) {
      await open(scenario);
      await page.getByTestId('action-schedule').click();
      const dlg = page.getByTestId('schedule-dialog');
      await expect.poll(async () => dlg.getByTestId('schedule-version').locator('option').count()).toBeGreaterThan(1);
      const options = await dlg.getByTestId('schedule-version').locator('option').allTextContents();
      await dlg.getByTestId('schedule-version').selectOption({ label: options.find((o) => o.includes(`${target} v1`)) });
      await expect(dlg.getByTestId('price-delta')).toContainText(label);
      const delta = await dlg.getByTestId('price-delta').innerText();
      await dlg.getByTestId('reason-input').fill(`${label} agreed with the owner`);
      await dlg.getByTestId('control-confirm').check();
      await j.shot(page, `${label.toLowerCase()}-dialog`);
      await dlg.getByTestId('reason-confirm').click();
      await expect(page.getByTestId('subscription-live')).toContainText('Plan change scheduled');
      await expect(page.getByTestId('scheduled-change')).toBeVisible();
      await j.shot(page, `${label.toLowerCase()}-scheduled`);
      j.pass(label.toLowerCase(), `${label} scheduled to ${target}: dialog showed "${delta.replace(/\s+/g, ' ')}", the scheduled change is shown on the subscription card.`);
    }
  });
});
