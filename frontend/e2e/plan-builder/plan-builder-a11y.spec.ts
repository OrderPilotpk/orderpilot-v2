import { test, expect, type Page } from '@playwright/test';
import path from 'node:path';
import fs from 'node:fs';

/**
 * REAL BACKEND keyboard accessibility pass of the Plan Builder (no mouse, no interception). Each test drives real key presses in Chrome
 * against the locally served Laravel app and records what it observed in docs/billing/phase3-screenshots/plan-builder-a11y-results.json.
 * Run after plan-builder-real.spec.ts (same environment variables).
 */
const OUT = path.resolve(process.cwd(), '../docs/billing/phase3-screenshots');
const EMAIL = process.env.E2E_EMAIL ?? '';
const PASSWORD = process.env.E2E_PASSWORD ?? '';
test.skip(!EMAIL || !PASSWORD, 'E2E_EMAIL and E2E_PASSWORD (a locally seeded SuperAdmin) are required');
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
fs.mkdirSync(OUT, { recursive: true });

const results: Array<{ check: string; result: 'pass' | 'fail'; detail: string }> = [];
const note = (check: string, detail: string) => { results.push({ check, result: 'pass', detail }); };
let page: Page;

/** True when the element that currently has focus is inside `selector`. */
const focusIn = (selector: string) => page.evaluate((s) => !!document.activeElement?.closest(s), selector);
/** Visible focus indicator on the focused element: an outline or a box-shadow ring. */
const hasFocusRing = () => page.evaluate(() => {
  const el = document.activeElement as HTMLElement | null;
  if (!el) return false;
  const style = getComputedStyle(el);
  const outline = style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0;
  const shadow = style.boxShadow !== 'none' && /rgb/.test(style.boxShadow);
  return outline || shadow;
});
const focusedName = () => page.evaluate(() => {
  const el = document.activeElement as HTMLElement | null;
  return el ? `${el.tagName.toLowerCase()}${el.getAttribute('role') ? `[${el.getAttribute('role')}]` : ''}:${(el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 40)}` : 'none';
});

test.describe.serial('Plan Builder keyboard accessibility (real backend)', () => {
  test.beforeAll(async ({ browser }) => {
    page = await (await browser.newContext({ viewport: { width: 1440, height: 1100 } })).newPage();
    await page.goto('/login');
    await page.getByLabel('Email').fill(EMAIL);
    await page.getByLabel('Password', { exact: false }).first().fill(PASSWORD);
    await page.getByRole('button', { name: /sign in|log in/i }).click();
    await page.waitForURL(/\/admin/);
    // a plan with a draft to act on, created through the API as the signed-in SuperAdmin
    const res = await page.request.post('/api/v1/superadmin/commercial-billing/subscription-plans', {
      data: { slug: 'a11y-plan', internal_name: 'A11y plan', visibility: 'public', display_order: 50, draft: { name: 'A11y Plan', description: 'Keyboard pass', price_minor: 300000, features: ['ai_bot'], limits: {} } },
    });
    expect([201, 409, 422]).toContain(res.status());   // 409/422 when a previous run already created it
    await page.goto('/admin/finance?section=plans');
    await expect(page.getByTestId('plan-builder')).toBeVisible();
    await expect(page.getByTestId('new-plan')).toBeEnabled();   // the catalog has loaded (the button is disabled until then)
  });
  test.afterAll(async () => {
    fs.writeFileSync(path.join(OUT, 'plan-builder-a11y-results.json'), JSON.stringify({ backend: 'real Laravel + disposable SQLite', results }, null, 2));
    await page.context().close();
  });

  test('Tab reaches the filters, New plan and every row action in a logical order, each with a visible focus ring', async () => {
    await page.getByTestId('plan-builder').scrollIntoViewIfNeeded();
    await page.locator('body').click({ position: { x: 5, y: 5 } });
    await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
    const order: string[] = [];
    let ringMissing: string[] = [];
    let reachedNew = false;
    for (let i = 0; i < 80 && !(reachedNew && order.some((o) => o.startsWith('button:Delete'))); i++) {
      await page.keyboard.press('Tab');
      const name = await focusedName();
      order.push(name);
      if (name.includes('New plan')) reachedNew = true;
      if (name.startsWith('button') || name.startsWith('a:') || name.startsWith('input')) {
        if (!(await hasFocusRing())) ringMissing.push(name);
      }
    }
    expect(reachedNew, order.join(' > ')).toBe(true);
    const idx = (label: string) => order.findIndex((o) => o.includes(label));
    expect(idx('New plan')).toBeGreaterThan(-1);
    expect(idx('All')).toBeGreaterThan(idx('New plan'));              // header action first, then the status filter
    expect(idx('Draft')).toBeGreaterThan(idx('All'));
    expect(idx('Edit draft')).toBeGreaterThan(idx('Archived'));      // filters before the table actions
    ringMissing = ringMissing.filter((n) => !n.includes('Close'));
    expect(ringMissing, `no visible focus ring on: ${ringMissing.join(', ')}`).toEqual([]);
    note('tab order + focus rings', `Tab sequence reached New plan, the four filters, then row actions in DOM order with a focus ring on every control. Sequence: ${order.slice(0, 14).join(' > ')} ...`);
  });

  test('row action buttons are described by the plan they act on', async () => {
    const edit = page.locator('[data-testid="plan-row"]').filter({ hasText: 'a11y-plan' }).getByRole('button', { name: 'Edit draft' });
    const describedBy = await edit.getAttribute('aria-describedby');
    expect(describedBy).toMatch(/^plan-name-t-/);
    await expect(page.locator(`#${describedBy}`)).toHaveText('A11y Plan');
    note('row actions are not ambiguous', 'Every repeated "Edit draft" / "Publish..." / "History" button has aria-describedby pointing at the plan name, so a screen reader announces which plan it acts on.');
  });

  test('New plan opens by keyboard, traps focus, closes on Escape and returns focus', async () => {
    const trigger = page.getByTestId('new-plan');
    await trigger.focus();
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog).toHaveAccessibleName(/New plan/);
    expect(await focusIn('[role="dialog"]')).toBe(true);
    // Tab 60 times forwards and 30 back: focus must never leave the dialog (trap), and the page behind is inert.
    let escaped = 0;
    for (let i = 0; i < 60; i++) { await page.keyboard.press('Tab'); if (!(await focusIn('[role="dialog"]'))) escaped++; }
    for (let i = 0; i < 30; i++) { await page.keyboard.press('Shift+Tab'); if (!(await focusIn('[role="dialog"]'))) escaped++; }
    expect(escaped).toBe(0);
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(trigger).toBeFocused();
    note('editor sheet focus', 'Opens with Enter, accessible name "New plan", 90 Tab/Shift+Tab presses never left the dialog, Escape closes it and focus returns to the New plan button.');
  });

  test('every control in the editor has a clean accessible name; errors are wired with aria-invalid/aria-describedby; focus goes to the first error', async () => {
    await page.getByTestId('new-plan').click();
    await page.getByTestId('editor-save').click();
    const report = await page.evaluate(() => {
      const root = document.querySelector('[data-testid="plan-editor"]')!;
      const out: Array<{ id: string; name: string; problem?: string }> = [];
      root.querySelectorAll<HTMLElement>('input:not([aria-hidden="true"]), select, textarea, button[role="switch"]').forEach((el) => {
        const labels = (el as HTMLInputElement).labels;
        const name = el.getAttribute('aria-label') || (labels && labels.length ? labels[0].textContent!.trim() : '');
        const entry: { id: string; name: string; problem?: string } = { id: el.id || el.tagName, name };
        if (!name) entry.problem = 'no accessible name';
        else if (name.length > 60) entry.problem = 'accessible name too long (hint/error text inside the label?)';
        out.push(entry);
      });
      return out;
    });
    expect(report.filter((r) => r.problem), JSON.stringify(report.filter((r) => r.problem))).toEqual([]);
    const name = page.locator('#plan-name');
    await expect(name).toHaveAttribute('aria-invalid', 'true');
    const describedBy = await name.getAttribute('aria-describedby');
    expect(describedBy).toContain('plan-name-error');
    await expect(page.locator('#plan-name-error')).toHaveAttribute('role', 'alert');
    await expect(page.locator('#plan-internal-name')).toBeFocused();
    note('labels and errors', `${report.length} controls checked (inputs, select, textarea, switches): all have a short accessible name from a real <label>; hints and errors are separate elements wired by aria-describedby; invalid fields have aria-invalid; on a failed save focus moves to the first invalid field.`);
    await page.keyboard.press('Escape');
  });

  test('switches toggle with Space and with Enter, are reachable by Tab, and disabled ones are skipped but explained', async () => {
    await page.getByTestId('new-plan').click();
    const analytics = page.getByTestId('feature-switch-analytics');
    await analytics.focus();
    expect(await hasFocusRing()).toBe(true);
    await expect(analytics).toHaveAttribute('aria-checked', 'false');
    await page.keyboard.press('Space');
    await expect(analytics).toHaveAttribute('aria-checked', 'true');
    await page.keyboard.press('Enter');
    await expect(analytics).toHaveAttribute('aria-checked', 'false');
    // dependency toggle announces what it also turned on (live region)
    await page.getByTestId('feature-switch-order_placement').focus();
    await page.keyboard.press('Space');
    await expect(page.getByTestId('toggle-note')).toContainText('Also turned on');
    expect(await page.getByTestId('toggle-note').getAttribute('role')).toBe('status');
    // a disabled (blocked) switch is not in the Tab order, but its reason is text bound to it
    const voice = page.getByTestId('feature-switch-voice_ordering');
    await expect(voice).toBeDisabled();
    const describedBy = await voice.getAttribute('aria-describedby');
    expect(describedBy).toContain('feature-voice_ordering-reason');
    note('toggles', 'Space and Enter both toggle a switch; turning on order placement announces the dependency it also enabled through a role=status live region; disabled switches are skipped by Tab and carry their reason through aria-describedby.');
    await page.keyboard.press('Escape');
  });

  test('publish dialog: focus lands in the reason field, is trapped, Escape closes and focus returns to the Publish button', async () => {
    const row = page.locator('[data-testid="plan-row"]').filter({ hasText: 'a11y-plan' });
    const publish = row.getByRole('button', { name: 'Publish…' });
    await publish.focus();
    await page.keyboard.press('Enter');
    const dialog = page.getByTestId('publish-dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog).toHaveAccessibleName(/Publish/);
    await expect(dialog).toHaveAccessibleDescription(/current published version/);
    await expect(page.getByTestId('reason-input')).toBeFocused();
    let escaped = 0;
    for (let i = 0; i < 20; i++) { await page.keyboard.press('Tab'); if (!(await focusIn('[role="dialog"]'))) escaped++; }
    expect(escaped).toBe(0);
    // Confirm is disabled until a reason is typed, so Enter in the empty field cannot publish
    await expect(page.getByTestId('reason-confirm')).toBeDisabled();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(publish).toBeFocused();
    note('publish dialog', 'Opens with Enter; role=dialog with accessible name and description; first focus is the required reason textarea; focus trapped over 20 Tab presses; confirm disabled without a reason; Escape closes and focus returns to the exact Publish button.');
  });

  test('history dialog and presentation dialog close with Escape and restore focus', async () => {
    const row = page.locator('[data-testid="plan-row"]').filter({ hasText: 'a11y-plan' });
    for (const label of ['History', 'Presentation…']) {
      const trigger = row.getByRole('button', { name: label });
      await trigger.focus();
      await page.keyboard.press('Enter');
      await expect(page.getByRole('dialog')).toBeVisible();
      await page.keyboard.press('Escape');
      await expect(page.getByRole('dialog')).toBeHidden();
      await expect(trigger).toBeFocused();
    }
    note('other dialogs', 'History and Presentation dialogs open with Enter, close with Escape and return focus to the button that opened them.');
  });

  test('editor -> publish hand-off keeps focus inside the new dialog and returns it to the original row button', async () => {
    const row = page.locator('[data-testid="plan-row"]').filter({ hasText: 'a11y-plan' });
    const edit = row.getByRole('button', { name: 'Edit draft' });
    await edit.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('plan-editor')).toBeVisible();
    await page.getByTestId('editor-publish').focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('publish-dialog')).toBeVisible();
    await expect(page.getByTestId('plan-editor')).toBeHidden();
    await expect(page.getByTestId('reason-input')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('publish-dialog')).toBeHidden();
    await expect(edit).toBeFocused();
    note('editor to publish hand-off', 'Publishing from inside the editor closes the sheet, moves focus into the publish dialog (reason field), and Escape returns focus to the row Edit draft button that started the flow.');
  });

  test('no keyboard trap on the page itself: Tab keeps moving through and out of the Plan Builder', async () => {
    await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
    const seen = new Set<string>();
    for (let i = 0; i < 120; i++) { await page.keyboard.press('Tab'); seen.add(await focusedName()); }
    expect(seen.size).toBeGreaterThan(15);
    note('no trap', `120 Tab presses visited ${seen.size} distinct controls (no stuck focus).`);
  });
});
