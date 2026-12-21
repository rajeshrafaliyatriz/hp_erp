/*
 * Talent Management browser baseline / re-check.
 *   node shoot.cjs <admin|employee> <label> [route-key ...]
 * Reads the signed-in session from SESSION_DIR/session_<role>.json (never stored in the repo), injects the three things the app needs
 * (localStorage.userData, localStorage['gtg-session'], cookie gtg-session=1) BEFORE the first navigation, then for each Talent route:
 * waits until the page has really settled (no in-flight /api calls, no skeleton, no "Loading") and writes a screenshot + a sanitized
 * network/console summary. Any request that leaves localhost FAILS the run (a token must never reach another host).
 * Token-bearing URLs are never logged: every URL goes through clean() (query string dropped).
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const SESSION_DIR = process.env.SESSION_DIR || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad'
const OUT_ROOT = process.env.OUT_DIR || path.join(__dirname, '..', '2026-12-21')
const ORIGIN = 'http://localhost:3000'
const ALLOWED_HOSTS = new Set(['localhost:3000', '127.0.0.1:8000', 'localhost:8000'])
// profile photos live on a public CDN: an IMAGE request (no token, no API) to it is recorded as 'images', anything else off-localhost still fails the run
const IMAGE_HOSTS = new Set(['s3-triz.fra1.digitaloceanspaces.com'])

const ROUTES = {
  dashboard: '/module/talent-management/talent-dashboard',
  recruitment: '/module/talent-management/recruitment',
  onboarding: '/module/talent-management/onboarding',
  performance: '/module/talent-management/performance-reviews-and-appraisals',
  compensation: '/module/talent-management/compensation',
  mobility: '/module/talent-management/mobility-and-succession',
  offboarding: '/module/talent-management/offboarding',
  administration: '/module/talent-management/administration',
}

const clean = (u) => String(u).split('?')[0].split('#')[0]
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

async function settle(page, inflight, capMs) {
  const start = Date.now()
  let quietSince = null
  while (Date.now() - start < capMs) {
    const state = await page.evaluate(() => {
      const skel = Array.from(document.querySelectorAll('[class*="animate-pulse"]')).filter((el) => !el.closest('aside, nav, header')).length
      const loading = /\bLoading\b/.test(document.body ? document.body.innerText : '')
      return { skel, loading }
    }).catch(() => ({ skel: 1, loading: true }))
    const busy = inflight.size > 0 || state.skel > 0 || state.loading
    if (!busy) {
      if (quietSince === null) quietSince = Date.now()
      if (Date.now() - quietSince >= 2000) return { settled: true, ms: Date.now() - start }
    } else quietSince = null
    await sleep(400)
  }
  return { settled: false, ms: Date.now() - start }
}

async function main() {
  const role = process.argv[2]
  const label = process.argv[3] || 'run'
  const keys = process.argv.slice(4).length ? process.argv.slice(4) : Object.keys(ROUTES)
  if (!['admin', 'employee'].includes(role)) throw new Error('role must be admin|employee')

  const sess = JSON.parse(fs.readFileSync(path.join(SESSION_DIR, `session_${role}.json`), 'utf8'))
  const outDir = path.join(OUT_ROOT, label, role)
  fs.mkdirSync(outDir, { recursive: true })

  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  await context.addCookies([{ name: 'gtg-session', value: '1', url: ORIGIN }])
  await context.addInitScript(([userData, gtg]) => {
    try {
      window.localStorage.setItem('userData', userData)
      window.localStorage.setItem('gtg-session', gtg)
    } catch (e) { /* storage blocked: the run will show signed-out and say so */ }
  }, [JSON.stringify(sess.userData), JSON.stringify(sess.gtgSession)])

  const inflight = new Set()
  let perPage = null
  const foreign = []
  const images = new Set()
  context.on('request', (r) => {
    const u = new URL(r.url())
    if (!ALLOWED_HOSTS.has(u.host) && u.protocol.startsWith('http')) {
      if (r.resourceType() === 'image' && IMAGE_HOSTS.has(u.host)) images.add(u.host)
      else foreign.push(clean(r.url()))
    }
    if (u.pathname.startsWith('/api/') || u.host === '127.0.0.1:8000') inflight.add(r)
  })
  const done = (r) => inflight.delete(r)
  context.on('requestfinished', done)
  context.on('requestfailed', (r) => { inflight.delete(r); if (perPage) perPage.failed.push(`${r.method()} ${clean(r.url())} ${r.failure() && r.failure().errorText}`) })
  context.on('response', (res) => {
    if (perPage && res.status() >= 400) perPage.http.push(`${res.status()} ${res.request().method()} ${clean(res.url())}`)
  })

  const page = await context.newPage()
  page.on('console', (m) => { if (perPage && m.type() === 'error') perPage.console.push(m.text().slice(0, 300).replace(/token=[^&\s]+/g, 'token=…')) })
  page.on('pageerror', (e) => { if (perPage) perPage.pageErrors.push(String(e.message).slice(0, 300)) })

  const summary = { role, label, at: new Date().toISOString(), pages: {} }
  for (const k of keys) {
    if (!ROUTES[k]) { console.log('unknown route key', k); continue }
    perPage = { url: ROUTES[k], failed: [], http: [], console: [], pageErrors: [] }
    const t0 = Date.now()
    try {
      await page.goto(ORIGIN + ROUTES[k], { waitUntil: 'domcontentloaded', timeout: 120000 })
    } catch (e) { perPage.gotoError = String(e.message).slice(0, 200) }
    const s = await settle(page, inflight, 300000)
    perPage.settled = s.settled
    perPage.settleMs = s.ms
    perPage.finalPath = new URL(page.url()).pathname
    perPage.h1 = await page.evaluate(() => { const h = document.querySelector('main h1, h1'); return h ? h.innerText.trim().slice(0, 120) : null }).catch(() => null)
    perPage.bodyChars = await page.evaluate(() => (document.body ? document.body.innerText.length : 0)).catch(() => 0)
    perPage.tabs = await page.evaluate(() => Array.from(document.querySelectorAll('[role="tab"]')).map((t) => t.innerText.trim()).filter(Boolean).slice(0, 20)).catch(() => [])
    perPage.buttons = await page.evaluate(() => Array.from(document.querySelectorAll('main button')).map((b) => (b.innerText || b.getAttribute('aria-label') || '').trim()).filter(Boolean).slice(0, 40)).catch(() => [])
    // full-height screenshot: the shell scrolls inside an inner container, so grow the viewport to the largest scrollable height
    const h = await page.evaluate(() => Math.max(...Array.from(document.querySelectorAll('*')).map((el) => el.scrollHeight || 0), document.documentElement.scrollHeight)).catch(() => 900)
    const height = Math.min(Math.max(900, h + 60), 3200)
    await page.setViewportSize({ width: 1280, height })
    await sleep(500)
    await page.screenshot({ path: path.join(outDir, `${k}.png`) })
    await page.setViewportSize({ width: 1280, height: 900 })
    perPage.totalMs = Date.now() - t0
    summary.pages[k] = perPage
    console.log(`${role}/${k}: settled=${perPage.settled} in ${perPage.settleMs}ms path=${perPage.finalPath} h1=${JSON.stringify(perPage.h1)} http>=400=${perPage.http.length} console.error=${perPage.console.length}`)
  }
  summary.foreignRequests = Array.from(new Set(foreign))
  summary.imageHostsOnly = Array.from(images)
  fs.writeFileSync(path.join(outDir, 'summary.json'), JSON.stringify(summary, null, 2))
  await browser.close()
  if (summary.foreignRequests.length) { console.log('FAIL: requests left localhost:', summary.foreignRequests.join(', ')); process.exit(3) }
  console.log('done ->', outDir)
}

main().catch((e) => { console.error('RUN ERROR', e.message); process.exit(1) })
