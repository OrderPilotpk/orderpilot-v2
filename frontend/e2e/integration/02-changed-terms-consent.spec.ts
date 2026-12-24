import { test, expect } from '@playwright/test';
import { adminVerifies, Journey, ownerApi, ownerPays, readState, signInAdmin, signInOwner } from './harness';

/**
 * Journey 2 (changed-terms payment consent). The renewal invoice was issued by the real invoice service for a plan change that was
 * scheduled (Basic Rs. 8,000 -> Pro Rs. 15,000): `terms_changed` is true. The owner's pay dialog must show the changed-terms notice and
 * demand the extra acknowledgement; the server refuses a payment without it; with consent it is accepted and the SuperAdmin queue shows
 * the accepted version and amount.
 */
const j = new Journey('changed-terms');
test.afterAll(() => j.write());

test('owner: notice, extra acknowledgement required (UI and API), payment accepted with consent', async ({ browser }) => {
  const s = readState().seeded.terms;
  const page = await signInOwner(browser, 'terms');
  await page.goto('/billing');
  await expect(page.getByTestId('monthly-billing')).toBeVisible({ timeout: 30_000 });
  await expect(page.getByTestId('open-invoice-number')).toBeVisible();
  await expect(page.getByTestId('plan-name')).toHaveText('Basic, version 1');
  j.pass('billing-page', 'Owner billing shows the current plan Basic v1 and an open renewal invoice.');

  await page.getByTestId('pay-invoice').click();
  const dialog = page.getByTestId('pay-invoice-dialog');
  await expect(dialog).toBeVisible();
  await expect(dialog.getByTestId('pay-plan')).toContainText('Pro');
  await expect(dialog.getByTestId('pay-amount')).toContainText('15,000');
  await expect(dialog.getByTestId('terms-changed-notice')).toBeVisible();
  await expect(dialog.getByTestId('terms-changed-notice')).toContainText('different from your previous invoice');
  await expect(dialog.getByTestId('terms-ack')).toBeVisible();
  await j.shot(page, 'pay-dialog-terms-changed');
  j.pass('dialog-notice', 'Pay dialog names the new plan (Pro, Rs. 15,000) and shows the changed-terms notice plus the extra acknowledgement checkbox.');

  // Missing acknowledgement: refused in the form before any request.
  await dialog.getByRole('radio').first().check();
  await dialog.getByLabel('Transaction reference').fill(`INT-TERMS-${Date.now()}`);
  await dialog.getByTestId('proof-input').setInputFiles({ name: 'proof.png', mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64') });
  await dialog.getByTestId('consent').check();
  await dialog.getByTestId('pay-submit').click();
  await expect(dialog.getByTestId('pay-error')).toContainText('accept the changed plan terms');
  await j.shot(page, 'pay-dialog-ack-required');
  j.pass('ack-required-ui', 'Submitting without the changed-terms acknowledgement shows "Confirm that you accept the changed plan terms." and sends nothing.');

  // Direct API call without the acknowledgement: the server refuses it as well.
  const invoices = await ownerApi(page, 'GET', '/api/v1/billing/subscription/invoices');
  const open = (invoices.body.data as Array<{ id: string; status: string; terms_changed: boolean; plan_version_id: string; amount_minor: number }>).find((i) => i.status === 'open');
  expect(open?.terms_changed).toBe(true);
  const accounts = await ownerApi(page, 'GET', '/api/v1/billing/receiving-accounts');
  const accountId = accounts.body.data[0].id as string;
  const refused = await page.request.fetch(`/api/v1/billing/subscription/invoices/${open!.id}/payments`, {
    method: 'POST',
    headers: { Accept: 'application/json', 'X-Business-Id': (await page.evaluate(() => localStorage.getItem('orderpilot_business_id')))!, 'Idempotency-Key': `int-terms-noack-${Date.now()}` },
    multipart: {
      amount_minor: String(open!.amount_minor), receiving_account_id: accountId, reference: `INT-NOACK-${Date.now()}`, accepted_plan_version_id: open!.plan_version_id,
      accepted_amount_minor: String(open!.amount_minor), terms_acknowledged: '0', proof: { name: 'proof.png', mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64') },
    },
  });
  const refusedBody = await refused.json();
  expect(refused.status()).toBeGreaterThanOrEqual(400);
  expect(refused.status()).toBeLessThan(500);
  j.pass('ack-required-api', `Direct POST without terms_acknowledged is refused: HTTP ${refused.status()} ${refusedBody?.error?.code ?? ''}.`);

  // With the acknowledgement the dialog goes through.
  await dialog.getByTestId('terms-ack').check();
  await dialog.getByTestId('pay-submit').click();
  await expect(dialog.getByTestId('pay-invoice-done')).toBeVisible({ timeout: 20_000 });
  await j.shot(page, 'payment-submitted');
  j.pass('accepted', 'With both checkboxes the payment is accepted and waits for verification.');
  await page.context().close();

  // SuperAdmin: the queue row and the detail show what the restaurant accepted.
  const admin = await signInAdmin(browser);
  await admin.goto('/admin/finance?section=subscriptions');
  const row = admin.getByRole('row').filter({ hasText: s.name });
  await expect(row).toBeVisible({ timeout: 30_000 });
  await row.getByTestId('review-payment').click();
  await expect(admin.getByTestId('payment-detail')).toBeVisible();
  await expect(admin.getByText('Plan terms changed since last period')).toBeVisible();
  await expect(admin.getByTestId('consent')).toContainText('Accepted Rs. 15,000');
  await expect(admin.getByTestId('consent')).toContainText('Pro v1');
  await expect(admin.getByTestId('consent-match')).toBeVisible();
  await expect(admin.getByTestId('plan-snapshot')).toContainText('Pro v1');
  await j.shot(admin, 'admin-queue-accepted-version', true);
  j.pass('admin-detail', 'SuperAdmin payment detail: "Plan terms changed since last period" badge, "Accepted Rs. 15,000.00 per month for Pro v1" and "Matches the invoice".');
  await adminVerifies(admin, s.name, 1_500_000);
  j.pass('verified', 'SuperAdmin verifies Rs. 15,000: coverage period created for the new plan.');
  await admin.context().close();
});
