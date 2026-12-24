import { test, expect, type Page } from '@playwright/test';
import path from 'node:path';
import fs from 'node:fs';
import { catalogFixture, dependencyErrorFixture, planDetailFixture, plansFixture } from './fixtures';

/**
 * FIXTURES ONLY. Drives the real Plan Builder UI in a real browser, but the network is intercepted and served with synthetic,
 * contract-conforming JSON (docs/billing/PLAN_BUILDER_API.md). It does NOT talk to the real backend. Purpose: reproducible screenshots
 * in docs/billing/phase2-screenshots/.
 *
 * Run (dashboard dev server on :5173):  npx playwright test e2e/plan-builder
 * Set PW_CHROMIUM to a Chromium executable if the bundled one is not installed.
 */
const OUT = path.resolve(process.cwd(), '../docs/billing/phase2-screenshots');
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
fs.mkdirSync(OUT, { recursive: true });

const ok = (data: unknown) => ({ status: 200, contentType: 'application/json', body: JSON.stringify({ data }) });

async function mock(page: Page, opts: { publication: boolean; publishFails?: boolean }) {
  await page.addInitScript(() => localStorage.setItem('orderpilot_session_active', 'true'));
  await page.route('**/api/v1/**', (route) => route.fulfill(ok({})));
  await page.route('**/api/v1/auth/me', (route) => route.fulfill(ok({
    user: { id: 'fixture-admin', name: 'Fixture Admin', email: 'admin@fixture.invalid', is_superadmin: true, two_factor_setup_required: false }, businesses: [],
  })));
  await page.route('**/commercial-billing/plan-catalog', (route) => route.fulfill(ok(catalogFixture(opts.publication))));
  await page.route('**/commercial-billing/subscription-plans**', async (route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const tail = url.pathname.split('/subscription-plans')[1] ?? '';
    if (method === 'GET' && tail === '') {
      const status = url.searchParams.get('status');
      return route.fulfill(ok(plansFixture().filter((p) => !status || p.status === status)));
    }
    if (method === 'GET') return route.fulfill(ok(planDetailFixture(tail.replace('/', ''))));
    if (tail.endsWith('/publish') && opts.publishFails) {
      return route.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify(dependencyErrorFixture()) });
    }
    return route.fulfill(ok(plansFixture()[1]));
  });
}

const shot = (page: Page, name: string, fullPage = false) => page.screenshot({ path: path.join(OUT, name), fullPage });
const growthRow = (page: Page) => page.locator('[data-testid="plan-row"][data-plan-id="p2"], [data-testid="plan-card"][data-plan-id="p2"]').filter({ visible: true });
const open = async (page: Page) => {
  await page.goto('/admin/finance?section=plans');
  await expect(growthRow(page)).toBeVisible();
};

test.describe('Plan Builder screenshots (intercepted fixtures)', () => {
  test('list, editor, publish dialog, history on desktop', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await mock(page, { publication: true });
    await open(page);
    await shot(page, 'plans-list-desktop.png');

    await growthRow(page).getByRole('button', { name: 'Edit draft' }).click();
    await expect(page.getByTestId('plan-editor')).toBeVisible();
    await expect(page.getByTestId('plan-preview')).toBeVisible();
    await shot(page, 'plan-editor-desktop.png');
    await page.keyboard.press('Escape');

    await growthRow(page).getByRole('button', { name: /^Publish/ }).click();
    await page.getByTestId('reason-input').fill('Raise the price and add FAQs');
    await shot(page, 'plan-publish-dialog-desktop.png');
    await page.keyboard.press('Escape');

    await growthRow(page).getByRole('button', { name: 'History' }).click();
    await expect(page.getByTestId('history-item').first()).toBeVisible();
    await shot(page, 'plan-version-history-desktop.png');
  });

  test('server validation error on publish', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await mock(page, { publication: true, publishFails: true });
    await open(page);
    await growthRow(page).getByRole('button', { name: /^Publish/ }).click();
    await page.getByTestId('reason-input').fill('Attempt publish');
    await page.getByTestId('reason-confirm').click();
    await expect(page.getByTestId('dialog-error')).toContainText('needs');
    await shot(page, 'plan-validation-error-desktop.png');
  });

  test('publication switched off', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await mock(page, { publication: false });
    await open(page);
    await expect(page.getByTestId('publication-off')).toBeVisible();
    await shot(page, 'plans-list-publication-off-desktop.png');
  });

  test('mobile list and editor', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await mock(page, { publication: true });
    await open(page);
    await shot(page, 'plans-list-mobile.png');
    await growthRow(page).getByRole('button', { name: 'Edit draft' }).click();
    await expect(page.getByTestId('plan-editor')).toBeVisible();
    await shot(page, 'plan-editor-mobile.png');
  });
});
