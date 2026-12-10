import { test, expect } from '@playwright/test';
import { Journey, ownerApi, signInOwner } from './harness';

/**
 * Journey 1 (table-ordering lock). A monthly restaurant whose plan version lacks `table_ordering` sees the Table & QR page locked with
 * the clear message and no dead controls; an entitled monthly restaurant and a PAYG restaurant are unchanged. Both the UI and the
 * tenant API (`unavailable_reason`) are asserted.
 */
const j = new Journey('table-ordering-lock');
test.afterAll(() => j.write());

test('monthly restaurant whose plan lacks table_ordering: page locked, message clear, no dead controls, API says FEATURE_NOT_IN_PLAN', async ({ browser }) => {
  const page = await signInOwner(browser, 'lock');
  await page.goto('/tables');
  const locked = page.getByTestId('table-ordering-locked');
  await expect(locked).toBeVisible({ timeout: 30_000 });
  await expect(locked).toHaveAttribute('data-reason', 'FEATURE_NOT_IN_PLAN');
  await expect(locked).toContainText('Table QR ordering is not part of your plan');
  await expect(locked).toContainText('Contact OrderPilot to change your plan');
  // No dead controls anywhere in the page content: no enable switch, no save, no print, no table editor.
  const main = page.locator('main');
  await expect(main.getByRole('switch')).toHaveCount(0);
  await expect(main.getByRole('button', { name: /save|print|add table|rotate|download/i })).toHaveCount(0);
  await expect(main.getByText('Turn on table QR ordering')).toHaveCount(0);
  await j.shot(page, 'locked-plan-lacks-table-ordering', true);
  j.pass('locked-ui', 'Table & QR shows data-reason=FEATURE_NOT_IN_PLAN, the title "Table QR ordering is not part of your plan" and the contact-OrderPilot message; no switch, save, print, add-table or rotate control exists.');

  const api = await ownerApi(page, 'GET', '/api/v1/table-ordering/settings');
  expect(api.status).toBe(200);
  expect(api.body.data.unavailable_reason).toBe('FEATURE_NOT_IN_PLAN');
  j.pass('locked-api', `GET /table-ordering/settings -> unavailable_reason=${api.body.data.unavailable_reason}.`);
  const write = await ownerApi(page, 'PUT', '/api/v1/table-ordering/settings', { data: { enabled: true, tables: [{ number: '1' }] } });
  expect(write.status).toBeGreaterThanOrEqual(400);
  expect(write.status).toBeLessThan(500);
  j.pass('locked-api-write', `PUT /table-ordering/settings enabling the feature is refused: HTTP ${write.status} ${write.code ?? ''}.`);
  await page.context().close();
});

test('entitled monthly restaurant: the Table & QR controls are available and unchanged', async ({ browser }) => {
  const page = await signInOwner(browser, 'entitled');
  await page.goto('/tables');
  await expect(page.getByText('Turn on table QR ordering')).toBeVisible({ timeout: 30_000 });
  await expect(page.getByTestId('table-ordering-locked')).toHaveCount(0);
  await expect(page.getByRole('button', { name: /save/i }).first()).toBeEnabled();
  await j.shot(page, 'entitled-monthly', true);
  const api = await ownerApi(page, 'GET', '/api/v1/table-ordering/settings');
  expect(api.status).toBe(200);
  expect(api.body.data.unavailable_reason ?? null).toBeNull();
  j.pass('entitled', 'Plan Pro includes table_ordering: no lock, the switch and Save are present; unavailable_reason is absent.');
  await page.context().close();
});

test('PAYG restaurant: Table & QR page is unchanged (no plan lock)', async ({ browser }) => {
  const page = await signInOwner(browser, 'payg');
  await page.goto('/tables');
  await expect(page.getByText('Turn on table QR ordering')).toBeVisible({ timeout: 30_000 });
  await expect(page.getByTestId('table-ordering-locked')).toHaveCount(0);
  await j.shot(page, 'payg-unchanged', true);
  const api = await ownerApi(page, 'GET', '/api/v1/table-ordering/settings');
  expect(api.status).toBe(200);
  // PAYG is not governed by a plan: the only possible reason is the owner's own switch, which is not a lock.
  expect([null, 'OWNER_SETTING_OFF']).toContain(api.body.data.unavailable_reason ?? null);
  j.pass('payg', `PAYG restaurant: controls shown, unavailable_reason=${api.body.data.unavailable_reason ?? 'absent'} (owner switch only, never a plan lock).`);
  await page.context().close();
});
