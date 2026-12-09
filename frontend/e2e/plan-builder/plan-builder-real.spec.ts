import { test, expect, type Page, type APIRequestContext } from '@playwright/test';
import path from 'node:path';
import fs from 'node:fs';

/**
 * REAL BACKEND. No route interception: the dev server proxies /api to a locally served Laravel app backed by a disposable database that
 * holds a locally seeded SuperAdmin (php artisan dev:seed-superadmin, refused outside APP_ENV=local|testing) with
 * COMMERCIAL_MONTHLY_PLAN_PUBLICATION_ENABLED=true. Every step below is executed against that backend and its outcome is recorded in
 * docs/billing/phase3-screenshots/plan-builder-real-journey.json.
 *
 * Run:  E2E_EMAIL=... E2E_PASSWORD=... npx playwright test e2e/plan-builder/plan-builder-real.spec.ts   (dashboard on :5173, Laravel on :8000)
 * Set PW_CHROMIUM to a Chromium/Chrome executable if the bundled one is not installed.
 */
const OUT = path.resolve(process.cwd(), '../docs/billing/phase3-screenshots');
const EMAIL = process.env.E2E_EMAIL ?? '';
const PASSWORD = process.env.E2E_PASSWORD ?? '';
test.skip(!EMAIL || !PASSWORD, 'E2E_EMAIL and E2E_PASSWORD (a locally seeded SuperAdmin) are required');
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
fs.mkdirSync(OUT, { recursive: true });

interface StepResult { step: string; result: 'pass' | 'fail'; detail: string }
const results: StepResult[] = [];
const record = (step: string, detail: string, result: 'pass' | 'fail' = 'pass') => { results.push({ step, result, detail }); };
const shot = (page: Page, name: string, fullPage = false) => page.screenshot({ path: path.join(OUT, `plan-builder-real-${name}.png`), fullPage });

const PLAN_SLUG = 'e2e-growth';
const PLAN_NAME = 'E2E Growth';
let page: Page;

async function api(request: APIRequestContext, method: 'get' | 'put' | 'post', url: string, data?: unknown) {
  const res = await request[method](`/api/v1/superadmin/commercial-billing${url}`, { data });
  return { status: res.status(), body: await res.json().catch(() => ({})) };
}

async function confirmWithReason(reason: string) {
  await page.getByTestId('reason-input').fill(reason);
  await page.getByTestId('reason-confirm').click();
}

const row = () => page.locator('[data-testid="plan-row"]').filter({ hasText: PLAN_SLUG });

test.describe.serial('Plan Builder journey against the real backend', () => {
  test.beforeAll(async ({ browser }) => {
    page = await (await browser.newContext({ viewport: { width: 1440, height: 1500 } })).newPage();
  });
  test.afterAll(async () => {
    fs.writeFileSync(path.join(OUT, 'plan-builder-real-journey.json'), JSON.stringify({ backend: 'real Laravel + disposable SQLite, no interception', steps: results }, null, 2));
    await page.context().close();
  });

  test('1 sign in as the seeded SuperAdmin and open Plans', async () => {
    await page.goto('/login');
    await page.getByLabel('Email').fill(EMAIL);
    await page.getByLabel('Password', { exact: false }).first().fill(PASSWORD);
    await page.getByRole('button', { name: /sign in|log in/i }).click();
    await page.waitForURL(/\/admin/);
    await page.goto('/admin/finance?section=plans');
    await expect(page.getByTestId('plan-builder')).toBeVisible();
    await expect(page.getByTestId('publication-off')).toHaveCount(0);
    record('sign in + open Plans', 'Signed in through the login form; Plan Builder loaded; publication is enabled so there is no "publishing is off" notice.');
  });

  test('2 validation errors on create (empty form, bad slug, bad price)', async () => {
    await page.getByTestId('new-plan').click();
    await expect(page.getByTestId('plan-editor')).toBeVisible();
    await page.getByTestId('editor-save').click();
    await expect(page.locator('#plan-name-error')).toBeVisible();
    await expect(page.locator('#plan-price-error')).toBeVisible();
    await expect(page.locator('#plan-slug-error')).toBeVisible();
    await expect(page.locator('#plan-internal-name-error')).toBeVisible();
    // focus moved to the first invalid field
    await expect(page.locator('#plan-internal-name')).toBeFocused();
    await shot(page, 'validation-error');
    await page.getByLabel('Slug').fill('Bad Slug!');
    await page.getByTestId('field-price').fill('12.345');
    await page.getByTestId('editor-save').click();
    await expect(page.locator('#plan-slug-error')).toContainText('lowercase');
    await expect(page.locator('#plan-price-error')).toBeVisible();
    record('validation errors (create)', 'Empty form shows four field errors tied to their inputs and focus moves to the first; "Bad Slug!" and a 3-decimal price are rejected before any request.');
  });

  test('3 unavailable-feature reasons come from the catalog', async () => {
    const blocked = page.getByTestId('feature-group-blocked');
    await expect(blocked).toBeVisible();
    for (const key of ['baileys_gateway', 'broadcast', 'voice_ordering']) {
      await expect(page.getByTestId(`feature-reason-${key}`)).toBeVisible();
      await expect(page.getByTestId(`feature-switch-${key}`)).toBeDisabled();
    }
    await expect(page.getByTestId('feature-reason-baileys_gateway')).toContainText('Opt-in');
    await expect(page.getByTestId('feature-reason-broadcast')).toContainText('not been built');
    await expect(page.getByTestId('feature-reason-voice_ordering')).toContainText('Not offered');
    await blocked.scrollIntoViewIfNeeded();
    await blocked.screenshot({ path: path.join(OUT, 'plan-builder-real-unavailable-reasons.png') });
    record('unavailable-feature reasons', 'Opt-in, not built and not-offered features are disabled with the catalog reason in text; voice ordering is not described as a working feature.');
  });

  test('4 create plan with features and a limit; the preview matches', async () => {
    await page.getByLabel('Internal name').fill('E2E growth plan');
    await page.getByLabel('Slug').fill(PLAN_SLUG);
    await page.getByTestId('field-name').fill(PLAN_NAME);
    await page.getByTestId('field-description').fill('Created by the real-backend journey.');
    await page.getByTestId('field-price').fill('5000');
    // turning order_placement on also turns on the assistant it needs
    await page.getByTestId('feature-switch-order_placement').click();
    await expect(page.getByTestId('feature-switch-ai_bot')).toBeChecked();
    await page.getByTestId('feature-switch-web_ordering').click();
    await page.getByTestId('limit-ai_daily_runs').fill('500');
    const preview = page.getByTestId('plan-preview');
    await expect(preview.getByTestId('preview-name')).toHaveText(PLAN_NAME);
    await expect(preview.getByTestId('preview-price')).toContainText('Rs. 5,000');
    await expect(preview.getByTestId('preview-features')).toContainText('WhatsApp AI assistant');
    await expect(preview.getByTestId('preview-features')).not.toContainText(/voice/i);
    await expect(preview.getByTestId('preview-limits')).toContainText('500');
    await page.getByTestId('plan-editor').evaluate((el) => { el.scrollTop = 0; });
    await shot(page, 'preview');
    await shot(page, 'create');
    await page.getByTestId('editor-save').click();
    await expect(page.getByTestId('plan-editor')).toBeHidden();
    await expect(row()).toBeVisible();
    await expect(row().getByTestId('badge-status')).toHaveText('Draft');
    record('create plan', 'Plan e2e-growth created with a draft; order_placement auto-enabled ai_bot; limit 500; preview shows name, Rs. 5,000, features, limit and no voice ordering.');
    record('preview pricing card', 'Preview rendered from the form and the catalog labels while editing (screenshots: preview, create).');
  });

  test('5 edit the draft (price and description) with a recorded reason', async () => {
    await row().getByRole('button', { name: 'Edit draft' }).click();
    await page.getByTestId('field-price').fill('5500');
    await page.getByTestId('field-description').fill('Edited draft description.');
    await page.getByTestId('editor-save').click();
    // a reason is required for an edit: first attempt is refused locally
    await expect(page.locator('#plan-change-reason-error')).toBeVisible();
    await page.getByTestId('field-change-reason').fill('Adjust launch price');
    await page.getByTestId('editor-save').click();
    await expect(page.getByTestId('plan-editor')).toBeHidden();
    await expect(row().getByTestId('plan-draft-price')).toContainText('Rs. 5,500');
    record('edit draft', 'Draft price changed to Rs. 5,500; saving without a reason was refused with a field error; saved with a reason; list shows the draft price.');
  });

  test('6 dependency error: client-side guard and the server codes', async () => {
    // Server-side codes, called as the signed-in SuperAdmin (the editor itself prevents these states).
    const list = await api(page.request, 'get', '/subscription-plans');
    const plan = list.body.data.find((p: { slug: string }) => p.slug === PLAN_SLUG);
    const base = { name: PLAN_NAME, description: 'x', price_minor: 550000, limits: {}, change_reason: 'e2e dependency probe' };
    const dep = await api(page.request, 'put', `/subscription-plans/${plan.id}/draft`, { ...base, features: ['knowledge_faqs'] });
    expect(dep.status).toBe(200);   // drafts accept registry keys; dependencies are checked at publish
    // The editor sees the broken draft and refuses to publish it, saying why.
    await page.reload();
    await row().getByRole('button', { name: 'Publish…' }).click();
    await expect(page.getByTestId('dialog-blocked')).toContainText('needs');
    await expect(page.getByTestId('reason-confirm')).toBeDisabled();
    await shot(page, 'dependency-error');
    await page.keyboard.press('Escape');
    const publish = await api(page.request, 'post', `/subscription-plans/${plan.id}/publish`, { version_id: dep.body.data.draft_version.id, reason: 'probe' });
    expect(publish.status).toBe(422);
    expect(publish.body.error.code).toBe('PLAN_FEATURE_DEPENDENCY_MISSING');
    expect(publish.body.error.details.missing[0]).toMatchObject({ feature: 'knowledge_faqs', requires: ['ai_bot'] });
    const notSelectable = await api(page.request, 'put', `/subscription-plans/${plan.id}/draft`, { ...base, features: ['baileys_gateway'] });
    const publish2 = await api(page.request, 'post', `/subscription-plans/${plan.id}/publish`, { version_id: notSelectable.body.data.draft_version.id, reason: 'probe' });
    expect(publish2.body.error.code).toBe('PLAN_FEATURE_NOT_SELECTABLE');
    // Show the server's error inside the real dialog (client guard has no rule for non-selectable features).
    await page.reload();
    await row().getByRole('button', { name: 'Publish…' }).click();
    await confirmWithReason('Trying to publish an opt-in feature');
    await expect(page.getByTestId('dialog-error')).toContainText('cannot be part of a plan');
    await shot(page, 'server-error');
    await page.keyboard.press('Escape');
    // restore a valid draft for the rest of the journey
    const fixed = await api(page.request, 'put', `/subscription-plans/${plan.id}/draft`, { ...base, features: ['ai_bot', 'order_placement', 'web_ordering'], limits: { ai_daily_runs: 500 }, change_reason: 'restore valid draft' });
    expect(fixed.status).toBe(200);
    record('dependency + feature errors', `Server: PLAN_FEATURE_DEPENDENCY_MISSING (knowledge_faqs requires ai_bot) = HTTP ${publish.status}; PLAN_FEATURE_NOT_SELECTABLE for an opt-in feature = HTTP ${publish2.status}. UI: publish dialog blocks with a "needs" message and a disabled confirm; the server error is rendered in the dialog.`);
  });

  test('7 publish v1', async () => {
    await page.reload();
    await row().getByRole('button', { name: 'Publish…' }).click();
    await expect(page.getByTestId('publish-dialog')).toBeVisible();
    await shot(page, 'publish');
    await confirmWithReason('Initial launch');
    await expect(row().getByTestId('badge-status')).toHaveText('Published');
    await expect(row().getByTestId('plan-price')).toContainText('v1');
    const pub = await (await page.request.get('/api/v1/public/subscription-plans')).json();
    const item = pub.data.plans.find((p: { slug: string }) => p.slug === PLAN_SLUG);
    expect(item).toBeTruthy();
    expect(item.price.amount_minor).toBe(550000);
    const keys = item.features.map((f: { key: string }) => f.key);
    expect(keys).toContain('ai_bot');
    for (const k of ['voice_ordering', 'broadcast', 'baileys_gateway']) expect(keys).not.toContain(k);
    record('publish', 'Version 1 published; row shows Published v1; the public API lists the plan at 550000 minor units with no voice/broadcast/opt-in features.');
  });

  test('8 new version v2 from the published plan, publish, version history', async () => {
    await row().getByRole('button', { name: 'New draft' }).click();
    await page.getByTestId('field-price').fill('6000');
    await page.getByTestId('feature-switch-analytics').click();
    await page.getByTestId('field-change-reason').fill('Add analytics, raise price');
    await page.getByTestId('editor-save').click();
    await expect(page.getByTestId('plan-editor')).toBeHidden();
    await expect(row().getByTestId('badge-draft-ahead')).toBeVisible();
    await row().getByRole('button', { name: 'Publish…' }).click();
    await expect(page.getByTestId('publish-summary')).toContainText('Price');
    await confirmWithReason('Analytics release');
    await expect(row().getByTestId('plan-price')).toContainText('v2');
    await row().getByRole('button', { name: 'History' }).click();
    const history = page.getByTestId('plan-history');
    await expect(history.getByTestId('history-item')).toHaveCount(2);
    await expect(history.locator('[data-version="2"]')).toContainText('Published');
    await expect(history.locator('[data-version="1"]')).toContainText('Superseded');
    await expect(history.locator('[data-version="2"]')).toContainText('Changes since version 1');
    await shot(page, 'version-history');
    await page.keyboard.press('Escape');
    record('new version v2', 'New draft from the published plan, v2 published; history lists v2 Published and v1 Superseded with the diff (price, analytics).');
  });

  test('9 recommend the plan', async () => {
    await row().getByRole('button', { name: 'Presentation…' }).click();
    await page.getByLabel('Show as recommended').check();
    await confirmWithReason('Best value plan');
    await expect(row().getByTestId('badge-recommended')).toBeVisible();
    const pub = await (await page.request.get('/api/v1/public/subscription-plans')).json();
    expect(pub.data.plans.find((p: { slug: string }) => p.slug === PLAN_SLUG).is_recommended).toBe(true);
    record('recommend', 'Recommended flag set through the presentation dialog with a reason; the public API shows is_recommended=true.');
  });

  test('10 archive, see it under Archived, restore', async () => {
    await row().getByRole('button', { name: 'Archive…' }).click();
    await confirmWithReason('Retire for the test');
    await expect(row().getByTestId('badge-status')).toHaveText('Archived');
    await expect(row().getByTestId('badge-recommended')).toHaveCount(0);
    const pubAfter = await (await page.request.get('/api/v1/public/subscription-plans')).json();
    expect(pubAfter.data.plans.some((p: { slug: string }) => p.slug === PLAN_SLUG)).toBe(false);
    await page.getByRole('button', { name: 'Archived', exact: true }).click();
    await expect(row()).toBeVisible();
    await shot(page, 'archived');
    await row().getByRole('button', { name: 'Restore…' }).click();
    await confirmWithReason('Back in sale');
    await page.getByRole('button', { name: 'All', exact: true }).click();
    await expect(row().getByTestId('badge-status')).toHaveText('Published');
    record('archive + restore', 'Archive cleared the recommended flag and removed the plan from the public API; it showed under Archived; Restore brought it back as Published.');
  });

  test('11 a never-published plan can be deleted; a published one cannot', async () => {
    await page.getByTestId('new-plan').click();
    await page.getByLabel('Internal name').fill('E2E throwaway');
    await page.getByLabel('Slug').fill('e2e-throwaway');
    await page.getByTestId('field-name').fill('Throwaway');
    await page.getByTestId('field-price').fill('100');
    await page.getByTestId('editor-save').click();
    const throwaway = page.locator('[data-testid="plan-row"]').filter({ hasText: 'e2e-throwaway' });
    await expect(throwaway).toBeVisible();
    await expect(row().getByRole('button', { name: 'Delete' })).toHaveCount(0);
    await throwaway.getByRole('button', { name: 'Delete' }).click();
    await page.getByTestId('reason-confirm').click();
    await expect(throwaway).toHaveCount(0);
    record('delete', 'A never-published plan was deleted; the published plan offers no Delete button.');
  });
});
