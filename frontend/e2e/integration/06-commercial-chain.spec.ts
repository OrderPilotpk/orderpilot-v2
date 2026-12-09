import { test, expect, type Page } from '@playwright/test';
import { adminVerifies, artisan, Journey, loginBudget, ownerPays, readState, signIn, signInAdmin, newPage } from './harness';

/**
 * Journey 6 (a)+(b): the whole monthly commercial chain for ONE restaurant, through the browser:
 *   sign-up -> SuperAdmin approval (monthly + plan) -> 14-day trial -> initial invoice -> owner payment with proof -> SuperAdmin
 *   verification -> covered -> renewal invoice -> early renewal payment -> verification -> contiguous coverage -> SuperAdmin reversal of
 *   the renewal -> the owner sees the reopened invoice and the earlier coverage end.
 *
 * Time: the server clock is real. The invoice jobs are the real artisan commands (`subscriptions:issue-invoices`), run with
 * COMMERCIAL_SUBSCRIPTION_INVOICE_LEAD_DAYS=60 in THEIR process env only, so that an invoice that is normally issued 7 days before a
 * period starts (the trial ends in 14 days, the first period ends ~44 days from now) becomes due now. The default 7-day lead window is
 * exercised by the seeded past-dated restaurants (journeys 2, 3, 4).
 */
const j = new Journey('commercial-chain');
const RUN = String(Date.now()).slice(-7);
const NAME = `INT Chain Grill ${RUN}`;
const EMAIL = `chain-${RUN}@example.test`;
const OWNER_PW = 'Owner-int-Pass1!';
const LEAD = { COMMERCIAL_SUBSCRIPTION_INVOICE_LEAD_DAYS: '60' };
test.afterAll(() => j.write({ restaurant: NAME, leadDaysForJobs: 60 }));
test.setTimeout(300_000);

/** The real invoice job, restricted to this restaurant's subscription so the seeded restaurants of other journeys are not touched. Retries a SQLite lock. */
function runInvoiceJob(): string {
  const id = artisan(['tinker', `--execute=echo \\App\\Models\\BusinessSubscription::query()->whereIn('business_id', \\App\\Models\\Business::query()->where('name', '${NAME}')->select('id'))->value('id');`]).trim();
  for (let attempt = 0; ; attempt++) {
    try { return artisan(['subscriptions:issue-invoices', `--subscription=${id}`], LEAD); } catch (e) { if (attempt >= 4) throw e; }
  }
}

async function ownerLogin(browser: import('@playwright/test').Browser): Promise<Page> {
  await loginBudget();
  const page = await newPage(browser);
  await page.goto('/login');
  await page.getByLabel('Email').fill(EMAIL);
  await page.getByLabel('Password', { exact: false }).first().fill(OWNER_PW);
  await page.getByRole('button', { name: /sign in|log in/i }).click();
  await page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 30_000 });
  return page;
}

let firstEnd = '';
let secondStart = '';

test.describe.serial('monthly chain', () => {
  test('1 sign-up with the monthly plan and consent, 2 SuperAdmin approval starts the trial', async ({ browser }) => {
    const page = await newPage(browser);
    await page.goto('/signup');
    await page.locator('#businessName').fill(NAME);
    await page.locator('#phone').fill(`300${RUN}`);
    await page.locator('#address').fill('House 12, Latifabad Unit 7, Hyderabad');
    await page.locator('#name').fill('Chain Owner');
    await page.locator('#email').fill(EMAIL);
    await page.locator('#password').fill(OWNER_PW);
    await page.locator('#terms').check();
    await expect(page.getByTestId('signup-plan-step')).toBeVisible({ timeout: 30_000 });
    await page.getByRole('radio', { name: /Starter/ }).check();
    await page.locator('#plan-consent').check();
    await page.getByRole('button', { name: /Start free trial/ }).click();
    await expect(page.getByText('Registration received')).toBeVisible({ timeout: 30_000 });
    await j.shot(page, 'signup-received');
    j.pass('signup', 'Sign-up with plan Starter (Rs. 12,500) and the plan consent: "Registration received".');
    await page.context().close();

    artisan(['dev:seed-monthly-onboarding', `--verify-email=${EMAIL}`]);
    const admin = await signInAdmin(browser, 1280, 1100);
    await admin.goto('/admin/businesses');
    await admin.getByPlaceholder(/Search businesses/).fill(NAME);
    await admin.getByRole('button', { name: `Actions for ${NAME}` }).click();
    await admin.getByRole('menuitem', { name: /Approve with a free trial/ }).click();
    const dialog = admin.getByTestId('approve-business-dialog');
    await expect(dialog.getByTestId('model-monthly_subscription')).toBeChecked();
    await expect(dialog.getByTestId('requested-plan')).toContainText('12,500');
    await dialog.getByTestId('approve-confirm').click();
    await expect(dialog).toBeHidden({ timeout: 20_000 });
    j.pass('approval', 'SuperAdmin approves with the model monthly + the requested plan; a 14-day trial starts.');
    await admin.context().close();

    const owner = await ownerLogin(browser);
    await owner.goto('/billing');
    await expect(owner.getByTestId('subscription-state')).toContainText('Free trial', { timeout: 30_000 });
    await j.shot(owner, 'owner-trial', true);
    j.pass('trial', 'Owner billing: Free trial, plan Starter.');
    await owner.context().close();
  });

  test('3 initial invoice (job) -> owner pays with proof -> SuperAdmin verifies', async ({ browser }) => {
    const out = runInvoiceJob();
    j.pass('invoice-job', `subscriptions:issue-invoices (lead 60 days): ${out.replace(/\s+/g, ' ').trim().slice(0, 160)}`);
    const owner = await ownerLogin(browser);
    await owner.goto('/billing');
    await expect(owner.getByTestId('open-invoice-number')).toBeVisible({ timeout: 30_000 });
    await expect(owner.getByTestId('open-invoice-amount')).toContainText('12,500');
    await ownerPays(owner, `CHAIN-1-${RUN}`);
    await expect(owner.getByTestId('pay-invoice-done')).toBeVisible({ timeout: 20_000 });
    j.pass('owner-pays-initial', 'Owner pays the initial invoice (Rs. 12,500) with a proof file.');
    await owner.context().close();

    const admin = await signInAdmin(browser);
    await adminVerifies(admin, NAME, 1_250_000);
    firstEnd = (await admin.getByTestId('period-end').innerText()).replace(/^.*?:\s*/, '');
    await j.shot(admin, 'initial-verified');
    j.pass('verify-initial', `SuperAdmin verifies; first period ends ${firstEnd}.`);
    await admin.context().close();
  });

  test('4 renewal invoice (job, lead window) -> early renewal payment -> contiguous coverage', async ({ browser }) => {
    runInvoiceJob();
    const owner = await ownerLogin(browser);
    await owner.goto('/billing');
    await expect(owner.getByTestId('open-invoice-number')).toBeVisible({ timeout: 30_000 });
    await expect(owner.getByTestId('invoice-history')).toContainText('Renewal');
    await j.shot(owner, 'renewal-invoice-open', true);
    await ownerPays(owner, `CHAIN-2-${RUN}`);
    await expect(owner.getByTestId('pay-invoice-done')).toBeVisible({ timeout: 20_000 });
    j.pass('owner-pays-renewal', 'A renewal invoice appears while the first period is still running; the owner pays it early.');
    await owner.context().close();

    const admin = await signInAdmin(browser);
    await adminVerifies(admin, NAME, 1_250_000);
    secondStart = (await admin.getByTestId('period-start').innerText()).replace(/^.*?:\s*/, '');
    const secondEnd = (await admin.getByTestId('period-end').innerText()).replace(/^.*?:\s*/, '');
    expect(secondStart).toBe(firstEnd);          // contiguous: the renewal starts exactly where the paid period ended
    await j.shot(admin, 'renewal-verified');
    j.pass('contiguous', `Renewal period starts ${secondStart} = end of the first period (${firstEnd}); ends ${secondEnd}. No gap, no overlap.`);
    await admin.context().close();
  });

  test('5 SuperAdmin reverses the renewal payment; the owner sees the reopened invoice and the earlier coverage end', async ({ browser }) => {
    const admin = await signInAdmin(browser);
    await admin.goto('/admin/finance?section=subscriptions&status=verified');
    await expect(admin.getByTestId('subscription-payments')).toBeVisible({ timeout: 30_000 });
    const rows = admin.getByRole('row').filter({ hasText: NAME });
    await expect(rows).toHaveCount(2);
    for (const i of [0, 1]) {                                       // open the renewal payment (list order is not guaranteed)
      await rows.nth(i).getByTestId('review-payment').click();
      await expect(admin.getByTestId('invoice-snapshot')).toContainText(/paid/);
      if ((await admin.getByTestId('invoice-snapshot').innerText()).includes('renewal')) break;
      await admin.keyboard.press('Escape');
    }
    await expect(admin.getByTestId('invoice-snapshot')).toContainText('renewal');
    await admin.getByTestId('action-reverse').click();
    const dlg = admin.getByTestId('reverse-dialog');
    await dlg.getByTestId('reason-input').fill('Bank recalled the renewal transfer');
    await j.shot(admin, 'reverse-dialog');
    await dlg.getByTestId('reason-confirm').click();
    await expect(admin.getByTestId('payment-status')).toHaveText('Reversed', { timeout: 20_000 });
    await j.shot(admin, 'reversed');
    j.pass('reverse', 'SuperAdmin reverses the renewal payment with a reason (consequences dialog).');
    await admin.context().close();

    const owner = await ownerLogin(browser);
    await owner.goto('/billing');
    await expect(owner.getByTestId('open-invoice-number')).toBeVisible({ timeout: 30_000 });
    await expect(owner.getByTestId('payment-status-reversed')).toBeVisible();
    await expect(owner.getByTestId('covered-until')).toContainText(firstEnd.replace(/-/g, ' '));
    await j.shot(owner, 'owner-after-reversal', true);
    j.pass('owner-sees', `Owner: the renewal invoice is open again, the payment shows Reversed, "Paid until" is back to ${firstEnd}.`);
    await owner.context().close();
  });
});
void readState; void signIn;
