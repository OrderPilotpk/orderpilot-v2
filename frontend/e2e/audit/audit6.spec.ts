import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import crypto from 'node:crypto';
import { execFileSync } from 'node:child_process';

/**
 * Local only. Invoice and receipt PRINT. printBlob() prints a server-rendered PDF in a hidden iframe, so the printed output IS that PDF.
 * This spec (a) captures the PDF bytes the app downloaded and checks %PDF, page count and text with pdftotext/pypdf, and (b) spies on the
 * page: the iframe printBlob creates has a blob: URL whose bytes equal that PDF, and iframe.contentWindow.print() is called. A native print
 * dialog is NOT exercised (headless Chrome has none).
 */
const APP = process.env.AUDIT_APP_URL ?? 'http://localhost:5173';
const EMAIL = process.env.AUDIT_PRINT_EMAIL ?? 'owner-svc-loc@example.test';
const PW = process.env.AUDIT_PRINT_PASSWORD ?? '';
if (!PW) throw new Error('Set AUDIT_PRINT_PASSWORD for the local owner with invoices.');
const OUT = path.resolve(process.cwd(), '../docs/billing/audit-screenshots');
const TMP = fs.mkdtempSync(path.join(os.tmpdir(), 'ui3-print-'));
test.use({ launchOptions: process.env.PW_CHROMIUM ? { executablePath: process.env.PW_CHROMIUM } : {} });

const SPY = () => {
  const w = window as any;
  w.__print = { blobs: [] as { url: string; type: string }[], frames: [] as string[], printCalls: [] as string[] };
  const create = URL.createObjectURL.bind(URL);
  URL.createObjectURL = (obj: Blob | MediaSource) => { const u = create(obj); if (obj instanceof Blob) { w.__print.blobs.push({ url: u, type: obj.type }); w.__blobMap = w.__blobMap ?? {}; w.__blobMap[u] = obj; } return u; };
  const desc = Object.getOwnPropertyDescriptor(HTMLIFrameElement.prototype, 'contentWindow')!;
  Object.defineProperty(HTMLIFrameElement.prototype, 'contentWindow', {
    configurable: true,
    get() {
      const real = desc.get!.call(this) as Window | null;
      if (!real) return real;
      return new Proxy(real, {
        get: (t, p) => {
          if (p === 'print') return () => { w.__print.printCalls.push(this.src); w.__print.frames.push(this.tagName); try { (t as any).print(); } catch { /* no dialog in automation */ } };
          const v = (t as any)[p];
          return typeof v === 'function' ? v.bind(t) : v;
        },
      });
    },
  });
};

function pdfFacts(file: string) {
  const bytes = fs.readFileSync(file);
  const head = bytes.subarray(0, 5).toString('latin1');
  const pages = Number(execFileSync('python', ['-I', '-c', 'import sys,pypdf;print(len(pypdf.PdfReader(sys.argv[1]).pages))', file], { encoding: 'utf8' }).trim());
  const text = execFileSync('pdftotext', ['-layout', file, '-'], { encoding: 'utf8' });
  return { head, pages, text, size: bytes.length, sha: crypto.createHash('sha256').update(bytes).digest('hex') };
}

async function openInvoice(page: Page, withReceipt: boolean) {
  await page.goto(`${APP}/login`);
  await page.locator('input[type="email"]').first().fill(EMAIL);
  await page.locator('input[type="password"]').first().fill(PW);
  await page.getByRole('button', { name: /log in/i }).first().click();
  await page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 30_000 });
  await page.goto(`${APP}/billing`);
  await page.getByTestId('invoice-history').waitFor({ timeout: 30_000 });
  if (withReceipt) {
    const id = await page.locator('[data-testid^="download-receipt-"]').first().getAttribute('data-testid');
    await page.getByTestId(`view-invoice-${id!.replace('download-receipt-', '')}`).click();
  } else {
    await page.getByRole('button', { name: /^View invoice /i }).first().click();
  }
  await page.getByTestId('invoice-detail-dialog').waitFor();
}

for (const view of ['invoice', 'receipt'] as const) {
  test(`print ${view}: real PDF bytes and the iframe print() call`, async ({ page }) => {
    await page.addInitScript(SPY);
    const pdfs: { url: string; body: Buffer }[] = [];
    page.on('response', async (r) => { if ((r.headers()['content-type'] ?? '').includes('application/pdf') && /\/api\//.test(r.url())) pdfs.push({ url: r.url(), body: await r.body().catch(() => Buffer.alloc(0)) }); });
    await openInvoice(page, view === 'receipt');
    if (view === 'receipt') {
      const tab = page.getByTestId('invoice-detail-tab-receipt');
      await tab.click();
    }
    await page.screenshot({ path: path.join(OUT, `ui3-print-${view}-detail.png`) });
    pdfs.length = 0;
    await page.getByTestId('invoice-detail-print').click();
    await expect.poll(async () => page.evaluate(() => (window as any).__print.printCalls.length), { timeout: 20_000 }).toBeGreaterThan(0);
    await expect.poll(() => pdfs.length, { timeout: 10_000 }).toBeGreaterThan(0);

    const spy = await page.evaluate(async () => {
      const p = (window as any).__print;
      const blob: Blob = (window as any).__blobMap[p.blobs[0].url];
      const buf = new Uint8Array(await blob.arrayBuffer());
      const digest = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', buf))).map((b) => b.toString(16).padStart(2, '0')).join('');
      return { b64: btoa(String.fromCharCode(...buf)), blobType: p.blobs[0].type, blobUrlIsBlob: p.blobs[0].url.startsWith('blob:'), printedFrameSrc: p.printCalls[0], frameTag: p.frames[0], sha: digest };
    });
    const file = path.join(TMP, `${view}.pdf`);
    fs.writeFileSync(file, Buffer.from(spy.b64, 'base64')); // the exact bytes handed to the print iframe
    const apiSha = crypto.createHash('sha256').update(pdfs[pdfs.length - 1].body).digest('hex');
    const f = pdfFacts(file);
    console.log(JSON.stringify({ view, apiSha, endpoint: pdfs[pdfs.length - 1].url, size: f.size, head: f.head, pages: f.pages, textSample: f.text.replace(/\s+/g, ' ').slice(0, 300), spy: { ...spy, b64: undefined } }));

    expect(f.head).toBe('%PDF-');
    expect(f.pages).toBeGreaterThanOrEqual(1);
    expect(f.text.toLowerCase()).toContain(view === 'invoice' ? 'invoice' : 'receipt');
    expect(spy.blobType).toBe('application/pdf');
    expect(spy.blobUrlIsBlob).toBe(true);
    expect(spy.printedFrameSrc).toMatch(/^blob:/);
    expect(spy.frameTag).toBe('IFRAME');
    expect(spy.sha).toBe(f.sha);
    expect(apiSha, 'the blob handed to the print iframe is exactly the PDF the API returned').toBe(f.sha);
    const numberShown = (await page.getByTestId('invoice-detail-title').innerText()).match(/\S+$/)![0];
    expect(f.text).toContain(numberShown);
  });
}
