/*
 * Shared helpers of the 26 Dec interviewer smoke (local clone only; the front end on :3080, the back end on :8000).
 * - a browser context signed in as admin or employee through the three things the app needs (localStorage.userData, localStorage['gtg-session'], cookie gtg-session=1), or NOT signed in (guest)
 * - every request is watched: a request to any host other than localhost:3080 / 127.0.0.1:8000 FAILS the run; URLs are logged WITHOUT their query string (the login token travels there)
 * - settle(): wait until no /api call is in flight, no skeleton is showing and no "Loading" text is left, for 2 s
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const SMOKE = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke'
const ORIGIN = 'http://localhost:3080'
const ALLOWED = new Set(['localhost:3080', '127.0.0.1:8000', 'localhost:8000'])
const SHOTS = path.join(SMOKE, 'shots')
fs.mkdirSync(SHOTS, { recursive: true })

const clean = (u) => String(u).split('?')[0].split('#')[0]
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const state = () => JSON.parse(fs.readFileSync(path.join(SMOKE, 'smoke_state.json'), 'utf8'))

async function open(role, viewport) {
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: viewport || { width: 1366, height: 900 } })
  if (role === 'admin' || role === 'employee') {
    const sess = JSON.parse(fs.readFileSync(path.join(SMOKE, `session_${role}.json`), 'utf8'))
    await context.addCookies([{ name: 'gtg-session', value: '1', url: ORIGIN }])
    await context.addInitScript(([userData, gtg]) => {
      try { window.localStorage.setItem('userData', userData); window.localStorage.setItem('gtg-session', gtg) } catch (e) { /* blocked */ }
    }, [JSON.stringify(sess.userData), JSON.stringify(sess.gtgSession)])
  }
  const inflight = new Set()
  const log = { api: [], bad: [], console: [], pageErrors: [], offHost: [] }
  context.on('request', (req) => {
    const u = new URL(req.url())
    if (!ALLOWED.has(u.host) && !req.url().startsWith('data:') && !req.url().startsWith('blob:')) log.offHost.push(`${req.method()} ${u.host}${u.pathname}`)
    if (u.host === '127.0.0.1:8000') inflight.add(req)
  })
  const done = (req) => inflight.delete(req)
  context.on('requestfinished', async (req) => {
    done(req)
    const u = new URL(req.url())
    if (u.host === '127.0.0.1:8000') { const res = await req.response().catch(() => null); log.api.push(`${req.method()} ${clean(req.url())} ${res ? res.status() : '?'}`) }
  })
  context.on('requestfailed', (req) => { done(req); log.bad.push(`${req.method()} ${clean(req.url())} ${req.failure() ? req.failure().errorText : ''}`) })
  const page = await context.newPage()
  page.on('console', (m) => { if (m.type() === 'error') log.console.push(clean(m.text()).slice(0, 220)) })
  page.on('pageerror', (e) => log.pageErrors.push(String(e.message).slice(0, 220)))
  return { browser, context, page, inflight, log }
}

async function settle(page, inflight, capMs = 90000) {
  const start = Date.now()
  let quiet = null
  while (Date.now() - start < capMs) {
    const st = await page.evaluate(() => {
      const skel = Array.from(document.querySelectorAll('[class*="animate-pulse"]')).filter((el) => !el.closest('aside, nav, header')).length
      const loading = /\bLoading\b/.test(document.body ? document.body.innerText : '')
      return { skel, loading }
    }).catch(() => ({ skel: 1, loading: true }))
    if (inflight.size === 0 && st.skel === 0 && !st.loading) {
      if (quiet === null) quiet = Date.now()
      if (Date.now() - quiet >= 2000) return { settled: true, ms: Date.now() - start }
    } else quiet = null
    await sleep(400)
  }
  return { settled: false, ms: Date.now() - start }
}

async function shot(page, name, fullHeight) {
  const file = path.join(SHOTS, name + '.png')
  if (fullHeight) {
    const h = await page.evaluate(() => { let m = document.documentElement.scrollHeight; document.querySelectorAll('*').forEach((el) => { if (el.scrollHeight > m && el.clientHeight > 300) m = el.scrollHeight }); return m }).catch(() => 900)
    const vp = page.viewportSize()
    await page.setViewportSize({ width: vp.width, height: Math.min(Math.max(h + 80, 900), 3000) })
    await sleep(500)
    await page.screenshot({ path: file })
    await page.setViewportSize(vp)
  } else {
    await page.screenshot({ path: file })
  }
  return file
}

const text = (page) => page.evaluate(() => (document.body ? document.body.innerText : '')).catch(() => '')

function report(label, log) {
  console.log(`--- ${label}: api calls ${log.api.length}, failed ${log.bad.length}, console errors ${log.console.length}, page errors ${log.pageErrors.length}, off-host ${log.offHost.length}`)
  const non2xx = log.api.filter((l) => !/ (200|201|204|304)$/.test(l))
  if (non2xx.length) console.log('    non-2xx API answers:', [...new Set(non2xx)].slice(0, 12).join(' | '))
  if (log.bad.length) console.log('    failed requests:', [...new Set(log.bad)].slice(0, 6).join(' | '))
  if (log.console.length) console.log('    console errors:', [...new Set(log.console)].slice(0, 6).join(' | '))
  if (log.pageErrors.length) console.log('    page errors:', [...new Set(log.pageErrors)].slice(0, 6).join(' | '))
  if (log.offHost.length) { console.log('    OFF-HOST REQUESTS (the run FAILS):', [...new Set(log.offHost)].slice(0, 6).join(' | ')); process.exitCode = 3 }
}

module.exports = { open, settle, shot, text, report, sleep, state, ORIGIN, SHOTS, SMOKE }
