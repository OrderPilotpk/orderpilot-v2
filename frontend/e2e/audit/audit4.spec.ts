import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Local: the marketing site's /pricing lists the packages the API publishes and each one links to the dashboard sign-up with that package
 * selected. Needs the marketing site (MARKETING_URL, default http://localhost:3100) started with ORDERPILOT_API_BASE pointing at the local
 * backend and NEXT_PUBLIC_APP_URL at the local dashboard.
 */
const MARKETING = process.env.MARKETING_URL ?? 'http://localhost:3100';
const API = process.env.AUDIT_API_BASE ?? 'http://127.0.0.1:8000/api/v1';
const OUT = path.resolve(process.cwd(), '../docs/billing/audit-screenshots');
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {}, viewport: { width: 1440, height: 900 } });
fs.mkdirSync(OUT, { recursive: true });

test('pricing lists the published packages and each one opens sign-up with that package selected', async ({ page, request }) => {
  test.setTimeout(180_000);
  const api = await (await request.get(`${API}/public/subscription-plans`)).json();
  const plans: { slug: string; name: string; price: { amount_minor: number } }[] = api.data.plans;
  expect(plans.length, 'the API publishes packages').toBeGreaterThan(0);

  await page.goto(`${MARKETING}/pricing`);
  await page.getByTestId('published-plans').waitFor();
  await page.screenshot({ path: path.join(OUT, 'marketing-pricing-packages.png'), fullPage: true });
  for (const plan of plans) {
    await expect(page.getByTestId(`plan-${plan.slug}`), `${plan.slug} is listed`).toBeVisible();
    const shown = (await page.getByTestId(`price-${plan.slug}`).innerText()).replace(/[^0-9]/g, '');
    expect(Number(shown) * 100, `${plan.slug} shows the API price`).toBe(plan.price.amount_minor);
  }
  await expect(page.getByTestId('published-plans').locator('article')).toHaveCount(plans.length);

  // A package link carries that package's slug to the dashboard sign-up, where it is preselected and consent is never pre-ticked.
  const pick = plans.find((p) => p.slug === 'pkg-premium') ?? plans[0];
  await page.getByTestId(`choose-${pick.slug}`).click();
  await page.waitForURL(/\/signup\?plan=/);
  expect(new URL(page.url()).searchParams.get('plan')).toBe(pick.slug);
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(1200);
  await expect(page.getByText(pick.name).first()).toBeVisible();
  const ticked = await page.locator('input[type="checkbox"]').evaluateAll((els) => els.map((e) => (e as HTMLInputElement).checked));
  expect(ticked.every((t) => t === false), 'consent is never pre-ticked').toBe(true);
  const selected = await page.locator('input[type="radio"]:checked').evaluateAll((els) => els.map((e) => e.closest('label,div')?.textContent ?? ''));
  expect(selected.join(' ')).toContain(pick.name);
  await page.screenshot({ path: path.join(OUT, 'marketing-to-signup.png'), fullPage: true });
});
