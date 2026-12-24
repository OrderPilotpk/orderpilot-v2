import { execFileSync, spawn } from 'node:child_process';
import { killPort } from './ports';
export { killPort };
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { expect, type Browser, type Page } from '@playwright/test';

/**
 * Shared plumbing for the INTEGRATED real-backend journeys (see playwright.integration.config.ts for how the stack is started).
 * Nothing here intercepts a route or fakes a clock: the browser talks to the Vite dev server, which proxies /api to a locally served
 * Laravel app on a disposable SQLite file. Server-side time never moves except through the real jobs (artisan) the specs run.
 */
export const REPO = path.resolve(process.cwd(), '..');
export const BACKEND_DIR = path.join(REPO, 'backend');
export const FRONTEND_DIR = path.join(REPO, 'frontend');
export const SHOT_DIR = path.join(REPO, 'docs/billing/phase4-screenshots');
export const STATE_FILE = process.env.INT_STATE ?? path.join(os.tmpdir(), 'oi-integration-state.json');
fs.mkdirSync(SHOT_DIR, { recursive: true });

export interface Seeded { business_id: string; name: string; slug: string; owner: string; manager: string; model: string; [k: string]: unknown }
export interface State {
  dbFile: string; password: string; tag: string; adminEmail: string;
  backendPort: number; frontendPort: number; webuiPort: number;
  backendPid: number; frontendPid: number; webuiPid: number;
  backendEnv: Record<string, string>;
  seeded: Record<string, Seeded>;
}

export function readState(): State {
  return JSON.parse(fs.readFileSync(STATE_FILE, 'utf8')) as State;
}
export function writeState(s: State): void {
  fs.writeFileSync(STATE_FILE, JSON.stringify(s, null, 2));
}

/** The environment every artisan call and the served app share. Rollout flags are set here, in the process env only, never in .env. */
export function backendEnv(state: Pick<State, 'dbFile' | 'webuiPort' | 'frontendPort' | 'backendEnv'>, overrides: Record<string, string> = {}): NodeJS.ProcessEnv {
  return {
    ...process.env,
    APP_ENV: 'local',
    APP_DEBUG: 'false',
    DB_CONNECTION: 'sqlite',
    DB_DATABASE: state.dbFile,
    SUPERADMIN_2FA_REQUIRED: 'false',
    COMMERCIAL_MONTHLY_ONBOARDING_ENABLED: 'true',
    COMMERCIAL_MONTHLY_PLAN_PUBLICATION_ENABLED: 'true',
    COMMERCIAL_MONTHLY_TRANSITIONS_ENABLED: 'true',
    COMMERCIAL_MONTHLY_SERVICING_ENABLED: 'true',
    CORS_ALLOWED_ORIGINS: `http://localhost:${state.frontendPort},http://127.0.0.1:${state.frontendPort},http://localhost:${state.webuiPort},http://127.0.0.1:${state.webuiPort}`,
    ...state.backendEnv,
    ...overrides,
  };
}

export function artisan(args: string[], overrides: Record<string, string> = {}, state: State = readState()): string {
  try {
    return execFileSync('php', ['artisan', ...args], { cwd: BACKEND_DIR, encoding: 'utf8', env: backendEnv(state, overrides), maxBuffer: 20 * 1024 * 1024 });
  } catch (e) {
    const err = e as { stdout?: string; stderr?: string; message: string };
    throw new Error(`${err.message}
STDOUT: ${err.stdout}
STDERR: ${err.stderr}`);
  }
}

export function killTree(pid: number): void {
  if (!pid) return;
  try { execFileSync('taskkill', ['/PID', String(pid), '/T', '/F'], { stdio: 'ignore' }); } catch { /* already gone */ }
}


export async function waitHttp(url: string, ms = 60_000): Promise<void> {
  const end = Date.now() + ms;
  let last = '';
  while (Date.now() < end) {
    try {
      const r = await fetch(url);
      if (r.status < 500) return;
      last = `HTTP ${r.status}`;
    } catch (e) { last = String(e); }
    await new Promise((r) => setTimeout(r, 500));
  }
  throw new Error(`${url} not ready: ${last}`);
}

export function spawnBackend(state: State, overrides: Record<string, string> = {}): number {
  const out = fs.openSync(path.join(os.tmpdir(), `oi-backend-${state.backendPort}.log`), 'a');
  const child = spawn('php', ['artisan', 'serve', '--host=127.0.0.1', `--port=${state.backendPort}`], { cwd: BACKEND_DIR, env: backendEnv(state, overrides), stdio: ['ignore', out, out], windowsHide: true });
  child.unref();
  return child.pid!;
}

/** Stops the served Laravel app and starts it again with `overrides` in its process env (the servicing control cannot change any other way). */
export async function restartBackend(overrides: Record<string, string>): Promise<void> {
  const state = readState();
  killTree(state.backendPid);
  killPort(state.backendPort);
  await new Promise((r) => setTimeout(r, 1500));
  state.backendEnv = { ...state.backendEnv, ...overrides };
  state.backendPid = spawnBackend(state);
  writeState(state);
  await waitHttp(`http://127.0.0.1:${state.backendPort}/api/v1/public/onboarding-config`);
}

// ---- logging -------------------------------------------------------------------------------------------------------------------

export class Journey {
  steps: Array<{ step: string; result: 'pass' | 'fail'; detail: string }> = [];
  constructor(readonly name: string) {}
  pass(step: string, detail: string): void { this.steps.push({ step, result: 'pass', detail }); }
  write(extra: Record<string, unknown> = {}): void {
    fs.writeFileSync(path.join(SHOT_DIR, `integration-${this.name}-journey.json`), JSON.stringify({
      backend: 'real Laravel (php artisan serve) + disposable SQLite, no route interception, no fake clock', branch: 'test/monthly-phase-4-integrated-journeys', ...extra, steps: this.steps,
    }, null, 2));
  }
  shot(page: Page, label: string, fullPage = false): Promise<Buffer> {
    return page.screenshot({ path: path.join(SHOT_DIR, `integration-${this.name}-${label}.png`), fullPage });
  }
}

// ---- sign-in (the auth routes allow 10 requests a minute per address: pace instead of tripping the limiter) -------------------------

const LOGIN_LOG = path.join(os.tmpdir(), 'oi-integration-logins.json');
export async function loginBudget(): Promise<void> {
  for (;;) {
    const now = Date.now();
    let stamps: number[] = [];
    try { stamps = (JSON.parse(fs.readFileSync(LOGIN_LOG, 'utf8')) as number[]).filter((t) => now - t < 61_000); } catch { /* none yet */ }
    if (stamps.length < 4) { fs.writeFileSync(LOGIN_LOG, JSON.stringify([...stamps, now])); return; }
    await new Promise((r) => setTimeout(r, 61_000 - (now - stamps[0]) + 250));
  }
}

export async function newPage(browser: Browser, width = 1280, height = 1000): Promise<Page> {
  return (await browser.newContext({ viewport: { width, height } })).newPage();
}

export async function signIn(browser: Browser, email: string, opts: { admin?: boolean; width?: number; height?: number } = {}): Promise<Page> {
  const page = await newPage(browser, opts.width, opts.height);
  await loginBudget();
  await page.goto('/login');
  await page.getByLabel('Email').fill(email);
  await page.getByLabel('Password', { exact: false }).first().fill(readState().password);
  await page.getByRole('button', { name: /sign in|log in/i }).click();
  if (opts.admin) await page.waitForURL(/\/admin/, { timeout: 30_000 });
  else await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 30_000 });
  return page;
}
export const signInAdmin = (browser: Browser, width = 1440, height = 1100) => signIn(browser, readState().adminEmail, { admin: true, width, height });
export const signInOwner = (browser: Browser, scenario: string, who: 'owner' | 'manager' = 'owner') => signIn(browser, readState().seeded[scenario][who] as string);

/** Calls the tenant API with the signed-in browser's session (cookie) and business header, exactly as the app's own client does. */
export async function ownerApi(page: Page, method: 'GET' | 'POST' | 'PUT' | 'DELETE', url: string, options: { data?: unknown; multipart?: Record<string, unknown> } = {}) {
  const businessId = await page.evaluate(() => localStorage.getItem('orderpilot_business_id'));
  // X-Requested-With as the app's own client sends it: without it SetTokenFromCookie refuses every cookie-authenticated write with 401
  // (CSRF defence), and a spec would pass on that 401 instead of on the business rule it means to test.
  const headers: Record<string, string> = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(businessId ? { 'X-Business-Id': businessId } : {}) };
  const res = await page.request.fetch(url, { method, headers, data: options.data as never, multipart: options.multipart as never });
  let body: any = null;
  try { body = await res.json(); } catch { /* not json */ }
  return { status: res.status(), body, code: body?.error?.code as string | undefined };
}

export const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');

/** The owner pays the open invoice through the real dialog and returns the reference used. */
export async function ownerPays(page: Page, reference: string, opts: { terms?: boolean } = {}): Promise<void> {
  await page.getByTestId('pay-invoice').click();
  const dialog = page.getByTestId('pay-invoice-dialog');
  await expect(dialog).toBeVisible();
  await dialog.getByRole('radio').first().check();
  await dialog.getByLabel('Transaction reference').fill(reference);
  await dialog.getByTestId('proof-input').setInputFiles({ name: 'proof.png', mimeType: 'image/png', buffer: PNG });
  if (opts.terms) await dialog.getByTestId('terms-ack').check();
  await dialog.getByTestId('consent').check();
  await dialog.getByTestId('pay-submit').click();
}

/** SuperAdmin verifies the pending payment of `businessName` from the queue (exact invoice amount). */
export async function adminVerifies(page: Page, businessName: string, amountMinor: number): Promise<void> {
  await page.goto('/admin/finance?section=subscriptions');
  await expect(page.getByTestId('subscription-payments')).toBeVisible({ timeout: 30_000 });
  const row = page.getByRole('row').filter({ hasText: businessName });
  await row.getByTestId('review-payment').click();
  await page.getByTestId('action-verify').click();
  const dlg = page.getByTestId('verify-dialog');
  await dlg.getByTestId('verify-amount').fill(String(amountMinor / 100));
  await dlg.getByTestId('verify-confirm-funds').check();
  await dlg.getByTestId('verify-confirm').click();
  await expect(page.getByTestId('period-result')).toBeVisible({ timeout: 20_000 });
  await expect(page.getByTestId('period-end')).toContainText(/-20[0-9][0-9]/);
}
