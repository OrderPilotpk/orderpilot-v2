import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Local product-wide audit (not part of CI): signs in as the seeded restaurants (dev:seed-monthly-integration, tag "loc") against the
 * real local backend and screenshots the surfaces a plan can unlock or lock, on desktop and on a phone. Output: docs/billing/audit-screenshots/.
 */
const BASE = process.env.AUDIT_BASE_URL ?? 'http://localhost:5173';
const PASSWORD = process.env.AUDIT_PASSWORD ?? '';
const OUT = path.resolve(process.cwd(), '../docs/billing/audit-screenshots');
test.use({ baseURL: BASE, launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {}, viewport: { width: 1440, height: 900 } });
test.describe.configure({ mode: 'serial' });
fs.mkdirSync(OUT, { recursive: true });
if (!PASSWORD) throw new Error('Set AUDIT_PASSWORD to the local seed password (see e2e/audit/README.md).');

// scenario -> owner; "package" says what the plan holds
const WHO: Record<string, string> = {
  exctrial: 'owner-exctrial-loc@example.test',      // trial, Basic
  excactive: 'owner-excactive-loc@example.test',    // active, Basic
  entitled: 'owner-entitled-loc@example.test',      // active, Pro
  expired: 'owner-expired-loc@example.test',        // expired
  renew: 'owner-renew-loc@example.test',            // active, renewal due
  payg: 'owner-payg-loc@example.test',              // pay as you go
  lock: 'owner-lock-loc@example.test',              // WhatsApp only
  svc: 'owner-svc-loc@example.test',                // branded menu only
  svcpend: 'owner-svcpend-loc@example.test',        // QR and web (payment pending)
  cancelme: 'owner-cancelme-loc@example.test',
  admin: 'verifier-loc@example.test',
};

async function login(page: Page, email: string) {
  await page.goto('/login');
  await page.locator('input[type="email"], input[name="email"]').first().fill(email);
  await page.locator('input[type="password"]').first().fill(PASSWORD);
  await page.getByRole('button', { name: /sign in|log in|login/i }).first().click();
  await page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 30_000 });
  await page.waitForLoadState('networkidle').catch(() => {});
}

async function shot(page: Page, name: string, route: string) {
  await page.goto(route);
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(1200);
  await page.screenshot({ path: path.join(OUT, `${name}.png`), fullPage: true });
}

const ROUTES: [string, string][] = [['overview', '/dashboard'], ['billing', '/billing'], ['inbox', '/inbox'], ['website', '/website'], ['tables', '/tables']];

for (const who of ['exctrial', 'excactive', 'entitled', 'expired', 'renew', 'payg', 'lock', 'svc', 'svcpend']) {
  test(`owner ${who} (desktop)`, async ({ page }) => {
    test.setTimeout(240_000);
    await login(page, WHO[who]);
    for (const [name, route] of ROUTES) await shot(page, `${who}-${name}`, route);
    expect(true).toBe(true);
  });
}

// A phone: the pages whose layout differs most.
for (const who of ['exctrial', 'expired', 'lock', 'svc']) {
  test.describe(`owner ${who} (mobile)`, () => {
    test.use({ viewport: { width: 390, height: 844 } });
    test(`mobile ${who}`, async ({ page }) => {
      test.setTimeout(240_000);
      await login(page, WHO[who]);
      for (const [name, route] of ROUTES.filter(([n]) => ['overview', 'billing', 'website'].includes(n))) await shot(page, `m-${who}-${name}`, route);
      expect(true).toBe(true);
    });
  });
}

test('change plan window (desktop) and cancel flow', async ({ page }) => {
  test.setTimeout(240_000);
  await login(page, WHO.lock);
  await page.goto('/website');
  await page.getByTestId('change-plan-open').click();
  await page.getByTestId('change-plan-dialog').waitFor();
  await page.getByTestId('plan-cards').waitFor();
  await page.waitForTimeout(800);
  await page.screenshot({ path: path.join(OUT, 'lock-change-plan-modal.png') });
  await page.getByTestId('choose-pkg-branded-menu').click();
  await expect(page.getByTestId('upgrade-pending')).toBeVisible();
  await page.screenshot({ path: path.join(OUT, 'lock-change-plan-requested.png') });

  await page.context().clearCookies();
  await page.evaluate(() => { localStorage.clear(); sessionStorage.clear(); });
  await login(page, WHO.cancelme);
  await page.goto('/billing');
  await page.getByTestId('cancel-subscription').click();
  await page.getByTestId('cancel-subscription-dialog').waitFor();
  await page.screenshot({ path: path.join(OUT, 'cancelme-cancel-dialog.png') });
  await page.getByTestId('confirm-cancel-subscription').click();
  await page.getByTestId('cancel-notice').waitFor();
  await page.waitForTimeout(600);
  await page.screenshot({ path: path.join(OUT, 'cancelme-cancelled-pending.png'), fullPage: true });
  await page.getByTestId('resume-subscription').click();
  await expect(page.getByTestId('cancel-notice')).toHaveCount(0);
});

test('superadmin', async ({ page }) => {
  test.setTimeout(180_000);
  await login(page, WHO.admin);
  await shot(page, 'admin-businesses', '/admin/businesses');
  await shot(page, 'admin-finance-upgrades', '/admin/finance?section=subscriptions&view=upgrades');
  await expect(page.getByText(/WhatsApp only|Lock Kitchen/i).first()).toBeVisible();
});
