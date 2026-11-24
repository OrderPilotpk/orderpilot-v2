// TEMPORARY capture script (deleted after use). Runs against the throwaway stack started by backend/scripts/design-shots.tmp.sh.
import fs from 'node:fs'
import path from 'node:path'
import { chromium } from 'file:///D:/Orderpilot-dashboard/orderpilot-design-wt/frontend/node_modules/playwright-core/index.mjs'

const BASE = process.env.CAPTURE_BASE
const LABEL = process.env.CAPTURE_LABEL || 'after'
const OUT = path.resolve('docs/design/foundation-screenshots', LABEL)
fs.mkdirSync(OUT, { recursive: true })
const report = { steps: {}, failures: [], consoleErrors: [], themes: {} }

const browser = await chromium.launch({ executablePath: process.env.PW_CHROMIUM || undefined })

async function metrics(page) {
  return page.evaluate(() => {
    const visible = (el) => { const r = el.getBoundingClientRect(); const s = getComputedStyle(el); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none' }
    const targets = [...document.querySelectorAll('a[href],button,select,textarea,input:not([type=hidden]),[role=button],[role=radio],[role=checkbox]')].filter(visible)
    const small = targets.filter((el) => {
      let r = el.getBoundingClientRect()
      const lab = el.closest('label')
      if ((el.type === 'radio' || el.type === 'checkbox' || el.getAttribute('role') === 'checkbox') && lab) r = lab.getBoundingClientRect()
      return Math.min(r.width, r.height) < 43.5
    })
    let tiny = 0; const radii = new Set(); const shadows = new Set(); const bgs = new Set()
    for (const el of document.body.querySelectorAll('*')) {
      if (!visible(el)) continue
      const s = getComputedStyle(el)
      const hasText = [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim())
      if (hasText && parseFloat(s.fontSize) < 14) tiny++
      if (s.borderTopLeftRadius !== '0px') radii.add(s.borderTopLeftRadius)
      if (s.boxShadow !== 'none') shadows.add(s.boxShadow)
      if (s.backgroundColor !== 'rgba(0, 0, 0, 0)') bgs.add(s.backgroundColor)
    }
    return { targets: targets.length, smallTargets: small.length, tinyText: tiny, radii: [...radii], shadows: shadows.size, backgrounds: bgs.size, overflow: document.documentElement.scrollWidth > window.innerWidth, scrollHeight: document.documentElement.scrollHeight }
  })
}

async function shot(page, name, width, { full = true } = {}) {
  await page.waitForTimeout(500)
  await page.screenshot({ path: path.join(OUT, `${name}-${width}.png`), fullPage: full })
  report.steps[`${name}-${width}`] = await metrics(page)
}

async function attempt(label, fn) {
  try { await fn() } catch (e) { report.failures.push(`${label}: ${String(e.message).split('\n')[0]}`) }
}

async function newPage(width, height) {
  const context = await browser.newContext({ viewport: { width, height }, hasTouch: width < 600 })
  const page = await context.newPage()
  page.on('pageerror', (e) => report.consoleErrors.push(String(e)))
  page.on('dialog', async (d) => { (report.dialogs ??= []).push(d.message()); await d.dismiss().catch(() => undefined) })
  page.on('response', async (r) => { if (r.request().method() === 'POST' && r.url().includes('/storefront/')) (report.posts ??= []).push(`${r.status()} ${r.url().replace(/^.*storefront/, '')} ${(await r.text().catch(() => '')).replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').slice(0, 600)}`) })
  page.on('console', (m) => { if (m.type() === 'error') report.consoleErrors.push(m.text().slice(0, 160)) })
  return { context, page }
}


// The throwaway restaurant takes pick-up orders only, so the checkout can place one without a delivery address.
async function pickupOnly(page) {
  await page.route('**/storefront/*/menu*', async (route) => {
    try {
      const response = await route.fetch()
      const json = await response.json()
      const root = json.data ?? json
      root.restaurant = { ...root.restaurant, deliveryEnabled: false, takeawayEnabled: true }
      await route.fulfill({ response, json })
    } catch { /* the page went away while a refetch was in flight */ }
  })
}

async function openMenu(page) {
  await page.goto(BASE + '/')
  await page.getByText('Chicken Karahi').first().waitFor({ timeout: 30000 })
}

for (const [width, height] of [[390, 844], [1440, 900]]) {
  const { context, page } = await newPage(width, height)
  await attempt(`loading-${width}`, async () => {
    await page.route('**/storefront/**', async (route) => { await new Promise((r) => setTimeout(r, 3000)); await route.continue().catch(() => undefined) })
    await page.goto(BASE + '/', { waitUntil: 'commit' })
    await page.waitForTimeout(1200)
    await shot(page, 'loading', width, { full: false })
    await page.waitForTimeout(3500)
    await page.unrouteAll({ behavior: 'ignoreErrors' })
  })
  await pickupOnly(page)
  await attempt(`menu-${width}`, async () => { await openMenu(page); await shot(page, 'menu-home', width) })
  await attempt(`customization-${width}`, async () => {
    await page.getByRole('button', { name: 'Add Chicken Karahi to cart' }).first().click()
    await page.getByRole('dialog').waitFor({ timeout: 8000 })
    await shot(page, 'item-customization', width, { full: false })
    const radios = await page.getByRole('dialog').getByRole('radio').all()
    report.steps[`customization-radios-${width}`] = { count: radios.length, names: await Promise.all(radios.map(async (r) => (await r.evaluate((el) => { const n = el.labels?.[0]?.textContent?.trim() || el.getAttribute('aria-label') || ''; return n })))) }
    await page.getByRole('dialog').getByRole('radio').last().check().catch(() => undefined)
    await page.getByRole('dialog').getByRole('button', { name: /add to cart/i }).first().click()
    await page.getByRole('dialog').waitFor({ state: 'hidden', timeout: 8000 })
  })
  await attempt(`cart-${width}`, async () => {
    if (width < 600) await page.getByRole('navigation', { name: 'Customer menu navigation' }).getByRole('button', { name: /cart/i }).click()
    await shot(page, 'cart', width)
  })
  await attempt(`checkout-${width}`, async () => {
    if (width >= 600) await page.getByRole('button', { name: /proceed to checkout/i }).first().click()
    await page.getByLabel(/full name/i).first().waitFor({ timeout: 8000 })
    await shot(page, 'checkout-empty', width)
    await page.getByLabel(/phone/i).first().fill('123')
    await page.getByLabel(/phone/i).first().blur()
    await page.getByLabel(/full name/i).first().focus()
    await page.getByLabel(/full name/i).first().blur()
    await shot(page, 'checkout-errors', width)
  })
  await attempt(`place-order-${width}`, async () => {
    await page.getByLabel(/full name/i).first().fill('Ayesha Khan')
    await page.getByLabel(/phone/i).first().fill('03001234567')
    const address = page.getByPlaceholder(/street, sector/i).first()
    if (await address.count()) await address.fill('House 12, Latifabad Unit 7, Hyderabad')
    await shot(page, 'checkout-filled', width)
    await page.getByRole('button', { name: /place order/i }).first().click()
    await page.waitForURL(/\/order\//, { timeout: 25000 }).catch(async (e) => { await shot(page, 'debug-after-place-order', width, { full: false }); throw e })
    await shot(page, 'order-tracking', width)
  })
  await attempt(`unavailable-${width}`, async () => {
    await page.goto(BASE + '/store-unavailable'); await shot(page, 'store-unavailable', width, { full: false })
    await page.goto(BASE + '/store-not-found'); await shot(page, 'store-not-found', width, { full: false })
  })
  await context.close()
}

// Three restaurant themes, 390px: the menu and the checkout.
const THEMES = {
  'default-green': undefined,
  'crimson-lora-round': { accent: '#9f1239', font: 'lora', corners: 'round' },
  'light-yellow-dmsans-sharp': { accent: '#fde047', font: 'dm-sans', corners: 'sharp' },
}
for (const [name, theme] of Object.entries(THEMES)) {
  const { context, page } = await newPage(390, 844)
  await attempt(`theme-${name}`, async () => {
    await page.route('**/storefront/*/menu*', async (route) => {
      try {
        const response = await route.fetch()
        const json = await response.json()
        const body = theme ? { ...json, data: { ...(json.data ?? json), theme }, ...(json.data ? {} : { theme }) } : json
        await route.fulfill({ response, json: body })
      } catch { /* the page went away while a refetch was in flight */ }
    })
    await openMenu(page)
    await page.waitForTimeout(800)
    report.themes[name] = await page.evaluate(() => {
      const cs = getComputedStyle(document.documentElement)
      return { accent: cs.getPropertyValue('--accent').trim(), accentStrong: cs.getPropertyValue('--accent-strong').trim(), accentSoft: cs.getPropertyValue('--accent-soft').trim(), onAccent: cs.getPropertyValue('--on-accent').trim(), radiusControl: cs.getPropertyValue('--radius-control').trim(), radiusSurface: cs.getPropertyValue('--radius-surface').trim(), font: cs.getPropertyValue('--font-sans').trim().slice(0, 40), bodyFont: getComputedStyle(document.body).fontFamily.slice(0, 40) }
    })
    await shot(page, `theme-${name}-menu`, 390, { full: false })
    await page.getByRole('button', { name: 'Add Tandoori Naan to cart' }).first().click()
    await page.goto(BASE + '/checkout', { waitUntil: 'domcontentloaded' })
    await page.getByLabel(/full name/i).first().waitFor({ timeout: 8000 })
    await shot(page, `theme-${name}-checkout`, 390, { full: false })
  })
  await context.close()
}

for (const [name, query] of [['default-green', ''], ['crimson-lora-round', '?accent=%239f1239&font=lora&corners=round'], ['light-yellow-dmsans-sharp', '?accent=%23fde047&font=dm-sans&corners=sharp']]) {
  const { context, page } = await newPage(390, 844)
  await attempt(`kit-${name}`, async () => {
    await page.goto(BASE + '/kit.tmp.html' + query)
    await page.getByText('Primitives').first().waitFor({ timeout: 15000 })
    await page.waitForTimeout(900)
    await shot(page, `kit-${name}`, 390)
  })
  await context.close()
}
{
  const { context, page } = await newPage(1440, 900)
  await attempt('kit-desktop', async () => { await page.goto(BASE + '/kit.tmp.html'); await page.getByText('Primitives').first().waitFor({ timeout: 15000 }); await shot(page, 'kit-default-green', 1440) })
  await context.close()
}
await browser.close()
report.consoleErrors = [...new Set(report.consoleErrors)]
fs.writeFileSync(path.join(OUT, 'report.json'), JSON.stringify(report, null, 2))
console.log('CAPTURE DONE', Object.keys(report.steps).length, 'steps;', report.failures.length, 'failures')
for (const f of report.failures) console.log('FAIL', f)
