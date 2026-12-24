import { test, expect, type Page } from '@playwright/test';
import { Journey, ownerApi, PNG, signInOwner } from './harness';

/**
 * Journey 5 (plan exclusions). ACTIVE and TRIALING monthly restaurants on the Basic plan (no analytics, knowledge_faqs, menu flyers or
 * table QR) cannot use those features: locked UI AND the direct API call refused. Lifecycle state (trial/active) never overrides the plan.
 * A restaurant on Pro (everything included) can use them. Codes asserted are what the server really returns: analytics and knowledge
 * answer FEATURE_NOT_ENTITLED (RequirePremiumFeature), menu flyers and table QR answer FEATURE_NOT_IN_PLAN (EnforcementGate/FeatureRefusal).
 */
const j = new Journey('plan-exclusions');
test.afterAll(() => j.write());

async function flyerUpload(page: Page) {
  const businessId = await page.evaluate(() => localStorage.getItem('orderpilot_business_id'));
  const res = await page.request.fetch('/api/v1/restaurant/menu-flyers', {
    method: 'POST', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Business-Id': businessId! },
    multipart: { file: { name: 'flyer.png', mimeType: 'image/png', buffer: PNG } },
  });
  let body: any = null; try { body = await res.json(); } catch { /* */ }
  return { status: res.status(), code: body?.error?.code as string | undefined };
}

for (const scenario of ['excactive', 'exctrial'] as const) {
  test(`${scenario}: excluded features are locked in the UI and refused by the API`, async ({ browser }) => {
    const page = await signInOwner(browser, scenario);
    await page.goto('/billing');
    await expect(page.getByTestId('subscription-state')).toContainText(scenario === 'excactive' ? 'Active' : 'Free trial', { timeout: 30_000 });
    j.pass(`${scenario}-state`, `Billing shows ${scenario === 'excactive' ? 'Active' : 'Free trial'} on the Basic plan.`);

    for (const [route, label] of [['/analytics', 'analytics'], ['/knowledge', 'knowledge']] as const) {
      await page.goto(route);
      await expect(page.getByTestId('premium-locked')).toBeVisible({ timeout: 30_000 });
      await j.shot(page, `${scenario}-${label}-locked`);
      j.pass(`${scenario}-${label}-ui`, `${route} shows the locked screen (premium-locked): "${(await page.getByTestId('premium-locked').innerText()).replace(/\s+/g, ' ').slice(0, 140)}"`);
    }
    await page.goto('/tables');
    await expect(page.getByTestId('table-ordering-locked')).toHaveAttribute('data-reason', 'FEATURE_NOT_IN_PLAN', { timeout: 30_000 });
    await j.shot(page, `${scenario}-table-qr-locked`);
    j.pass(`${scenario}-table-ui`, 'Table & QR locked with FEATURE_NOT_IN_PLAN.');

    const analytics = await ownerApi(page, 'GET', '/api/v1/analytics/overview');
    expect(analytics.status).toBe(403);
    expect(analytics.code).toBe('FEATURE_NOT_ENTITLED');
    const faqs = await ownerApi(page, 'GET', '/api/v1/knowledge/faqs');
    expect(faqs.status).toBe(403);
    expect(faqs.code).toBe('FEATURE_NOT_ENTITLED');
    const faqWrite = await ownerApi(page, 'POST', '/api/v1/knowledge/faqs', { data: { question: 'Hours?', answer: 'Noon to midnight' } });
    expect(faqWrite.status).toBe(403);
    const flyer = await flyerUpload(page);
    expect(flyer.status).toBe(403);
    expect(flyer.code).toBe('FEATURE_NOT_IN_PLAN');
    const table = await ownerApi(page, 'GET', '/api/v1/table-ordering/settings');
    expect(table.body.data.unavailable_reason).toBe('FEATURE_NOT_IN_PLAN');
    j.pass(`${scenario}-api`, `analytics ${analytics.status} ${analytics.code}; knowledge GET ${faqs.status} ${faqs.code}, POST ${faqWrite.status} ${faqWrite.code}; flyer upload ${flyer.status} ${flyer.code}; table settings unavailable_reason=${table.body.data.unavailable_reason}.`);

    // An included feature (web ordering / WhatsApp AI ordering are in Basic) is not locked by the lifecycle state.
    const me = await ownerApi(page, 'GET', '/api/v1/auth/me');
    expect(me.status).toBe(200);
    await page.goto('/orders');
    await expect(page.getByRole('heading', { name: 'Orders', level: 1 })).toBeVisible();
    await expect(page.getByRole('button', { name: 'New order' }).first()).toBeEnabled();
    j.pass(`${scenario}-included`, 'Orders (included) open normally; New order is enabled.');
    await page.context().close();
  });
}

test('Pro restaurant (features included): the same features work', async ({ browser }) => {
  const page = await signInOwner(browser, 'entitled');
  await page.goto('/analytics');
  await expect(page.getByTestId('premium-locked')).toHaveCount(0);
  await expect(page.getByRole('heading', { name: /analytics/i }).first()).toBeVisible({ timeout: 30_000 });
  await j.shot(page, 'pro-analytics-open');
  const analytics = await ownerApi(page, 'GET', '/api/v1/analytics/overview');
  expect(analytics.status).toBe(200);
  const faqs = await ownerApi(page, 'GET', '/api/v1/knowledge/faqs');
  expect(faqs.status).toBe(200);
  const flyer = await flyerUpload(page);
  expect(flyer.code).not.toBe('FEATURE_NOT_IN_PLAN');
  expect(flyer.code).not.toBe('FEATURE_NOT_ENTITLED');
  await page.goto('/knowledge');
  await expect(page.getByTestId('premium-locked')).toHaveCount(0);
  j.pass('pro-included', `analytics ${analytics.status}, knowledge ${faqs.status}, flyer upload passes the plan gate (HTTP ${flyer.status} ${flyer.code ?? 'ok'}); /analytics and /knowledge are not locked.`);
  await page.context().close();
});
