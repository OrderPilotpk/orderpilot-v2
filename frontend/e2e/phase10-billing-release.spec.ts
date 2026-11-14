import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';

/**
 * COVERAGE HONESTY — what each test really drives (see docs/billing/PHASE_10_REPORT.md §7):
 *   [UI]       a real browser interaction (login form, navigation, rendering, dialog, clicks) asserted on what the user sees
 *   [API]      a call made with the signed-in browser session's cookies through fetch(); no UI is driven
 * NOT covered by any test here: placing an order through the real storefront/checkout, WhatsApp provider/webhook processing and
 * AI order creation, the owner's top-up submission form with proof upload, order completion in the restaurant UI (commission
 * settlement is proven by backend tests, not by the browser), and the SuperAdmin Wallet Top-ups verification screen.
 *
 * Phase 10 seeded browser E2E for the PAYG billing release. NOT part of the normal test run: it needs the disposable stack that
 * `backend/scripts/e2e-run.sh` builds (verified throw-away PostgreSQL, synthetic fixtures, API on :8000, dashboard on :5173).
 * Every figure below is synthetic; no real money, person or provider is involved.
 */
const fixtures = JSON.parse(fs.readFileSync(process.env.E2E_FIXTURES ?? '', 'utf8'));
const PASSWORD: string = fixtures.password;

test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
test.describe.configure({ mode: 'serial' });

async function login(page: Page, email: string) {
  await page.goto('/login');
  await page.getByPlaceholder('you@business.pk').fill(email);
  await page.locator('input[type="password"]').fill(PASSWORD);
  await page.getByRole('button', { name: /sign in|log in|login/i }).first().click();
  await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 20_000 });
}

const api = (page: Page, method: string, path: string, body?: unknown) =>
  page.evaluate(async ({ method, path, body }) => {
    const response = await fetch(`/api/v1${path}`, {
      method, credentials: 'include', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: body === undefined ? undefined : JSON.stringify(body),
    });
    return { status: response.status, json: await response.json().catch(() => null) };
  }, { method, path, body });

const pageErrors: string[] = [];
test.beforeEach(({ page }) => { page.on('pageerror', (error) => pageErrors.push(String(error))); });
test.afterEach(() => { expect(pageErrors, 'no uncaught page errors').toEqual([]); });

test.describe('Restaurant owner', () => {
  test('[UI] a funded owner sees the exact wallet (a pending claim is not money)', async ({ page }) => {
    await login(page, 'owner.paid@e2e.test');
    await page.goto('/settings?tab=billing_usage');
    await expect(page.getByTestId('wallet-billing')).toBeVisible();
    await expect(page.getByTestId('wallet-balance')).toHaveText('Rs. 1,000.00');             // the verified Rs 1,000 claim; the pending Rs 600 is not money yet
    await expect(page.getByTestId('wallet-reserved')).toHaveText('Rs. 0.00');
    await expect(page.getByTestId('wallet-available')).toHaveText('Rs. 1,000.00');
    await page.screenshot({ path: 'test-results/phase10-owner-billing.png', fullPage: true });
  });

  test('[UI] a manager sees the wallet but the add-funds control is disabled', async ({ page }) => {
    await login(page, 'manager.paid@e2e.test');
    await page.goto('/settings?tab=billing_usage');
    await expect(page.getByTestId('wallet-balance')).toHaveText('Rs. 1,000.00');
    const fundButtons = page.getByRole('button', { name: /add money|add funds/i });
    expect(await fundButtons.count(), 'the add-funds control is shown, but read-only').toBeGreaterThan(0);
    for (const button of await fundButtons.all()) await expect(button).toBeDisabled();
    await expect(page.getByText(/only the restaurant owner/i).first()).toBeVisible();
  });

  test('[UI] an owner whose top-up was recalled sees the negative wallet plainly', async ({ page }) => {
    await login(page, 'owner.negative@e2e.test');
    await page.goto('/settings?tab=billing_usage');
    await expect(page.getByTestId('wallet-balance')).toHaveText('-Rs. 300.00');
    await expect(page.getByTestId('wallet-available')).toHaveText('-Rs. 300.00');
  });

  test('[UI] a legacy weekly restaurant is not shown a wallet', async ({ page }) => {
    await login(page, 'owner.weekly@e2e.test');
    await page.goto('/settings?tab=billing_usage');
    await expect(page.getByTestId('wallet-billing')).toHaveCount(0);
  });
});

test.describe('Signup, approval and the exact 14-day trial', () => {
  test('[API+UI] signup and approval by API; exact 14-day trial; repeat approval 409; the new owner signs in through the UI and sees the trial', async ({ browser }) => {
    const admin = await (await browser.newContext()).newPage();
    pageErrors.length = 0;
    await login(admin, 'admin@e2e.test');
    const owner = await (await browser.newContext()).newPage();
    await owner.goto('/signup');
    const signup = await api(owner, 'POST', '/auth/signup', {
      name: 'E2E New Owner', email: 'owner.new@e2e.test', password: PASSWORD, business_name: 'E2E New Kitchen', business_type: 'restaurant',
      address: 'Plot 22, Saddar, Hyderabad', phone: '+923001199777',
    });
    expect(signup.status).toBe(201);

    const list = await api(admin, 'GET', '/superadmin/businesses?search=E2E%20New%20Kitchen');
    const id = (list.json?.data?.data ?? list.json?.data ?? []).find((b: { name: string }) => b.name === 'E2E New Kitchen')?.id;
    expect(id, 'the pending registration is listed').toBeTruthy();
    const listed = (list.json?.data?.data ?? list.json?.data ?? []).find((b: { id: string }) => b.id === id);
    expect(listed?.approval_status ?? listed?.status, 'it is pending before the approval').toBe('pending');

    const approved = await api(admin, 'POST', `/superadmin/businesses/${id}/approve`);
    expect(approved.status).toBe(200);
    const started = new Date(approved.json.data.trial_started_at).getTime();
    const ends = new Date(approved.json.data.trial_ends_at).getTime();
    expect(ends - started).toBe(14 * 24 * 60 * 60 * 1000);                                 // exactly 14 days
    expect((await api(admin, 'POST', `/superadmin/businesses/${id}/approve`)).status).toBe(409);   // no second approval, no extension

    // A self-registered owner must verify the email address before signing in (the real rule). The mail goes to the array mailer, so
    // the link click is replaced by a fixture script that marks this synthetic address verified in the disposable database only.
    expect(signup.json?.data?.user?.id, 'signup returns the new user').toBeTruthy();
    execFileSync('php', ['tests/E2E/verify-email.php', 'owner.new@e2e.test'], { cwd: '../backend', stdio: 'pipe' });

    await login(owner, 'owner.new@e2e.test');
    await owner.goto('/settings?tab=billing_usage');
    await expect(owner.getByTestId('wallet-billing')).toBeVisible();
    await expect(owner.getByText(/free trial/i).first()).toBeVisible();
  });
});

test.describe('SuperAdmin', () => {
  test('[UI] the PAYG health, restaurant list and drill-down agree with the seeded ledger', async ({ page }) => {
    pageErrors.length = 0;
    await login(page, 'admin@e2e.test');
    await page.goto('/admin/finance?section=payg');
    await expect(page.getByTestId('payg-health')).toBeVisible();
    await expect(page.getByTestId('kpi-negative-count')).toHaveText('1');
    await expect(page.getByTestId('kpi-negative-total')).toHaveText('-Rs. 300.00');
    await expect(page.getByTestId('kpi-pending-topups')).toHaveText('1');
    await expect(page.getByTestId('kpi-pending-amount')).toHaveText('Rs. 600.00');
    await expect(page.getByTestId('anomaly-ledger_mismatch')).toHaveAttribute('data-count', '0');   // every wallet reconciles to its ledger
    await page.screenshot({ path: 'test-results/phase10-admin-health.png', fullPage: true });

    await page.goto('/admin/finance?section=payg&payg=restaurants&pcohort=negative');
    await expect(page.getByTestId('payg-row')).toHaveCount(1);
    await expect(page.getByTestId('row-balance')).toContainText('-Rs. 300.00');
    await page.getByRole('button', { name: /^Open E2E Negative Cafe/ }).click();
    await expect(page.getByTestId('ledger-section')).toBeVisible();
    await expect(page.getByTestId('wallet-balance')).toHaveText('-Rs. 300.00');
    await expect(page.getByTestId('bk-total')).toHaveText('-Rs. 300.00');                      // the breakdown sums to the wallet
    await expect(page.getByTestId('mismatch-alert')).toHaveCount(0);
  });

  test('[UI+API] the incident is acknowledged through the confirmation dialog (double click = one audited action)', async ({ page }) => {
    pageErrors.length = 0;
    await login(page, 'admin@e2e.test');
    await page.goto('/admin/finance?section=payg&payg=incidents');
    await expect(page.getByTestId('incident-row')).toHaveCount(1);
    const opener = page.getByRole('button', { name: 'Acknowledge', exact: true });
    await opener.click();
    const confirm = page.getByTestId('incident-confirm');
    await expect(confirm).toBeDisabled();
    await page.getByTestId('incident-reason').fill('Owner called; a new top-up is promised');
    await confirm.dblclick();                                                              // a double submission
    await expect(page.getByTestId('incident-notice')).toContainText(/acknowledged/i);
    await expect(page.getByTestId('incident-row').first()).toHaveAttribute('data-status', 'acknowledged');
    await expect(page.getByTestId('incident-row').first().getByRole('button', { name: 'Acknowledged', exact: true })).toBeDisabled();

    const audit = await api(page, 'GET', `/superadmin/commercial-billing/businesses/${fixtures.negative.id}/audit?per_page=30`);
    const acknowledgements = (audit.json?.data ?? []).filter((row: { action: string }) => /acknowledg/i.test(row.action));
    expect(acknowledgements, 'exactly one audited acknowledgement despite the double click').toHaveLength(1);
  });

  test('[API only] a pending claim is verified through the SuperAdmin API; wallet and read model move together (the verification UI is NOT driven)', async ({ page }) => {
    pageErrors.length = 0;
    await login(page, 'admin@e2e.test');
    const before = await api(page, 'GET', `/superadmin/commercial-billing/businesses/${fixtures.paid.id}/prepaid-detail`);
    expect(before.json.data.wallet.balance_minor).toBe(100_000);

    const verified = await api(page, 'POST', `/superadmin/commercial-billing/wallet-topups/${fixtures.pending_claim}/verify`);
    expect([200, 201]).toContain(verified.status);
    const repeat = await api(page, 'POST', `/superadmin/commercial-billing/wallet-topups/${fixtures.pending_claim}/verify`);
    expect([200, 201, 409, 422]).toContain(repeat.status);                                   // an idempotent replay or a refusal, never a second credit

    const after = await api(page, 'GET', `/superadmin/commercial-billing/businesses/${fixtures.paid.id}/prepaid-detail`);
    expect(after.json.data.wallet.balance_minor).toBe(160_000);
    expect(after.json.data.ledger.matches_wallet).toBe(true);
    expect(after.json.data.ledger.integrity.ok).toBe(true);
    expect(after.json.data.topups.pending.count).toBe(0);
  });

  test('[UI+API] the legacy weekly restaurant is outside the PAYG cohort', async ({ page }) => {
    pageErrors.length = 0;
    await login(page, 'admin@e2e.test');
    await page.goto('/admin/finance?section=payg&payg=restaurants');
    await expect(page.getByText('E2E Weekly Legacy')).toHaveCount(0);
    const detail = await api(page, 'GET', `/superadmin/commercial-billing/businesses/${fixtures.weekly.id}/prepaid-detail`);
    expect(detail.json.data.is_prepaid).toBe(false);
  });

  test('[API only] a restaurant owner gets 403 from the SuperAdmin finance API', async ({ page }) => {
    pageErrors.length = 0;
    await login(page, 'owner.paid@e2e.test');
    const response = await api(page, 'GET', '/superadmin/commercial-billing/prepaid/overview');
    expect(response.status).toBe(403);
  });
});
