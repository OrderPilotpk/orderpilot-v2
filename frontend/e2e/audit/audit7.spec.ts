import { test, expect, type Page, type APIRequestContext } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { execSync } from 'node:child_process';

/**
 * Local only (disposable sqlite, APP_ENV=local). Explicit restaurant selection on the pending-approval sign-in screen: one owner with TWO pending
 * restaurants, both with changed terms proposed by a SuperAdmin. Needs backend :8000, dashboard :5173, a local superadmin
 * (AUDIT_ADMIN_EMAIL / AUDIT_ADMIN_PASSWORD) and AUDIT_OWNER_PASSWORD (the password given to the owners this spec signs up). Screenshots: ui4-*.png.
 */
const APP = process.env.AUDIT_APP_URL ?? 'http://localhost:5173';
const API = process.env.AUDIT_API_BASE ?? 'http://127.0.0.1:8000/api/v1';
const ADMIN = process.env.AUDIT_ADMIN_EMAIL ?? 'ui4-admin@example.test';
const ADMIN_PW = process.env.AUDIT_ADMIN_PASSWORD ?? '';
const OWNER_PW = process.env.AUDIT_OWNER_PASSWORD ?? '';
if (!ADMIN_PW || !OWNER_PW) throw new Error('Set AUDIT_ADMIN_PASSWORD and AUDIT_OWNER_PASSWORD (local only).');
const OUT = path.resolve(process.cwd(), '../docs/billing/audit-screenshots');
const BACKEND = path.resolve(process.cwd(), '../backend');
const RUN = Date.now().toString(36);
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });
fs.mkdirSync(OUT, { recursive: true });

const tinker = (code: string) => execSync(`php artisan tinker --execute="${code.replace(/"/g, '\\"')}"`, { cwd: BACKEND, encoding: 'utf8' }).trim().split('\n').pop()!;
const history = (id: string): string[] => JSON.parse(tinker(`echo json_encode(array_column(App\\Models\\Business::find('${id}')->metadata['signup_selection']['history'] ?? [], 'type'));`));

/** /auth/* is limited to 10 requests per minute per IP: space the calls out instead of tripping the limiter. */
const hits: number[] = [];
async function gate(n = 1) {
  for (;;) {
    const now = Date.now(); while (hits.length && now - hits[0] > 61_000) hits.shift();
    if (hits.length + n <= 8) break;
    await new Promise((r) => setTimeout(r, Math.max(500, hits[0] + 61_000 - now)));
  }
  for (let i = 0; i < n; i++) hits.push(Date.now());
}
let cachedToken = '';
async function adminToken(request: APIRequestContext) {
  if (cachedToken) return cachedToken;
  await gate();
  const r = await request.post(`${API}/auth/login`, { data: { email: ADMIN, password: ADMIN_PW } });
  expect(r.ok(), 'superadmin login').toBe(true);
  cachedToken = (await r.json()).data.token as string;
  return cachedToken;
}

async function signup(request: APIRequestContext, owner: string, name: string, slug: string) {
  const cfg = (await (await request.get(`${API}/public/onboarding-config`)).json()).data;
  const offer = (await (await request.get(`${API}/public/subscription-plans`)).json()).data;
  const p = offer.plans.find((x: any) => x.slug === slug);
  const email = `${owner}@example.test`;
  await gate();
  const r = await request.post(`${API}/auth/signup`, { data: { name: `Owner ${owner}`, email, password: OWNER_PW, business_name: name, business_type: 'restaurant', address: 'Plot 22, Saddar, Hyderabad', phone: `+9230011${Math.floor(10000 + Math.random() * 89999)}`, plan_slug: p.slug, plan_version: p.version, price_minor: p.price.amount_minor, currency: p.price.currency, pricing_consent: true, pricing_terms_version: cfg.pricing_terms_version } });
  expect(r.status(), await r.text()).toBe(201);
  tinker(`App\\Models\\User::where('email','${email}')->update(['email_verified_at'=>now()]); echo 'ok';`);
  return { email, id: tinker(`echo App\\Models\\Business::where('name','${name}')->value('id');`) };
}

/** SuperAdmin proposes pay-as-you-go instead: the call is refused until the owner accepts, which records the proposal. */
async function propose(request: APIRequestContext, id: string) {
  const token = await adminToken(request);
  const r = await request.post(`${API}/superadmin/businesses/${id}/approve`, { headers: { Authorization: `Bearer ${token}` }, data: { commercial_model: 'payg', reason: 'Customer asked for pay-as-you-go by phone', reconsent_required: true } });
  expect(r.status(), 'approval blocked until the owner accepts').toBeGreaterThanOrEqual(400);
  expect(history(id)).toContain('proposed');
  return r.status();
}

async function login(page: Page, email: string, pw: string, extra = 1) {
  await gate(1 + extra); // the login call plus the pending-terms load that follows
  await page.goto(`${APP}/login`);
  await page.locator('input[type="email"]').first().fill(email);
  await page.locator('input[type="password"]').first().fill(pw);
  await page.getByRole('button', { name: /log in/i }).first().click();
}

const overflow = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
const focusOf = (page: Page) => page.evaluate(() => { const a = document.activeElement as HTMLElement | null; return a ? `${a.tagName.toLowerCase()}${a.getAttribute('data-testid') ? '[' + a.getAttribute('data-testid') + ']' : ''}:${(a.textContent ?? '').trim().slice(0, 30)}` : 'null'; });
async function tabOrder(page: Page, n: number) { const seq: string[] = []; for (let i = 0; i < n; i++) { await page.keyboard.press('Tab'); seq.push(await focusOf(page)); } return seq; }

/** WCAG contrast of an element's text colour against its effective (composited) background, measured in the browser. */
async function contrast(page: Page, selector: string) {
  return page.locator(selector).first().evaluate((el) => {
    const c = document.createElement('canvas'); c.width = c.height = 1; const g = c.getContext('2d')!;
    const rgba = (s: string) => { g.clearRect(0, 0, 1, 1); g.fillStyle = '#000'; g.fillStyle = s; g.fillRect(0, 0, 1, 1); const d = g.getImageData(0, 0, 1, 1).data; return [d[0], d[1], d[2], d[3] / 255]; };
    let bg = [255, 255, 255]; const chain: Element[] = []; for (let e: Element | null = el; e; e = e.parentElement) chain.unshift(e);
    for (const e of chain) { const [r, gg, b, a] = rgba(getComputedStyle(e).backgroundColor); if (a > 0) bg = [r * a + bg[0] * (1 - a), gg * a + bg[1] * (1 - a), b * a + bg[2] * (1 - a)]; }
    const fg = rgba(getComputedStyle(el).color); const f = [fg[0] * fg[3] + bg[0] * (1 - fg[3]), fg[1] * fg[3] + bg[1] * (1 - fg[3]), fg[2] * fg[3] + bg[2] * (1 - fg[3])];
    const L = (v: number[]) => { const [r, gg, b] = v.map((x) => { const s = x / 255; return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4; }); return 0.2126 * r + 0.7152 * gg + 0.0722 * b; };
    const [hi, lo] = [Math.max(L(f), L(bg)), Math.min(L(f), L(bg))]; const cs = getComputedStyle(el);
    return { ratio: Math.round(((hi + 0.05) / (lo + 0.05)) * 100) / 100, size: cs.fontSize, weight: cs.fontWeight };
  });
}

for (const vp of [{ label: 'desktop', width: 1440, height: 900 }, { label: 'm390', width: 390, height: 844 }]) {
  test(`explicit restaurant selection (${vp.label})`, async ({ browser, request }) => {
    const log: Record<string, unknown> = { viewport: vp.label };
    try {
    const tag = `${vp.label}${RUN}`;
    const nameA = `Ui4 Alpha ${tag}`; const nameB = `Ui4 Bravo ${tag}`; const nameC = `Ui4 Foreign ${tag}`;
    const A = await signup(request, `ui4own${tag}`, nameA, 'pkg-premium');
    const B = await signup(request, `ui4oth2${tag}`, nameB, 'pkg-branded-menu');
    // The same person owns both restaurants (the second sign-up's business is attached to the first owner as a second owner membership).
    const ownerId = tinker(`echo App\\Models\\User::where('email','${A.email}')->value('id');`);
    tinker(`App\\Models\\BusinessMember::create(['business_id'=>'${B.id}','user_id'=>'${ownerId}','role'=>'owner','is_active'=>true]); echo 'ok';`);
    const C = await signup(request, `ui4foreign${tag}`, nameC, 'pkg-premium'); // another owner's pending restaurant
    // A manager-only membership: this person's own restaurant is approved, and they are only a manager of C.
    const M = await signup(request, `ui4mgr${tag}`, `Ui4 Mgr Own ${tag}`, 'pkg-premium');
    const token = await adminToken(request);
    expect((await request.post(`${API}/superadmin/businesses/${M.id}/approve`, { headers: { Authorization: `Bearer ${token}` }, data: { commercial_model: 'monthly_subscription' } })).status()).toBe(200);
    const mId = tinker(`echo App\\Models\\User::where('email','${M.email}')->value('id');`);
    tinker(`App\\Models\\BusinessMember::create(['business_id'=>'${C.id}','user_id'=>'${mId}','role'=>'manager','is_active'=>true]); echo 'ok';`);
    for (const b of [A, B, C]) await propose(request, b.id);
    log.seeded = { A: history(A.id), B: history(B.id), C: history(C.id) };

    // ---- negative API checks (same endpoints the card uses) ----
    const pt = async (email: string, password: string, business_id?: string) => { await gate(); return request.post(`${API}/auth/pending-terms`, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, data: { email, password, ...(business_id ? { business_id } : {}) } }); };
    const wrong = await pt(A.email, `${OWNER_PW}-wrong`);
    log.wrongPassword = { status: wrong.status(), leaksNames: /Ui4 (Alpha|Bravo)/.test(await wrong.text()) };
    expect(wrong.status()).toBe(401); expect(log.wrongPassword).toMatchObject({ leaksNames: false });
    const list = await pt(A.email, OWNER_PW);
    const listBody = await list.json();
    log.rightPasswordNoChoice = { status: list.status(), code: listBody.error?.code ?? listBody.code, names: (listBody.error?.details?.businesses ?? listBody.details?.businesses ?? []).map((b: any) => b.name) };
    expect(list.status()).toBe(422);
    expect((log.rightPasswordNoChoice as any).names).toEqual([nameA, nameB]); // only this owner's own pending restaurants, not C
    if (vp.label === 'desktop') {
      const foreign = await pt(A.email, OWNER_PW, C.id);
      log.foreignBusinessId = foreign.status(); expect(foreign.status()).toBe(404);
      const mgr = await pt(M.email, OWNER_PW, C.id);
      log.managerOnly = { status: mgr.status(), code: (await mgr.json()).error?.code }; expect(mgr.status()).toBe(403);
      const mgrNoId = await pt(M.email, OWNER_PW);
      log.managerOnlyNoId = mgrNoId.status(); expect(mgrNoId.status()).toBe(403);
      await gate();
      const acceptForeign = await request.post(`${API}/auth/pending-terms/accept`, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, data: { email: A.email, password: OWNER_PW, business_id: C.id, fingerprint: 'x'.repeat(16), accept: true } });
      log.acceptForeign = acceptForeign.status(); expect(acceptForeign.status()).toBe(404);
      expect(history(C.id)).toEqual(['proposed']);

    }

    // ---- browser ----
    const ctx = await browser.newContext({ viewport: { width: vp.width, height: vp.height } });
    const page = await ctx.newPage();
    // wrong password in the UI: no list, no card.
    await login(page, A.email, `${OWNER_PW}-wrong`);
    await page.getByTestId('login-notice').waitFor();
    expect(await page.getByTestId('pending-terms-choose').count()).toBe(0);
    log.uiWrongPassword = { notice: (await page.getByTestId('login-notice').innerText()).slice(0, 80), listShown: false };

    await login(page, A.email, OWNER_PW);
    await expect(page.getByTestId('login-notice')).toContainText(/pending/i);
    const chooser = page.getByTestId('pending-terms-choose');
    await chooser.waitFor();
    const names = await chooser.locator('button').allInnerTexts();
    log.chooserButtons = names; expect(names).toEqual([nameA, nameB]);
    expect(await page.getByTestId('pending-terms-card').count()).toBe(0);
    log.focusWhenListAppears = await focusOf(page);
    log.chooserContrast = { heading: await contrast(page, '#pending-choose-heading'), intro: await contrast(page, '[data-testid="pending-terms-choose"] > p'), button: await contrast(page, `[data-testid="pending-choose-${A.id}"]`), notice: await contrast(page, '[data-testid="login-notice"] p') };
    if (vp.label === 'm390') log.overflowList = await overflow(page);
    await page.screenshot({ path: path.join(OUT, `ui4-selection-list-${vp.label}.png`), fullPage: true });

    // Keyboard: from the top of the page, record the Tab order to the first restaurant button.
    await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
    log.tabOrderFromTop = await tabOrder(page, 9);
    const btnB = page.getByTestId(`pending-choose-${B.id}`);
    await gate(); await btnB.focus();
    await page.screenshot({ path: path.join(OUT, `ui4-selection-focus-${vp.label}.png`), clip: undefined, fullPage: false });
    log.focusRing = await btnB.evaluate((el) => { const s = getComputedStyle(el); return `${s.outlineStyle} ${s.outlineWidth} ${s.outlineColor} / shadow ${s.boxShadow.slice(0, 60)}`; });
    await page.keyboard.press('Enter'); // choose Bravo by keyboard
    const card = page.getByTestId('pending-terms-card');
    await card.waitFor();
    await expect(card).toContainText(nameB);
    await expect(card).not.toContainText(nameA);
    await expect(page.getByTestId('terms-previous')).toContainText(/Branded|per month/);
    await expect(page.getByTestId('terms-proposed')).toContainText(/commission/);
    log.focusAfterChoosing = await focusOf(page); expect(log.focusAfterChoosing).toMatch(/^h2:Please accept/);
    log.tabOrderAfterChoosing = await tabOrder(page, 2);
    log.detailContrast = { checkboxLabel: await contrast(page, '[data-testid="pending-terms-card"] label span'), previousHeading: await contrast(page, '[data-testid="terms-previous"] h3'), proposedLine: await contrast(page, '[data-testid="terms-proposed"] li'), cardIntro: await contrast(page, '#pending-terms-heading + p') };
    if (vp.label === 'm390') log.overflowDetail = await overflow(page);
    await page.screenshot({ path: path.join(OUT, `ui4-selected-terms-${vp.label}.png`), fullPage: true });
    const headingId = (pg: Page) => pg.evaluate(() => document.activeElement?.id ?? document.activeElement?.tagName ?? 'none');
    await page.getByTestId('pending-terms-accept-checkbox').focus(); // Escape works from anywhere inside the card
    // Escape returns to the list (nothing was accepted) and focus lands on the list heading; the back button does the same.
    await gate(2); await page.keyboard.press('Escape');
    await chooser.waitFor();
    await expect.poll(() => headingId(page), { timeout: 8000 }).toBe('pending-choose-heading');
    log.afterEscape = { focus: await headingId(page), cardShown: await card.count(), buttons: await chooser.locator('button').allInnerTexts() };
    expect(log.afterEscape).toMatchObject({ cardShown: 0 }); expect((log.afterEscape as any).buttons).toEqual([nameA, nameB]);
    await page.screenshot({ path: path.join(OUT, `ui4-after-escape-list-${vp.label}.png`), fullPage: true });
    await gate(2); await page.getByTestId(`pending-choose-${A.id}`).click();
    await card.waitFor(); await expect(card).toContainText(nameA);
    await gate(2); await page.getByTestId('pending-terms-back').click();
    await chooser.waitFor();
    await expect.poll(() => headingId(page), { timeout: 8000 }).toBe('pending-choose-heading'); log.afterBackButton = { focus: await headingId(page) };
    expect(history(A.id)).toEqual(['proposed']); // looking at Alpha and going back accepted nothing
    await gate(2); await page.getByTestId(`pending-choose-${B.id}`).click();
    await card.waitFor(); await expect(card).toContainText(nameB);
    await page.goBack().catch(() => {});
    log.afterBrowserBack = { url: page.url() };
    if (await card.count() === 0) { await login(page, A.email, OWNER_PW, 2); await chooser.waitFor(); await gate(2); await page.getByTestId(`pending-choose-${B.id}`).click(); await card.waitFor(); }

    // Accept the chosen one (B) only.
    const accept = page.getByTestId('pending-terms-accept');
    await expect(accept).toBeDisabled();
    await page.getByTestId('pending-terms-accept-checkbox').focus();
    await page.keyboard.press('Space');
    await expect(accept).toBeEnabled();
    await gate(2); await accept.click();
    await page.getByTestId('pending-terms-done').waitFor();
    log.afterAcceptFocus = await focusOf(page); expect(log.afterAcceptFocus).toMatch(/^div\[pending-terms-done\]/);
    await page.screenshot({ path: path.join(OUT, `ui4-accepted-${vp.label}.png`), fullPage: true });
    log.afterAccept = { A: history(A.id), B: history(B.id), C: history(C.id) };
    expect(history(B.id)).toEqual(['proposed', 'accepted']);
    expect(history(A.id)).toEqual(['proposed']);
    expect(history(C.id)).toEqual(['proposed']);

    // The other restaurant stays blocked; the chosen one can now be approved.
    await gate();
    const aTry = await request.post(`${API}/superadmin/businesses/${A.id}/approve`, { headers: { Authorization: `Bearer ${token}` }, data: { commercial_model: 'payg', reason: 'Customer asked for pay-as-you-go by phone' } });
    log.approveOther = { status: aTry.status(), code: (await aTry.json()).error?.code }; expect(aTry.status()).toBe(409);
    expect(tinker(`echo App\\Models\\Business::find('${A.id}')->approval_status;`)).toBe('pending');
    await gate();
    const bTry = await request.post(`${API}/superadmin/businesses/${B.id}/approve`, { headers: { Authorization: `Bearer ${token}` }, data: { commercial_model: 'payg', reason: 'Customer asked for pay-as-you-go by phone' } });
    log.approveChosen = bTry.status(); expect(bTry.status()).toBe(200);
    expect(tinker(`echo App\\Models\\Business::find('${B.id}')->approval_status;`)).toBe('approved');

    // Next sign-in: Bravo is now approved, so the owner signs in to it; Alpha stays pending and blocked.
    await login(page, A.email, OWNER_PW, 0);
    await page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 30_000 });
    log.nextLogin = { url: new URL(page.url()).pathname, chooserShown: await chooser.count(), alphaStatus: tinker(`echo App\\Models\\Business::find('${A.id}')->approval_status;`), bravoStatus: tinker(`echo App\\Models\\Business::find('${B.id}')->approval_status;`) };
    expect(log.nextLogin).toMatchObject({ chooserShown: 0, alphaStatus: 'pending', bravoStatus: 'approved' });
    await page.waitForLoadState('networkidle').catch(() => {});
    await page.screenshot({ path: path.join(OUT, `ui4-next-login-approved-${vp.label}.png`) });
    await ctx.close();
    } finally { console.log('UI4 ' + JSON.stringify(log, null, 1)); }
  });
}
