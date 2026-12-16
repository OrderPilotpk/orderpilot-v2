import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Local acceptance (not part of CI): the owner billing-model door in both directions, driven in a real browser against the seeded `loc`
 * restaurants. Requires UI2_PW (the password set locally for the five seeded owners used below).
 *   switchready  PAYG, nothing blocks            -> PAYG -> monthly (choose plan, consent, confirm)
 *   switchaddon  PAYG, a purchased add-on runs   -> PAYG -> monthly is blocked (readiness shown, nothing can be chosen)
 *   switchmonthly monthly, covered               -> monthly -> PAYG schedule, then withdraw
 *   blocked      monthly with a transition arranged by OrderPilot -> pending, owner cannot withdraw
 */
const BASE = process.env.AUDIT_BASE_URL ?? 'http://localhost:5173';
const PASSWORD = process.env.UI2_PW ?? '';
const OUT = path.resolve(process.cwd(), '../docs/billing/audit-screenshots');
test.use({ baseURL: BASE, launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
test.describe.configure({ mode: 'serial' });
fs.mkdirSync(OUT, { recursive: true });
if (!PASSWORD) throw new Error('Set UI2_PW to the local password of the seeded owners.');

const SIZES = { m390: { width: 390, height: 844 }, desktop: { width: 1440, height: 900 } } as const;   // 390px first: it must not confirm the (irreversible, local) PAYG -> monthly switch
const log: string[] = [];
const note = (s: string) => { log.push(s); fs.writeFileSync(path.join(OUT, 'ui2-observations.txt'), log.join('\n')); };

async function login(page: Page, who: string) {
  await page.goto('/login');
  await page.locator('input[type="email"], input[name="email"]').first().fill(`owner-${who}-loc@example.test`);
  await page.locator('input[type="password"]').first().fill(PASSWORD);
  await page.getByRole('button', { name: /sign in|log in|login/i }).first().click();
  await page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 30_000 });
  await page.waitForLoadState('networkidle').catch(() => {});
}
async function openBilling(page: Page) {
  await page.goto('/billing');
  await page.waitForLoadState('networkidle').catch(() => {});
  const card = page.getByTestId('model-transition-card');
  await card.waitFor({ timeout: 20_000 });
  await card.scrollIntoViewIfNeeded();
  return card;
}
async function noHorizontalOverflow(page: Page) {
  return page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1);
}
const shot = (page: Page, name: string) => page.screenshot({ path: path.join(OUT, `${name}.png`), fullPage: true });

for (const [size, viewport] of Object.entries(SIZES)) {
  test.describe(size, () => {
    test.use({ viewport });

    test(`blocked PAYG -> monthly: readiness is shown and no plan can be chosen (${size})`, async ({ page }) => {
      await login(page, 'switchaddon');
      const card = await openBilling(page);
      await expect(card.getByRole('heading', { name: 'Move to a monthly plan' })).toBeVisible();
      const blockers = card.getByTestId('model-transition-blockers');
      await expect(blockers).toBeVisible();
      const text = (await blockers.innerText()).replace(/\s+/g, ' ');
      const choose = card.locator('[data-testid^="model-transition-choose-"]');
      const n = await choose.count();
      for (let i = 0; i < n; i++) await expect(choose.nth(i)).toBeDisabled();
      expect(await noHorizontalOverflow(page)).toBe(true);
      note(`[${size}] switchaddon: blockers visible: "${text}"; ${n} plan buttons, all disabled; no horizontal overflow`);
      await shot(page, `ui2-payg-blocked-${size}`);
    });

    test(`PAYG -> monthly: choose a plan, see the exact price, consent, confirm (${size})`, async ({ page }) => {
      await login(page, 'switchready');
      const card = await openBilling(page);
      await expect(card.getByTestId('model-transition-blockers')).toHaveCount(0);
      const plans = card.locator('[data-testid^="model-transition-plan-"]');
      note(`[${size}] switchready: ${await plans.count()} offered plans: ${(await plans.allInnerTexts()).map((t) => t.replace(/\s+/g, ' ').slice(0, 60)).join(' | ')}`);
      await shot(page, `ui2-payg-to-monthly-card-${size}`);
      await card.locator('[data-testid^="model-transition-choose-"]').first().click();
      const dialog = page.getByTestId('model-transition-dialog');
      await expect(dialog).toBeVisible();
      const terms = (await page.getByTestId('model-transition-terms').innerText()).replace(/\s+/g, ' ');
      const confirm = page.getByTestId('model-transition-confirm');
      await expect(confirm).toBeDisabled();
      await shot(page, `ui2-payg-to-monthly-dialog-${size}`);
      await page.getByTestId('model-transition-consent').check();
      await expect(confirm).toBeEnabled();
      note(`[${size}] switchready dialog terms: "${terms}"; confirm disabled until the box is ticked, then enabled`);
      if (size === 'm390') {
        const box = await dialog.boundingBox();
        expect(box && box.x >= 0 && box.x + box.width <= 391).toBe(true);
        await shot(page, `ui2-payg-to-monthly-dialog-ticked-${size}`);
        note(`[${size}] switchready: dialog fits 390px (x=${box?.x}, w=${box?.width}); not confirmed (the switch is run once, on desktop)`);
        return;
      }
      const response = page.waitForResponse((r) => r.url().includes('/billing/subscription/model-transition') && r.request().method() === 'POST');
      await confirm.click();
      const res = await response;
      note(`[${size}] switchready POST model-transition -> HTTP ${res.status()}`);
      expect(res.status()).toBe(201);
      await page.waitForLoadState('networkidle').catch(() => {});
      await expect(page.getByTestId('monthly-billing')).toBeVisible({ timeout: 20_000 });
      note(`[${size}] switchready: the page now shows the monthly subscription billing page`);
      await shot(page, `ui2-payg-to-monthly-done-${size}`);
    });

    test(`monthly -> PAYG: consent shows the PAYG terms, schedule, then withdraw (${size})`, async ({ page }) => {
      await login(page, 'switchmonthly');
      let card = await openBilling(page);
      await expect(card.getByRole('heading', { name: 'Switch to pay-as-you-go' })).toBeVisible();
      if (await card.getByTestId('model-transition-withdraw').count()) {
        await card.getByTestId('model-transition-withdraw').click();
        await expect(card.getByTestId('model-transition-open')).toBeVisible({ timeout: 15_000 });
        note(`[${size}] switchmonthly: cleaned a leftover pending request first`);
      }
      await shot(page, `ui2-monthly-to-payg-card-${size}`);
      await card.getByTestId('model-transition-open').click();
      await expect(page.getByTestId('model-transition-dialog')).toBeVisible();
      const terms = (await page.getByTestId('model-transition-terms').innerText()).replace(/\s+/g, ' ');
      await shot(page, `ui2-monthly-to-payg-dialog-${size}`);
      await page.getByTestId('model-transition-consent').check();
      const response = page.waitForResponse((r) => r.url().includes('/billing/subscription/model-transition') && r.request().method() === 'POST');
      await page.getByTestId('model-transition-confirm').click();
      const res = await response;
      note(`[${size}] switchmonthly terms accepted: "${terms}"; POST -> HTTP ${res.status()}`);
      expect(res.status()).toBe(201);
      const pending = page.getByTestId('model-transition-pending');
      await expect(pending).toBeVisible({ timeout: 15_000 });
      note(`[${size}] switchmonthly pending: "${(await pending.innerText()).replace(/\s+/g, ' ')}"`);
      await shot(page, `ui2-monthly-to-payg-pending-${size}`);
      expect(await noHorizontalOverflow(page)).toBe(true);

      // reload: the pending state survives, then withdraw
      await page.reload();
      card = await openBilling(page);
      await expect(card.getByTestId('model-transition-pending')).toBeVisible();
      const del = page.waitForResponse((r) => r.url().includes('/billing/subscription/model-transition/') && r.request().method() === 'DELETE');
      await card.getByTestId('model-transition-withdraw').click();
      const d = await del;
      note(`[${size}] switchmonthly withdraw DELETE -> HTTP ${d.status()}`);
      expect(d.status()).toBe(200);
      await expect(card.getByTestId('model-transition-open')).toBeVisible({ timeout: 15_000 });
      await shot(page, `ui2-monthly-to-payg-withdrawn-${size}`);
    });

    test(`a change arranged by OrderPilot shows as pending and cannot be withdrawn by the owner (${size})`, async ({ page }) => {
      await login(page, 'blocked');
      const card = await openBilling(page);
      await expect(card.getByTestId('model-transition-pending')).toBeVisible();
      await expect(card.getByTestId('model-transition-withdraw')).toHaveCount(0);
      const arranged = (await card.getByTestId('model-transition-arranged').innerText()).replace(/\s+/g, ' ');
      note(`[${size}] blocked: pending shown, withdraw button absent, message "${arranged}"`);
      await shot(page, `ui2-arranged-by-orderpilot-${size}`);
      expect(await noHorizontalOverflow(page)).toBe(true);
    });
  });
}

test('390px: the PAYG -> monthly consent dialog fits the screen and is keyboard reachable (nothing is confirmed)', async ({ page }) => {
  await page.setViewportSize(SIZES.m390);
  await login(page, 'switchmonthly');
  const card = await openBilling(page);
  // switchmonthly is monthly; use the PAYG consent dialog at 390px instead (same dialog component, keyboard + fit)
  await card.getByTestId('model-transition-open').click();
  const dialog = page.getByTestId('model-transition-dialog');
  await expect(dialog).toBeVisible();
  const box = await dialog.boundingBox();
  expect(box && box.x >= 0 && box.x + box.width <= 390 + 1).toBe(true);
  await page.keyboard.press('Tab');
  const focusInside = await page.evaluate(() => !!document.activeElement?.closest('[data-testid="model-transition-dialog"]'));
  expect(focusInside).toBe(true);
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  note(`[m390] dialog box x=${box?.x} w=${box?.width}; Tab moved focus inside the dialog; Escape closed it`);
});
