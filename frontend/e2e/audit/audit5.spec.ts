import { test, expect, type Page, type APIRequestContext } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { execSync } from 'node:child_process';

/**
 * Local only (disposable sqlite, APP_ENV=local): pricing links, an authenticated customer following one, and the fresh-consent card on the
 * pending-approval (sign-in) screen. Needs backend :8000, dashboard :5173, marketing site MARKETING_URL (default :3100), and a local superadmin
 * (AUDIT_ADMIN_EMAIL / AUDIT_ADMIN_PASSWORD). Screenshots go to docs/billing/audit-screenshots/ui3-*.png.
 */
const MARKETING = process.env.MARKETING_URL ?? 'http://localhost:3100';
const APP = process.env.AUDIT_APP_URL ?? 'http://localhost:5173';
const API = process.env.AUDIT_API_BASE ?? 'http://127.0.0.1:8000/api/v1';
const ADMIN = process.env.AUDIT_ADMIN_EMAIL ?? 'ui3-admin@example.test';
const ADMIN_PW = process.env.AUDIT_ADMIN_PASSWORD ?? '';
if (!ADMIN_PW) throw new Error('Set AUDIT_ADMIN_PASSWORD (a local superadmin).');
const OWNER_PW = 'Ui3-Owner-Pass-1!';
const OUT = path.resolve(process.cwd(), '../docs/billing/audit-screenshots');
const BACKEND = path.resolve(process.cwd(), '../backend');
const RUN = Date.now().toString(36);
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {}, viewport: { width: 1440, height: 900 } });
fs.mkdirSync(OUT, { recursive: true });

const tinker = (code: string) => execSync(`php artisan tinker --execute="${code.replace(/"/g, '\\"')}"`, { cwd: BACKEND, encoding: 'utf8' }).trim().split('\n').pop()!;

async function adminToken(request: APIRequestContext): Promise<string> {
  const r = await request.post(`${API}/auth/login`, { data: { email: ADMIN, password: ADMIN_PW } });
  expect(r.ok(), 'superadmin login').toBe(true);
  return (await r.json()).data.token;
}

async function signup(request: APIRequestContext, name: string, choice: 'payg' | { slug: string }) {
  const cfg = (await (await request.get(`${API}/public/onboarding-config`)).json()).data;
  const offer = (await (await request.get(`${API}/public/subscription-plans`)).json()).data;
  const base = { name: `Owner ${name}`, email: `${name.toLowerCase().replace(/\s+/g, '')}@example.test`, password: OWNER_PW, business_name: name, business_type: 'restaurant', address: 'Plot 22, Saddar, Hyderabad', phone: `+9230011${Math.floor(10000 + Math.random() * 89999)}` };
  const choiceFields = choice === 'payg'
    ? { commercial_model: 'payg', payg_terms_version: offer.payg.terms_version, pricing_consent: true, pricing_terms_version: cfg.pricing_terms_version }
    : (() => { const p = offer.plans.find((x: any) => x.slug === choice.slug); return { plan_slug: p.slug, plan_version: p.version, price_minor: p.price.amount_minor, currency: p.price.currency, pricing_consent: true, pricing_terms_version: cfg.pricing_terms_version }; })();
  const r = await request.post(`${API}/auth/signup`, { data: { ...base, ...choiceFields } });
  expect(r.status(), await r.text()).toBe(201);
  return { email: base.email, id: tinker(`echo App\\Models\\Business::where('name','${name}')->value('id');`) };
}

const counts = () => JSON.parse(tinker(`echo json_encode([App\\Models\\Business::count(), App\\Models\\BusinessSubscription::count(), App\\Models\\BusinessMember::count(), App\\Models\\User::count()]);`)) as number[];

async function login(page: Page, email: string, pw: string) {
  await page.goto(`${APP}/login`);
  await page.locator('input[type="email"]').first().fill(email);
  await page.locator('input[type="password"]').first().fill(pw);
  await page.getByRole('button', { name: /log in/i }).first().click();
}

test('1. marketing /pricing lists the monthly plans and the PAYG card from the API and each click-through lands on sign-up preselected, consent unticked', async ({ page, request }) => {
  const offer = (await (await request.get(`${API}/public/subscription-plans`)).json()).data;
  await page.goto(`${MARKETING}/pricing`);
  await page.getByTestId('published-plans').waitFor();
  for (const plan of offer.plans) {
    await expect(page.getByTestId(`plan-${plan.slug}`)).toBeVisible();
    expect(Number((await page.getByTestId(`price-${plan.slug}`).innerText()).replace(/[^0-9]/g, '')) * 100).toBe(plan.price.amount_minor);
  }
  await expect(page.getByTestId('plan-payg')).toBeVisible();
  expect((await page.getByTestId('payg-commission').innerText()).replace('%', '').trim()).toBe(String(offer.payg.commission_percent));
  await expect(page.getByTestId('published-plans').locator('article')).toHaveCount(offer.plans.length + 1);
  await page.screenshot({ path: path.join(OUT, 'ui3-marketing-pricing-desktop.png'), fullPage: true });

  await page.getByTestId('choose-payg').click();
  await page.waitForURL(/\/signup\?model=payg/);
  await page.getByTestId('plan-option-payg').waitFor();
  expect(await page.locator('input[type="radio"]:checked').evaluateAll((els) => els.map((e) => (e as HTMLInputElement).id))).toEqual(['plan-payg']);
  expect(await page.locator('input[type="checkbox"]').evaluateAll((els) => els.map((e) => (e as HTMLInputElement).checked))).not.toContain(true);
  await page.screenshot({ path: path.join(OUT, 'ui3-signup-payg-preselected-desktop.png'), fullPage: true });

  await page.goto(`${MARKETING}/pricing`);
  const pick = offer.plans.find((p: any) => p.slug === 'pkg-premium') ?? offer.plans[0];
  await page.getByTestId(`choose-${pick.slug}`).click();
  await page.waitForURL(/\/signup\?plan=/);
  expect(new URL(page.url()).searchParams.get('plan')).toBe(pick.slug);
  await page.getByText(pick.name).first().waitFor();
  expect(await page.locator('input[type="checkbox"]').evaluateAll((els) => els.map((e) => (e as HTMLInputElement).checked))).not.toContain(true);
  expect(await page.locator('input[type="radio"]:checked').evaluateAll((els) => els.map((e) => e.closest('label')?.textContent ?? '')).then((t) => t.join(' '))).toContain(pick.name);
  await page.screenshot({ path: path.join(OUT, 'ui3-signup-plan-preselected-desktop.png'), fullPage: true });
});

test('2. an authenticated customer following a pricing link goes to Billing and nothing is created', async ({ page, request }) => {
  const name = `Ui3 Auth ${RUN}`;
  const { email, id } = await signup(request, name, 'payg');
  const token = await adminToken(request);
  const ok = await request.post(`${API}/superadmin/businesses/${id}/approve`, { headers: { Authorization: `Bearer ${token}` }, data: { commercial_model: 'payg' } });
  expect(ok.status(), await ok.text()).toBe(200);
  tinker(`App\\Models\\User::where('email','${email}')->update(['email_verified_at'=>now(),'email_verification_required'=>false]); echo 'ok';`);

  await login(page, email, OWNER_PW);
  await page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 30_000 });
  const before = counts();
  for (const link of ['/signup?plan=pkg-premium', '/signup?model=payg']) {
    await page.goto(`${APP}${link}`);
    await page.waitForURL(/\/billing/, { timeout: 15_000 });
    expect(new URL(page.url()).pathname).toBe('/billing');
    await page.waitForLoadState('networkidle').catch(() => {});
  }
  await page.waitForTimeout(1200);
  await page.screenshot({ path: path.join(OUT, 'ui3-authenticated-pricing-link-billing-desktop.png'), fullPage: true });
  expect(counts(), 'no business, subscription, membership or user was created').toEqual(before);
  expect(tinker(`echo App\\Models\\Business::where('name','${name}')->count();`)).toBe('1');
});

async function adminApprove(page: Page, name: string, model: 'payg' | 'monthly', reason?: string): Promise<string> {
  await page.goto(`${APP}/admin/businesses`);
  await page.getByPlaceholder(/search/i).first().fill(name);
  await page.getByLabel(`Actions for ${name}`).click();
  await page.getByRole('menuitem', { name: /approve with a free trial/i }).click();
  await page.getByTestId('approve-business-dialog').waitFor();
  await page.getByTestId('requested-plan').waitFor();
  if (model === 'payg') await page.getByTestId('model-payg').check();
  if (reason) {
    if (model === 'monthly') await page.getByTestId('change-plan').click();
    await page.getByTestId('approve-reason').fill(reason);
  }
  return '';
}

for (const vp of [{ label: 'desktop', width: 1440, height: 900 }, { label: 'm390', width: 390, height: 844 }]) {
  test(`3. fresh consent (${vp.label}): terms changed -> SuperAdmin approval blocked -> customer accepts on the pending screen -> approval succeeds`, async ({ browser, request }) => {
    test.setTimeout(240_000);
    const name = `Ui3 Consent ${vp.label} ${RUN}`;
    const premium = 'pkg-premium';
    const { email, id } = await signup(request, name, { slug: premium });
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const admin = await ctx.newPage();
    await login(admin, ADMIN, ADMIN_PW);
    await admin.waitForURL(/\/admin/, { timeout: 30_000 });

    // SuperAdmin moves the restaurant from the monthly plan the customer accepted to PAYG: reason required, approval is blocked.
    await adminApprove(admin, name, 'payg', 'Customer asked for pay-as-you-go by phone');
    await admin.getByTestId('approve-confirm').click();
    await expect(admin.getByTestId('approve-error')).toContainText(/accept the new terms|accept the updated terms/i);
    await admin.screenshot({ path: path.join(OUT, `ui3-admin-approval-blocked-${vp.label}.png`) });
    expect(tinker(`echo App\\Models\\Business::find('${id}')->approval_status;`)).toBe('pending');

    // The customer has used the verification link from the sign-up email (login asks for that before anything else).
    tinker(`App\\Models\\User::where('email','${email}')->update(['email_verified_at'=>now()]); echo 'ok';`);
    // The customer opens the sign-in page: the pending message plus the consent card.
    const cust = await browser.newContext({ viewport: { width: vp.width, height: vp.height } });
    const page = await cust.newPage();
    await login(page, email, OWNER_PW);
    await expect(page.getByTestId('login-notice')).toContainText(/pending/i);
    const card = page.getByTestId('pending-terms-card');
    await card.waitFor();
    await expect(page.getByTestId('terms-previous')).toContainText(/Premium|per month/);
    await expect(page.getByTestId('terms-proposed')).toContainText(/commission/);
    const accept = page.getByTestId('pending-terms-accept');
    await expect(accept).toBeDisabled();
    expect(await page.getByTestId('pending-terms-accept-checkbox').isChecked()).toBe(false);
    await page.screenshot({ path: path.join(OUT, `ui3-pending-consent-card-${vp.label}.png`), fullPage: true });
    // Keyboard: the box takes focus and Space ticks it.
    await page.getByTestId('pending-terms-accept-checkbox').focus();
    await page.keyboard.press('Space');
    await expect(accept).toBeEnabled();
    if (vp.label === 'm390') {
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      expect(overflow, 'no horizontal overflow at 390px').toBeLessThanOrEqual(0);
    }
    // While the customer has not accepted, a retry is still refused.
    await admin.getByTestId('approve-confirm').click();
    await expect(admin.getByTestId('approve-error')).toContainText(/waiting for the customer/i);
    expect(tinker(`echo App\\Models\\Business::find('${id}')->approval_status;`)).toBe('pending');
    await accept.click();
    await page.getByTestId('pending-terms-done').waitFor();
    await page.screenshot({ path: path.join(OUT, `ui3-pending-consent-accepted-${vp.label}.png`), fullPage: true });

    // Now the same approval goes through.
    await admin.getByTestId('approve-confirm').click();
    await expect(admin.getByTestId('approve-business-dialog')).toBeHidden({ timeout: 20_000 });
    expect(tinker(`echo App\\Models\\Business::find('${id}')->approval_status;`)).toBe('approved');
    expect(JSON.parse(tinker(`echo json_encode(array_column(App\\Models\\Business::find('${id}')->metadata['signup_selection']['history'], 'type'));`))).toEqual(['proposed', 'accepted']);
    await ctx.close();
    await cust.close();
  });
}
