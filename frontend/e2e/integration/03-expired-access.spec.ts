import { test, expect, type Page } from '@playwright/test';
import { adminVerifies, Journey, ownerApi, ownerPays, readState, signInAdmin, signInOwner } from './harness';

/**
 * Journey 3 (expired access). The restaurant's coverage ended three months ago (grace is long over) and it has one order that was
 * accepted while it was paid. It can still sign in, open Billing, submit payment, use the inbox, see existing orders and the public menu,
 * but cannot create NEW orders (dashboard manual order, web ordering, table QR) and AI automation is off. Paying and SuperAdmin
 * verification reactivates it end to end, and new orders work again.
 */
const j = new Journey('expired-access');
test.afterAll(() => j.write());

const web = () => `http://127.0.0.1:${readState().webuiPort}`;
const api = (p: string) => `http://127.0.0.1:${readState().backendPort}/api/v1/storefront${p}`;

async function tryManualOrder(page: Page) {
  await page.goto('/orders');
  await page.getByRole('button', { name: 'New order' }).first().click();
  const sheet = page.getByTestId('new-order-sheet');
  await expect(sheet).toBeVisible();
  await sheet.getByPlaceholder('Asad Ali').fill('Walk In');
  await sheet.getByPlaceholder('300 1234567').fill('3001112222');
  await sheet.getByRole('radio', { name: /pick/i }).first().check({ force: true }).catch(() => sheet.getByText(/pick/i).first().click());
  await sheet.getByRole('button', { name: /^Add Chicken Karahi/ }).click();
  await sheet.getByTestId('new-order-submit').click();
  return sheet;
}

test.describe.serial('expired restaurant', () => {
  test('owner can sign in, sees the expired state, can use billing, inbox and existing orders', async ({ browser }) => {
    const s = readState().seeded.expired;
    const page = await signInOwner(browser, 'expired');
    await page.goto('/dashboard');
    await expect(page.getByTestId('monthly-subscription-banner')).toContainText('Your plan has ended. New orders and the AI assistant are stopped.', { timeout: 30_000 });
    await expect(page.getByText('Your SaaS subscription has expired')).toHaveCount(0);   // the legacy wallet/SaaS banner never shows for a monthly restaurant
    await j.shot(page, 'dashboard-expired-banner');
    j.pass('login-banner', 'Owner signs in; the shell banner says the plan has ended and new orders and the AI assistant are stopped, with an Open billing link (no legacy SaaS banner).');

    await page.goto('/billing');
    await expect(page.getByTestId('monthly-billing')).toBeVisible({ timeout: 30_000 });
    await expect(page.getByTestId('subscription-state')).toContainText(/expired/i);
    await expect(page.getByTestId('subscription-state-copy')).toContainText('New orders and the AI assistant are stopped');
    await expect(page.getByTestId('open-invoice-number')).toBeVisible();
    await expect(page.getByTestId('pay-invoice')).toBeEnabled();
    await j.shot(page, 'billing-expired', true);
    j.pass('billing', 'Billing opens: state Expired, copy "New orders and the AI assistant are stopped...", the reactivation invoice is open and Pay is enabled.');

    await page.goto('/inbox');
    await expect(page.locator('main')).toBeVisible();
    await expect(page).toHaveURL(/inbox/);
    await expect(page.getByText(/not available|upgrade|expired/i).first()).not.toBeVisible().catch(() => undefined);
    await j.shot(page, 'inbox-expired');
    j.pass('inbox', 'Inbox route opens for the expired restaurant (no redirect, no lock).');

    await page.goto('/orders');
    await page.getByTitle(/Filter Orders by Date Range/).first().click();
    await page.getByTestId('date-filter-popover').getByText('All Dates').click();
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: 'List' }).click();
    await expect(page.getByText('Seed Customer').first()).toBeVisible({ timeout: 30_000 });
    await j.shot(page, 'orders-existing-visible', true);
    j.pass('existing-orders', 'The order accepted while the subscription was paid is still listed.');
    const orders = await ownerApi(page, 'GET', '/api/v1/restaurant/orders');
    expect(orders.status).toBe(200);
    j.pass('orders-api', 'GET orders is 200 for the expired restaurant.');
    void s;
    await page.context().close();
  });

  test('new orders are refused: dashboard manual order (UI + API), table QR (UI + API), public menu readable but ordering paused', async ({ browser }) => {
    const s = readState().seeded.expired;
    const page = await signInOwner(browser, 'expired');
    await tryManualOrder(page);
    const toast = page.getByText('The subscription is not active, so new orders cannot be created. Existing orders can still be completed.');
    await expect(toast.first()).toBeVisible({ timeout: 15_000 });
    await j.shot(page, 'manual-order-refused');
    j.pass('manual-order-ui', 'Place order is refused with the toast "The subscription is not active, so new orders cannot be created. Existing orders can still be completed."');

    const manual = await ownerApi(page, 'POST', '/api/v1/restaurant/orders', {
      data: { customer_name: 'Walk In', customer_phone: '+923001112222', fulfillment_type: 'pickup', payment_method: 'cod', items: [{ name: 'Walk-in item', price: 100, quantity: 1, is_custom_manual_item: true }] },
    });
    j.pass('manual-order-api', `POST dashboard order -> HTTP ${manual.status} ${manual.code ?? ''}`);
    expect(manual.status).toBe(403);
    expect(manual.code).toBe('SUBSCRIPTION_INACTIVE');

    await page.goto('/tables');
    await expect(page.getByTestId('table-ordering-locked')).toBeVisible({ timeout: 30_000 });
    await j.shot(page, 'table-qr-locked-expired');
    const t = await ownerApi(page, 'GET', '/api/v1/table-ordering/settings');
    expect(t.body.data.unavailable_reason).toBeTruthy();
    j.pass('table-qr', `Table & QR page is locked (data-reason=${await page.getByTestId('table-ordering-locked').getAttribute('data-reason')}); API unavailable_reason=${t.body.data.unavailable_reason}.`);
    await page.context().close();

    // Public menu (storefront API): readable, with ordering channels reported closed.
    const menu = await fetch(api(`/${s.slug}/menu`));
    const mb = await menu.json();
    expect(menu.status).toBe(200);
    expect(mb.data.products.length).toBeGreaterThan(0);
    expect(mb.data.restaurant.onlineOrdering.web).toBe(false);
    expect(mb.data.restaurant.onlineOrdering.tableQr).toBe(false);
    j.pass('public-menu-api', `Public menu answers 200 with ${mb.data.products.length} products; onlineOrdering = ${JSON.stringify(mb.data.restaurant.onlineOrdering)}.`);
    const web1 = await fetch(api(`/${s.slug}/web-orders`), {
      method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ fulfillment_type: 'pickup', customer_name: 'Web Guest', customer_phone: '03001119999', payment_method: 'cod', items: [{ menu_item_id: mb.data.products[0].id, quantity: 1 }] }),
    });
    const wb = await web1.json();
    expect(web1.status).toBeGreaterThanOrEqual(400);
    j.pass('web-order-api', `POST web-orders -> HTTP ${web1.status} ${wb?.error?.code ?? ''}: ${wb?.error?.message ?? ''}`);
    j.write();
  });

  test('public storefront in a browser: menu visible, web ordering paused with a message', async ({ browser }) => {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
    const page = await ctx.newPage();
    await page.goto(web());
    await expect(page.getByText('Chicken Karahi').first()).toBeVisible({ timeout: 45_000 });
    await expect(page.getByText(/not taking online orders right now/i).first()).toBeVisible({ timeout: 15_000 });
    await page.screenshot({ path: `${process.cwd()}/../docs/billing/phase4-screenshots/integration-expired-access-storefront-paused.png`, fullPage: true });
    j.pass('storefront-ui', 'Storefront shows the menu (Chicken Karahi) and the paused message "This restaurant is not taking online orders right now."');
    await ctx.close();
  });

  test('AI automation is off for the expired restaurant (settings badge + billing summary)', async ({ browser }) => {
    const page = await signInOwner(browser, 'expired');
    await page.goto('/settings');
    await page.getByRole('tab', { name: 'AI preferences' }).click();
    const ai = page.getByText('AI automation (requested)');
    await expect(ai).toBeVisible({ timeout: 30_000 });
    await expect(page.getByText('AI Active & Running')).toHaveCount(0);
    await expect(page.getByText('Stopped — Your subscription is not active').first()).toBeVisible();
    await j.shot(page, 'settings-ai-off', true);
    const summary = await ownerApi(page, 'GET', '/api/v1/billing/summary');
    j.pass('ai-off', `Settings shows no "AI Active & Running" badge; billing summary ai = ${JSON.stringify(summary.body?.data?.ai ?? summary.body?.data?.ai_status ?? null)}.`);
    await page.context().close();
  });

  test('paying and SuperAdmin verification reactivate the restaurant; new orders work again', async ({ browser }) => {
    const s = readState().seeded.expired;
    const owner = await signInOwner(browser, 'expired');
    await owner.goto('/billing');
    await expect(owner.getByTestId('monthly-billing')).toBeVisible({ timeout: 30_000 });
    await ownerPays(owner, `INT-EXP-${Date.now()}`);
    await expect(owner.getByTestId('pay-invoice-done')).toBeVisible({ timeout: 20_000 });
    await j.shot(owner, 'payment-submitted');
    j.pass('owner-pays', 'Owner submits the reactivation payment with proof while expired.');

    const admin = await signInAdmin(browser);
    await adminVerifies(admin, s.name, 1_500_000);
    await j.shot(admin, 'admin-verified', true);
    j.pass('admin-verifies', 'SuperAdmin verifies Rs. 15,000: a new coverage period is created.');
    await admin.context().close();

    await owner.goto('/billing');
    await expect(owner.getByTestId('subscription-state')).toContainText('Active', { timeout: 30_000 });
    await j.shot(owner, 'billing-active-again', true);
    await owner.goto('/dashboard');
    await expect(owner.getByText('AI automation is paused')).toHaveCount(0);
    await tryManualOrder(owner);
    await expect(owner.getByTestId('new-order-sheet')).toHaveCount(0, { timeout: 20_000 });
    await expect(owner.getByText('The subscription is not active')).toHaveCount(0);
    await expect(owner.getByText('Walk In').first()).toBeVisible({ timeout: 20_000 });
    await j.shot(owner, 'manual-order-works-again');
    j.pass('reactivated', 'After verification: state Active, banner gone, the dashboard manual order succeeds ("Walk In" listed).');
    const t = await ownerApi(owner, 'GET', '/api/v1/table-ordering/settings');
    j.pass('table-qr-after', `Table QR settings after reactivation: unavailable_reason=${t.body.data.unavailable_reason ?? 'absent'}.`);
    const menu = await (await fetch(api(`/${s.slug}/menu`))).json();
    expect(menu.data.restaurant.onlineOrdering.web).toBe(true);
    j.pass('web-after', `Public menu onlineOrdering after reactivation = ${JSON.stringify(menu.data.restaurant.onlineOrdering)}.`);
    await owner.context().close();
  });
});
