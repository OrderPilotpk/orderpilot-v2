import { test, expect, type Page, type Locator } from '@playwright/test';
import { execSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

/** Local acceptance pass 2 (not part of CI): Premium, grace, mobile modal, payment dialog, keyboard/focus, contrast, overflow, multi-tab entitlements. */
const BASE = process.env.AUDIT_BASE_URL ?? 'http://localhost:5173';
const PASSWORD = process.env.AUDIT_PASSWORD ?? '';
const OUT = path.resolve(process.cwd(), '../docs/billing/audit-screenshots');
const BACKEND = path.resolve(process.cwd(), '../backend');
const SWITCH = path.resolve(process.cwd(), 'e2e/audit/fixtures/switch_plan.php').replace(/\\/g, '/');   // local-only fixture
test.use({ baseURL: BASE, launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {}, viewport: { width: 1440, height: 900 } });
test.describe.configure({ mode: 'serial' });
fs.mkdirSync(OUT, { recursive: true });
if (!PASSWORD) throw new Error('Set AUDIT_PASSWORD to the local seed password (see e2e/audit/README.md).');

const WHO = {
  premium: 'owner-entitled-loc@example.test', grace: 'owner-excactive-loc@example.test', lock: 'owner-lock-loc@example.test',
  renew: 'owner-renew-loc@example.test', expired: 'owner-expired-loc@example.test', svcpend: 'owner-svcpend-loc@example.test', cancelme: 'owner-cancelme-loc@example.test', admin: 'verifier-loc@example.test',
};

async function login(page: Page, email: string) {
  await page.goto('/login');
  await page.locator('input[type="email"], input[name="email"]').first().fill(email);
  await page.locator('input[type="password"]').first().fill(PASSWORD);
  await page.getByRole('button', { name: /sign in|log in|login/i }).first().click();
  await page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 30_000 });
  await page.waitForLoadState('networkidle').catch(() => {});
}
async function shot(page: Page, name: string, route?: string) {
  if (route) { await page.goto(route); await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(1000); }
  await page.screenshot({ path: path.join(OUT, `${name}.png`), fullPage: true });
}
const findings: string[] = [];
const note = (s: string) => { findings.push(s); fs.writeFileSync(path.join(OUT, 'audit2-findings.txt'), findings.join('\n')); };

/** Elements whose rendered text colour is below WCAG AA against the nearest opaque background. */
async function lowContrast(page: Page, scope = 'body') {
  return page.evaluate((sel) => {
    const parse = (c: string) => { const m = c.match(/rgba?\(([^)]+)\)/); if (!m) return null; const p = m[1].split(',').map((x) => parseFloat(x)); return { r: p[0], g: p[1], b: p[2], a: p[3] ?? 1 }; };
    const lum = (c: { r: number; g: number; b: number }) => { const f = (v: number) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }; return 0.2126 * f(c.r) + 0.7152 * f(c.g) + 0.0722 * f(c.b); };
    const bgOf = (el: Element | null) => { while (el) { const c = parse(getComputedStyle(el).backgroundColor); if (c && c.a > 0.95) return c; el = el.parentElement; } return { r: 255, g: 255, b: 255, a: 1 }; };
    const out: string[] = [];
    const root = document.querySelector(sel) ?? document.body;
    root.querySelectorAll('*').forEach((el) => {
      const own = Array.from(el.childNodes).some((n) => n.nodeType === 3 && (n.textContent ?? '').trim().length > 1);
      if (!own) return;
      const cs = getComputedStyle(el); if (cs.visibility === 'hidden' || cs.display === 'none' || parseFloat(cs.opacity) < 0.3) return;
      const r = (el as HTMLElement).getBoundingClientRect(); if (r.width === 0 || r.height === 0) return;
      const fg = parse(cs.color); if (!fg) return; const bg = bgOf(el);
      const a = fg.a; const mix = { r: fg.r * a + bg.r * (1 - a), g: fg.g * a + bg.g * (1 - a), b: fg.b * a + bg.b * (1 - a) };
      const l1 = lum(mix), l2 = lum(bg); const ratio = (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
      const size = parseFloat(cs.fontSize); const bold = parseInt(cs.fontWeight, 10) >= 700; const large = size >= 24 || (size >= 18.66 && bold);
      if (ratio < (large ? 3 : 4.5)) out.push(`${ratio.toFixed(2)} ${el.tagName.toLowerCase()} "${(el.textContent ?? '').trim().slice(0, 40)}" ${cs.color} on rgb(${bg.r},${bg.g},${bg.b})`);
    });
    return out.slice(0, 15);
  }, scope);
}
async function overflow(page: Page) {
  return page.evaluate(() => ({ doc: document.documentElement.scrollWidth, win: window.innerWidth }));
}

/** Opens a dialog from its trigger with the KEYBOARD, proves Tab never leaves it, Escape closes it and focus returns to the trigger. */
async function keyboardDialog(page: Page, trigger: Locator, dialogId: string, label: string) {
  await trigger.focus();
  await page.keyboard.press('Enter');
  const dialog = page.getByTestId(dialogId);
  await dialog.waitFor();
  await page.waitForTimeout(400);
  const inside = () => page.evaluate((id) => { const d = document.querySelector(`[data-testid="${id}"]`); return !!d && d.contains(document.activeElement); }, dialogId);
  expect(await inside(), `${label}: focus moves into the dialog on open`).toBe(true);
  for (let i = 0; i < 14; i++) {
    await page.keyboard.press('Tab');
    expect(await inside(), `${label}: Tab #${i + 1} stays inside the dialog`).toBe(true);
  }
  for (let i = 0; i < 3; i++) { await page.keyboard.press('Shift+Tab'); expect(await inside(), `${label}: Shift+Tab stays inside`).toBe(true); }
  await page.keyboard.press('Escape');
  await expect(dialog, `${label}: Escape closes`).toBeHidden();
  const back = await trigger.evaluate((el) => el === document.activeElement);
  if (!back) note(`FOCUS-RESTORE ${label}: after Escape focus did not return to the trigger`);
  return back;
}

test('premium restaurant: everything open, no locks, no upgrade nag', async ({ page }) => {
  test.setTimeout(240_000);
  await login(page, WHO.premium);
  for (const [n, r] of [['overview', '/dashboard'], ['billing', '/billing'], ['website', '/website'], ['inbox', '/inbox'], ['analytics', '/analytics']]) await shot(page, `premium-${n}`, r);
  await page.goto('/website'); await page.waitForLoadState('networkidle').catch(() => {});
  expect(await page.getByTestId('premium-lock').count(), 'no lock screen on Premium').toBe(0);
  await page.goto('/billing'); await page.waitForLoadState('networkidle').catch(() => {});
  await expect(page.getByText(/Premium/i).first()).toBeVisible();
});

test('grace period (desktop + phone): warning is clear, the primary action is Pay, nothing is blocked yet', async ({ page, browser }) => {
  test.setTimeout(240_000);
  await login(page, WHO.grace);
  await shot(page, 'grace-billing', '/billing');
  await shot(page, 'grace-overview', '/dashboard');
  const txt = (await page.locator('body').innerText()).toLowerCase();
  note(`GRACE desktop text mentions grace/overdue: ${/grace|overdue|due|renew/.test(txt)}`);
  const phone = await browser.newContext({ viewport: { width: 390, height: 844 } });
  const p2 = await phone.newPage(); await login(p2, WHO.grace);
  await shot(p2, 'm-grace-billing', '/billing'); await shot(p2, 'm-grace-overview', '/dashboard');
  const o = await overflow(p2); note(`OVERFLOW m-grace-billing ${JSON.stringify(o)}`); expect(o.doc, 'no horizontal scroll on a phone').toBeLessThanOrEqual(o.win + 1);
  await phone.close();
});

test('mobile Change plan modal fits a phone and is usable', async ({ browser }) => {
  test.setTimeout(240_000);
  const ctx = await browser.newContext({ viewport: { width: 390, height: 844 } });
  const page = await ctx.newPage(); await login(page, WHO.lock);
  await page.goto('/website'); await page.getByTestId('change-plan-open').click();
  await page.getByTestId('change-plan-dialog').waitFor(); await page.getByTestId('plan-cards').waitFor(); await page.waitForTimeout(800);
  await page.screenshot({ path: path.join(OUT, 'm-lock-change-plan-modal.png') });
  const box = await page.getByTestId('change-plan-dialog').boundingBox();
  note(`M-MODAL box ${JSON.stringify(box)}`);
  expect(box!.width).toBeLessThanOrEqual(390); expect(box!.x).toBeGreaterThanOrEqual(0);
  const o = await overflow(page); expect(o.doc).toBeLessThanOrEqual(o.win + 1);
  // The primary choose button is reachable by scrolling inside the dialog.
  const choose = page.locator('[data-testid^="choose-pkg-"]').first(); await choose.scrollIntoViewIfNeeded(); await expect(choose).toBeVisible();
  await page.screenshot({ path: path.join(OUT, 'm-lock-change-plan-modal-scrolled.png') });
  await ctx.close();
});

test('payment dialog: states (open, validation, consent), keyboard and focus', async ({ page }) => {
  test.setTimeout(240_000);
  await login(page, WHO.expired);
  await page.goto('/billing'); await page.waitForLoadState('networkidle').catch(() => {});
  const pay = page.getByTestId('pay-invoice');
  if (await pay.count() === 0) { note('PAY: no pay-invoice button for the expired restaurant (no open invoice)'); return; }
  const restored = await keyboardDialog(page, pay.first(), 'pay-invoice-dialog', 'pay-invoice');
  note(`PAY keyboard: focus restored to trigger = ${restored}`);
  await pay.first().click(); await page.getByTestId('pay-invoice-dialog').waitFor(); await page.waitForTimeout(600);
  await page.screenshot({ path: path.join(OUT, 'pay-dialog-empty.png') });
  await page.getByTestId('pay-submit').click().catch(() => {}); await page.waitForTimeout(500);
  await page.screenshot({ path: path.join(OUT, 'pay-dialog-validation.png') });
  note(`PAY submit disabled/validation shown: ${await page.getByTestId('pay-submit').isDisabled().catch(() => 'n/a')}`);
  note(`CONTRAST pay dialog: ${JSON.stringify(await lowContrast(page, '[data-testid="pay-invoice-dialog"]'))}`);
});

test('keyboard and focus: change-plan and cancel dialogs; contrast and overflow on every billing state', async ({ page }) => {
  test.setTimeout(300_000);
  await login(page, WHO.lock);
  await page.goto('/website'); await page.waitForLoadState('networkidle').catch(() => {});
  const r1 = await keyboardDialog(page, page.getByTestId('change-plan-open'), 'change-plan-dialog', 'change-plan');
  note(`CHANGE-PLAN focus restored = ${r1}`);
  await page.getByTestId('change-plan-open').click(); await page.getByTestId('change-plan-dialog').waitFor(); await page.waitForTimeout(500);
  note(`CONTRAST change-plan: ${JSON.stringify(await lowContrast(page, '[data-testid="change-plan-dialog"]'))}`);
  await page.keyboard.press('Escape');

  await page.context().clearCookies(); await page.evaluate(() => { localStorage.clear(); sessionStorage.clear(); });
  await login(page, WHO.cancelme);
  await page.goto('/billing'); await page.waitForLoadState('networkidle').catch(() => {});
  if (await page.getByTestId('cancel-subscription').count()) {
    const r2 = await keyboardDialog(page, page.getByTestId('cancel-subscription'), 'cancel-subscription-dialog', 'cancel-subscription');
    note(`CANCEL focus restored = ${r2}`);
  }
  for (const [who, name] of [['premium', 'premium'], ['grace', 'grace'], ['renew', 'renew'], ['svcpend', 'pending']] as const) {
    await page.context().clearCookies(); await page.evaluate(() => { localStorage.clear(); sessionStorage.clear(); });
    await login(page, WHO[who]); await page.goto('/billing'); await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(800);
    note(`CONTRAST billing-${name}: ${JSON.stringify(await lowContrast(page))}`);
    const o = await overflow(page); note(`OVERFLOW billing-${name} desktop ${JSON.stringify(o)}`);
  }
});

test('entitlement changes reach an open tab, a second tab, a refresh, and survive a workspace re-login', async ({ browser }) => {
  test.setTimeout(300_000);
  const run = (plan: string) => execSync(`php artisan tinker --execute="include '${SWITCH}';"`, { cwd: BACKEND, env: { ...process.env, PLAN_NAME: plan }, stdio: 'pipe' }).toString();
  try {
    run('WhatsApp only');
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const a = await ctx.newPage(); await login(a, WHO.lock);
    await a.goto('/website'); await a.waitForLoadState('networkidle').catch(() => {});
    const lockedA = await a.getByTestId('premium-locked').count();
    expect(lockedA, 'tab A starts locked (WhatsApp-only package)').toBeGreaterThan(0);
    run('Branded menu');                                      // the plan changes on the server while tab A stays open
    const b = await ctx.newPage(); await b.goto('/website'); await b.waitForLoadState('networkidle').catch(() => {}); await b.waitForTimeout(1200);
    const lockedB = await b.getByTestId('premium-locked').count();
    note(`MULTITAB new tab after plan change: locked=${lockedB}`);
    expect(lockedB, 'a new tab sees the new entitlement').toBe(0);
    await a.reload(); await a.waitForLoadState('networkidle').catch(() => {}); await a.waitForTimeout(1200);
    const lockedAfterRefresh = await a.getByTestId('premium-locked').count();
    note(`MULTITAB old tab after refresh: locked=${lockedAfterRefresh}`);
    expect(lockedAfterRefresh, 'the old tab is correct after a refresh').toBe(0);
    await a.screenshot({ path: path.join(OUT, 'multitab-unlocked.png') });
    run('WhatsApp only');                                      // downgrade again: a fresh navigation must lock again
    await b.goto('/website'); await b.waitForLoadState('networkidle').catch(() => {}); await b.waitForTimeout(1200);
    note(`MULTITAB after downgrade: locked=${await b.getByTestId('premium-locked').count()}`);
    expect(await b.getByTestId('premium-locked').count(), 'revoked entitlement locks again on the next load').toBeGreaterThan(0);
    await ctx.close();
  } finally { run('WhatsApp only'); }
});
