import { test, expect } from '@playwright/test';
import { artisan, Journey, loginBudget, newPage, PNG, restartBackend, signInAdmin, signInOwner } from './harness';

/**
 * Journey 6 (e): PAYG stays as it was on the integrated branch. A restaurant signs up, the SuperAdmin approves it explicitly as PAYG
 * (no subscription, no plan), the owner sees the wallet page (not the monthly billing page), and the wallet top-up flow works end to
 * end: owner claim with proof -> SuperAdmin verification credits the wallet.
 */
const j = new Journey('payg-unchanged');
test.afterAll(() => j.write());
test.setTimeout(300_000);
// New restaurants are approved as PAYG only while COMMERCIAL_PREPAID_BILLING_ENABLED is on (the server says so itself), so this journey
// restarts the served app with it on and restores it afterwards.
test.beforeAll(async () => { await restartBackend({ COMMERCIAL_PREPAID_BILLING_ENABLED: 'true' }); });
test.afterAll(async () => { await restartBackend({ COMMERCIAL_PREPAID_BILLING_ENABLED: 'false' }); });
const RUN = String(Date.now()).slice(-7);
const NAME = `INT Payg Grill ${RUN}`;
const EMAIL = `payg-${RUN}@example.test`;
const PW = 'Owner-int-Pass1!';

test('PAYG sign-up and explicit SuperAdmin approval as PAYG; the owner has no subscription page', async ({ browser }) => {
  const page = await newPage(browser);
  await page.goto('/signup');
  await page.locator('#businessName').fill(NAME);
  await page.locator('#phone').fill(`301${RUN}`);
  await page.locator('#address').fill('House 12, Latifabad Unit 7, Hyderabad');
  await page.locator('#name').fill('Payg Owner');
  await page.locator('#email').fill(EMAIL);
  await page.locator('#password').fill(PW);
  await page.locator('#terms').check();
  await expect(page.getByTestId('signup-plan-step')).toBeVisible({ timeout: 30_000 });
  await page.getByRole('radio', { name: /Starter/ }).check();
  await page.locator('#plan-consent').check();
  await page.getByRole('button', { name: /Start free trial/ }).click();
  await expect(page.getByText('Registration received')).toBeVisible({ timeout: 30_000 });
  await page.context().close();
  artisan(['dev:seed-monthly-onboarding', `--verify-email=${EMAIL}`]);
  j.pass('signup', 'Sign-up submitted (the plan step is shown, onboarding is on); the SuperAdmin will decide the model.');

  const admin = await signInAdmin(browser, 1280, 1100);
  await admin.goto('/admin/businesses');
  await admin.getByPlaceholder(/Search businesses/).fill(NAME);
  await admin.getByRole('button', { name: `Actions for ${NAME}` }).click();
  await admin.getByRole('menuitem', { name: /Approve with a free trial/ }).click();
  const dialog = admin.getByTestId('approve-business-dialog');
  await dialog.getByTestId('model-payg').check();
  await expect(dialog.getByTestId('plan-select')).toHaveCount(0);
  await j.shot(admin, 'approve-as-payg');
  await dialog.getByTestId('approve-confirm').click();
  await expect(dialog).toBeHidden({ timeout: 20_000 });
  j.pass('approval', 'SuperAdmin selects Pay as you go: the plan selector disappears; approval succeeds.');
  await admin.context().close();

  await loginBudget();
  const owner = await newPage(browser);
  await owner.goto('/login');
  await owner.getByLabel('Email').fill(EMAIL);
  await owner.getByLabel('Password', { exact: false }).first().fill(PW);
  await owner.getByRole('button', { name: /sign in|log in/i }).click();
  await owner.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 30_000 });
  await owner.goto('/billing');
  await expect(owner.getByTestId('monthly-billing')).toHaveCount(0);
  await expect(owner.getByTestId('wallet-billing')).toBeVisible({ timeout: 30_000 });
  await j.shot(owner, 'owner-wallet-page', true);
  j.pass('owner-page', 'Owner billing is the wallet page; no monthly subscription card.');
  await owner.context().close();
});

test('seeded PAYG restaurant: wallet page and the top-up flow (owner claim, SuperAdmin verification)', async ({ browser }) => {
  const owner = await signInOwner(browser, 'payg');
  await owner.goto('/billing');
  await expect(owner.getByTestId('wallet-card')).toBeVisible({ timeout: 30_000 });
  await expect(owner.getByTestId('wallet-available')).toContainText('Rs.');
  await expect(owner.getByTestId('monthly-billing')).toHaveCount(0);
  await j.shot(owner, 'wallet-before-topup', true);
  j.pass('wallet-page', 'Wallet card with the available balance; unchanged PAYG page.');

  await owner.getByTestId('add-money').click();
  const dlg = owner.getByTestId('add-money-dialog');
  await dlg.getByLabel('Amount in PKR').fill('1000');
  await dlg.getByRole('radio').first().click();
  await dlg.getByRole('button', { name: 'Continue' }).click();
  await expect(dlg.getByTestId('add-money-step-2')).toBeVisible();
  await dlg.getByRole('button', { name: /I.ve sent the payment/ }).click();
  await expect(dlg.getByTestId('add-money-step-3')).toBeVisible();
  await dlg.getByLabel('Transaction reference').fill(`INT-TOPUP-${Date.now()}`);
  await dlg.getByLabel('Payment proof').setInputFiles({ name: 'proof.png', mimeType: 'image/png', buffer: PNG });
  await j.shot(owner, 'topup-step3');
  await dlg.getByRole('button', { name: 'Submit request' }).click();
  await expect(dlg.getByTestId('add-money-done')).toBeVisible({ timeout: 20_000 });
  await j.shot(owner, 'topup-submitted');
  j.pass('topup-claim', 'Owner adds Rs. 1,000: three steps, proof attached, "waiting for verification".');
  await owner.context().close();

  const admin = await signInAdmin(browser);
  await admin.goto('/admin/finance?section=wallets');
  await expect(admin.getByTestId('wallet-topups')).toBeVisible({ timeout: 30_000 });
  await admin.getByTestId('topup-claim-row').filter({ hasText: 'INT Payg Kitchen' }).first().click();
  await admin.getByRole('button', { name: 'Verify Payment' }).click();
  await admin.getByLabel('I confirmed the funds were received').check();
  await admin.getByRole('button', { name: 'Verify and credit wallet' }).click();
  await expect(admin.getByText('Top-up verified. The wallet was credited.')).toBeVisible({ timeout: 20_000 });
  await j.shot(admin, 'topup-verified');
  j.pass('topup-verify', 'SuperAdmin verifies and the wallet is credited.');
  await admin.context().close();

  const again = await signInOwner(browser, 'payg');
  await again.goto('/billing');
  await expect(again.getByTestId('wallet-available')).toContainText('1,000', { timeout: 30_000 });
  await j.shot(again, 'wallet-after-topup', true);
  j.pass('wallet-credited', 'The owner wallet now shows Rs. 1,000.');
  await again.context().close();
});
