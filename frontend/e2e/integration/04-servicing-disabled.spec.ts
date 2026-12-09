import { test, expect } from '@playwright/test';
import { Journey, readState, restartBackend, signInAdmin, signInOwner } from './harness';

/**
 * Journey 4 (servicing-disabled mode). The served Laravel app is restarted with COMMERCIAL_MONTHLY_SERVICING_ENABLED=false in its process
 * env: the owner Pay action and every SuperAdmin mutating control must be disabled up front with an explanation, reads and downloads still
 * work. The app is then restarted with the flag on and everything is enabled again. The flag is always restored in afterAll.
 */
const j = new Journey('servicing-disabled');
test.afterAll(async () => { await restartBackend({ COMMERCIAL_MONTHLY_SERVICING_ENABLED: 'true' }); j.write(); });
test.setTimeout(300_000);

async function ownerChecks(browser: import('@playwright/test').Browser, off: boolean) {
  const page = await signInOwner(browser, 'svc');
  await page.goto('/billing');
  await expect(page.getByTestId('monthly-billing')).toBeVisible({ timeout: 30_000 });
  const pay = page.getByTestId('pay-invoice');
  await expect(pay).toBeVisible();
  if (off) {
    await expect(pay).toBeDisabled();
    await expect(page.getByTestId('servicing-off-notice')).toContainText('temporarily unavailable');
    await expect(page.getByTestId('download-open-invoice')).toBeEnabled();
    const dl = page.waitForEvent('download', { timeout: 20_000 });
    await page.getByTestId('download-open-invoice').click();
    expect((await dl).suggestedFilename()).toMatch(/\.pdf$/i);
    await j.shot(page, 'owner-pay-disabled', true);
  } else {
    await expect(pay).toBeEnabled();
    await expect(page.getByTestId('servicing-off-notice')).toHaveCount(0);
    await j.shot(page, 'owner-pay-enabled', true);
  }
  await page.context().close();
}

async function adminChecks(browser: import('@playwright/test').Browser, off: boolean) {
  const s = readState().seeded;
  const page = await signInAdmin(browser);
  const status = await page.request.get('/api/v1/superadmin/subscription-billing/status');
  expect((await status.json()).data.servicing_enabled).toBe(!off);
  await page.goto('/admin/finance?section=subscriptions');
  await expect(page.getByTestId('subscription-payments')).toBeVisible({ timeout: 30_000 });
  await expect(page.getByTestId('servicing-disabled-banner')).toHaveCount(off ? 1 : 0);
  await page.getByRole('row').filter({ hasText: s.svcpend.name }).getByTestId('review-payment').click();
  await expect(page.getByTestId('payment-detail')).toBeVisible();
  await expect(page.getByTestId('view-proof')).toBeEnabled();      // reads keep working
  for (const id of ['action-verify', 'action-reject']) off ? await expect(page.getByTestId(id)).toBeDisabled() : await expect(page.getByTestId(id)).toBeEnabled();
  if (off) await expect(page.getByTestId('actions-disabled-note')).toBeVisible();
  await j.shot(page, off ? 'admin-payment-actions-disabled' : 'admin-payment-actions-enabled');
  await page.keyboard.press('Escape');
  await page.getByTestId('sub-view-exceptions').click();
  off ? await expect(page.getByTestId('open-exception')).toBeDisabled() : await expect(page.getByTestId('open-exception')).toBeEnabled();

  await page.goto(`/admin/businesses/${s.svc.business_id}?tab=plan_access`);
  await expect(page.getByTestId('business-subscription')).toBeVisible({ timeout: 30_000 });
  const ids = ['action-cancel', 'action-complimentary', 'action-schedule', 'void-invoice'];
  for (const id of ids) {
    const el = page.getByTestId(id).first();
    await expect(el).toBeVisible();
    off ? await expect(el).toBeDisabled() : (id === 'action-schedule' ? undefined : await expect(el).toBeEnabled());
  }
  await expect(page.getByTestId('invoice-row').first()).toBeVisible();   // reads still work
  await j.shot(page, off ? 'admin-business-controls-disabled' : 'admin-business-controls-enabled', true);
  await page.context().close();
}

test('servicing off: owner Pay and every SuperAdmin mutation are disabled up front; reads and downloads work', async ({ browser }) => {
  await restartBackend({ COMMERCIAL_MONTHLY_SERVICING_ENABLED: 'false' });
  await ownerChecks(browser, true);
  j.pass('owner-off', 'Pay disabled, "temporarily unavailable" notice shown, invoice PDF download still works.');
  await adminChecks(browser, true);
  j.pass('admin-off', 'status.servicing_enabled=false; banner shown; verify/reject/open-exception/cancel/complimentary/schedule/void disabled with the explanation; proof view and invoice list still readable.');
});

test('servicing on again (server restarted with the flag): everything is re-enabled', async ({ browser }) => {
  await restartBackend({ COMMERCIAL_MONTHLY_SERVICING_ENABLED: 'true' });
  await ownerChecks(browser, false);
  await adminChecks(browser, false);
  j.pass('on-again', 'After restarting the server with the flag on: Pay, verify, reject, open-exception, cancel, complimentary and void are enabled.');
});
