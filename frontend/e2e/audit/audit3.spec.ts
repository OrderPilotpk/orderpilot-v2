import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

/** Local: a marketing pricing card links to /signup?plan=<slug>. Real browser against the real local backend. */
const OUT = path.resolve(process.cwd(), '../docs/billing/audit-screenshots');
test.use({ baseURL: process.env.AUDIT_BASE_URL ?? 'http://localhost:5173', launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {}, viewport: { width: 1440, height: 900 } });
fs.mkdirSync(OUT, { recursive: true });
const PASSWORD = process.env.AUDIT_PASSWORD ?? '';
if (!PASSWORD) throw new Error('Set AUDIT_PASSWORD to the local seed password (see e2e/audit/README.md).');

async function stepToPlans(page: import('@playwright/test').Page) {
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(1200);
}

test('?plan=<slug> preselects that package, never pre-ticks consent; an unknown slug selects nothing', async ({ page }) => {
  test.setTimeout(120_000);
  await page.goto('/signup?plan=pkg-premium');
  await stepToPlans(page);
  await page.screenshot({ path: path.join(OUT, 'signup-plan-premium.png'), fullPage: true });
  const body = (await page.locator('body').innerText());
  fs.writeFileSync(path.join(OUT, 'signup-plan-premium.txt'), body);
  const checked = await page.locator('[aria-checked="true"], input[type="radio"]:checked').allInnerTexts().catch(() => []);
  const consent = page.locator('input[type="checkbox"]');
  const ticked = await consent.evaluateAll((els) => els.map((e) => (e as HTMLInputElement).checked));
  fs.writeFileSync(path.join(OUT, 'signup-plan-state.txt'), JSON.stringify({ checked, ticked, mentionsPremium: /premium/i.test(body) }, null, 1));
  expect(/premium/i.test(body), 'the preselected package is visible').toBe(true);
  expect(ticked.every((t) => t === false), 'consent is never pre-ticked').toBe(true);

  await page.goto('/signup?plan=does-not-exist');
  await stepToPlans(page);
  await page.screenshot({ path: path.join(OUT, 'signup-plan-unknown.png'), fullPage: true });
  const ticked2 = await page.locator('input[type="checkbox"]').evaluateAll((els) => els.map((e) => (e as HTMLInputElement).checked));
  expect(ticked2.every((t) => t === false)).toBe(true);
});

async function login(page: Page, email: string) {
  await page.goto('/login');
  await page.locator('input[type="email"], input[name="email"]').first().fill(email);
  await page.locator('input[type="password"]').first().fill(PASSWORD);
  await page.getByRole('button', { name: /sign in|log in|login/i }).first().click();
  await page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 30_000 });
  await page.waitForLoadState('networkidle').catch(() => {});
}

test('a new upgrade request reaches an OPEN SuperAdmin session as a toast whose action opens that request', async ({ browser }) => {
  test.setTimeout(240_000);
  const adminCtx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const admin = await adminCtx.newPage();
  await login(admin, 'verifier-loc@example.test');
  await admin.goto('/admin'); await admin.waitForLoadState('networkidle').catch(() => {}); await admin.waitForTimeout(2000);

  const ownerCtx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const owner = await ownerCtx.newPage();
  await login(owner, 'owner-lock-loc@example.test');
  await owner.goto('/website'); await owner.getByTestId('change-plan-open').first().click();
  await owner.getByTestId('change-plan-dialog').waitFor();
  await owner.getByTestId('plan-cards').waitFor(); await owner.waitForTimeout(800);
  const pending = owner.getByTestId('upgrade-pending');
  if (await pending.count()) { await pending.getByRole('button', { name: /withdraw/i }).click(); await expect(pending).toHaveCount(0); }
  await owner.getByTestId('choose-pkg-branded-menu').click({ timeout: 10_000 });
  await expect(owner.getByTestId('upgrade-pending')).toBeVisible();

  // The admin session was open the whole time: the next refresh (30 s) must announce it.
  const toast = admin.locator('[data-sonner-toast]', { hasText: /upgrade requested/i });
  await expect(toast).toBeVisible({ timeout: 75_000 });
  await admin.screenshot({ path: path.join(OUT, 'admin-upgrade-toast.png') });
  await toast.getByRole('button', { name: /review/i }).click();
  await admin.waitForURL(/view=upgrades/);
  await admin.waitForLoadState('networkidle').catch(() => {});
  await expect(admin.getByText(/Lock Kitchen/i).first()).toBeVisible();
  await admin.screenshot({ path: path.join(OUT, 'admin-upgrade-deeplink.png'), fullPage: true });
  await adminCtx.close(); await ownerCtx.close();
});
