/* Shared helpers for the real-browser passes of Support Projects (15 Dec 2026). ADAPTED from the Field Settings / Process Builder sessions' *_browser_lib.cjs (same session injection).
 * Signs a throwaway sentinel person in WITHOUT the login form (the three things g2gv0 reads before the first navigation: localStorage `userData`, localStorage `gtg-session`, the cookie
 * `gtg-session`), drives real Chromium, records every console error and failed request, runs axe-core, and saves screenshots OUTSIDE the repository. Tokens come from a session file
 * outside the repository and are never logged.
 *
 * The front end: this pass reuses the `next dev` already running in the g2gv0 folder (a second one in the same folder is refused by Next), by default http://localhost:3050 (never
 * 127.0.0.1: Next 16 blocks the dev resources for that origin and every authenticated page stays blank). The browser sends the app's API calls (127.0.0.1:8000 in the front end's
 * .env) to MY back end on 127.0.0.1:8070 (same code, same dev database).
 *
 * Differences from the Field Settings library: my sentinel organisations are 99601-99603 on school year "2025"; every /api/ call is recorded with its method, path, body and
 * response so a drag can be turned into a characterisation test; the browser time zone can be chosen per context (date-only correctness is proved in two zones).
 */
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const fs = require('fs')
const path = require('path')

const WEB = process.env.SP_WEB || 'http://localhost:3050'
const API_FROM = 'http://127.0.0.1:8000'
const API_TO = process.env.SP_API || 'http://127.0.0.1:8070'
const SHOTS = process.env.SP_SHOTS || 'D:/dev/sp-browser-2026-12-15'
const AXE = 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js'
const SESSION = process.env.SP_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad/sp_session.json'
const ROLE = { a_admin: 'administrator', a_lead: 'department_head', a_agent1: 'employee', a_agent2: 'employee', a_sales: 'employee', a_dev: 'employee', a_plain: 'employee', b_admin: 'administrator', b_lead: 'department_head', b_agent: 'employee', b_eng: 'employee', c_admin: 'administrator', c_emp1: 'employee', c_emp2: 'employee' }
const ORG_NAME = { 99601: 'SP TEST ORG A', 99602: 'SP TEST ORG B', 99603: 'SP TEST ORG C' }

fs.mkdirSync(SHOTS, { recursive: true })

const session = () => JSON.parse(fs.readFileSync(SESSION, 'utf-8'))
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

async function launch() {
  return chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
}

const redact = (s) => String(s == null ? '' : s).replace(/("?token"?\s*[:=]\s*"?)[^"&\s,}]+/gi, '$1***').replace(/Bearer\s+[A-Za-z0-9|._-]+/g, 'Bearer ***')

/** A browser context already signed in as `who` (a key of the session file), at the given width and in the given time zone. Returns the page and the lists of what went wrong, plus every /api/ call made. */
async function signedIn(browser, who, width = 1440, height = 900, timezoneId = 'Asia/Kolkata') {
  const person = session()[who]
  if (!person) throw new Error('no such person in the session file: ' + who)
  const context = await browser.newContext({ viewport: { width, height }, timezoneId, locale: 'en-IN' })
  const role = ROLE[who] || 'employee'
  const userData = {
    user_id: person.user_id, user_name: person.user_name, first_name: person.first_name, last_name: 'SPTest', user_email: person.user_name + '@sp-test.invalid', user_image: null,
    user_profile_name: role, user_profile_id: person.profile_id, role_key: role,
    sub_institute_id: person.tenant, birthdate: null, employee_no: null, org_name: ORG_NAME[person.tenant] || 'SP TEST ORG', org_id: person.tenant, org_short_code: 'SP', org_logo: null,
    org_type: null, year_title: '2025', syear: '2025', start_date: '2025-04-01', end_date: '2027-03-31', org_user: 'SP', token: person.token,
  }
  await context.addCookies([{ name: 'gtg-session', value: '1', url: WEB }])
  await context.addInitScript(([data]) => {
    window.localStorage.setItem('userData', JSON.stringify(data))
    window.localStorage.setItem('gtg-session', JSON.stringify({
      user: { id: String(data.user_id), email: data.user_email, name: data.first_name + ' ' + data.last_name, role: data.role_key || 'employee', profileName: data.user_profile_name, profileId: String(data.user_profile_id), subInstituteId: String(data.sub_institute_id) },
      isAuthenticated: true,
      isLoading: false,
    }))
  }, [userData])
  // NOTHING MAY LEAVE THIS MACHINE (the owner's rule: nothing sends email, SMS or any message). The product's own "Create task" form posts every new task to an OUTSIDE automation host
  // (https://n8n.triz.co.in/webhook-test/task-assigned, found 16 Dec 2026): every http(s) request whose host is not this machine is aborted here, and listed in `problems.blocked` so that
  // a run can SHOW that the block fired. Registered before the API rewrite below, because Playwright asks the most recently registered route first and the rewrite only matches API_FROM.
  const blocked = []
  const LOCAL_HOSTS = new Set(['localhost', '127.0.0.1', '[::1]', '::1'])
  await context.route((url) => /^https?:$/.test(url.protocol) && !LOCAL_HOSTS.has(url.hostname), (route) => {
    const u = new URL(route.request().url())
    blocked.push({ method: route.request().method(), host: u.hostname, path: u.pathname.slice(0, 80), at: new Date().toISOString() })
    return route.abort('blockedbyclient')
  })
  if (!process.env.SP_API_KEEP) {
    await context.route(new RegExp('^' + API_FROM.replace(/[.*+?^${}()|[\]\\\/]/g, '\\$&') + '/'), (route) => route.continue({ url: route.request().url().replace(API_FROM, API_TO) }))
  }
  const page = await context.newPage()
  const problems = { console: [], page: [], requests: [], calls: [], writes: [], blocked }
  const clean = (u) => redact(u.replace(/^https?:\/\/[^/]+/, '')).slice(0, 200)
  page.on('pageerror', (e) => problems.page.push(String(e).slice(0, 240)))
  page.on('console', (m) => { if (m.type() === 'error' && !/ERR_BLOCKED_BY_CLIENT/.test(m.text())) problems.console.push(redact(m.text()).slice(0, 240)) })
  page.on('request', (r) => {
    if (!/\/api\//.test(r.url())) return
    problems.calls.push(`${r.method()} ${clean(r.url())}`)
    if (r.method() !== 'GET') problems.writes.push({ method: r.method(), url: clean(r.url()), body: redact(r.postData() || '').slice(0, 1200), at: new Date().toISOString() })
  })
  page.on('response', async (r) => {
    const s = r.status()
    if (/\/api\//.test(r.url()) && r.request().method() !== 'GET') {
      const w = problems.writes.find((x) => !x.status && x.url === clean(r.url()) && x.method === r.request().method())
      if (w) { w.status = s; try { w.response = redact(await r.text()).slice(0, 1200) } catch (e) { w.response = '(unreadable)' } }
    }
    if (s >= 400 && /\/api\//.test(r.url())) problems.requests.push(`${s} ${r.request().method()} ${clean(r.url())}`)
  })
  page.on('requestfailed', (r) => { const why = (r.failure() || {}).errorText || ''; if (/\/api\//.test(r.url()) && !/ERR_ABORTED/.test(why)) problems.requests.push(`FAILED ${why} ${r.method()} ${clean(r.url())}`) })
  return { context, page, problems, who, width, timezoneId }
}

/** Go to a path and wait until the real content is there (Next compiles a page the first time it is asked for, which can take a minute). */
async function open(page, route, readySelector, timeout = 120000) {
  await page.goto(WEB + route, { waitUntil: 'domcontentloaded', timeout })
  if (readySelector) await page.waitForSelector(readySelector, { timeout })
  await settle(page)
}

/** Settled = no skeleton (animate-pulse) outside the chrome and no "Loading" text for 2 s in a row (cap 90 s). */
async function settle(page, cap = 90000) {
  const start = Date.now()
  let quietSince = null
  while (Date.now() - start < cap) {
    const busy = await page.evaluate(() => {
      const skeleton = [...document.querySelectorAll('[class*="animate-pulse"]')].some((el) => !el.closest('aside, nav, header'))
      const loading = /\bLoading\b/.test(document.body.innerText || '')
      return skeleton || loading
    }).catch(() => true)
    if (!busy) { quietSince ??= Date.now(); if (Date.now() - quietSince >= 2000) return true } else { quietSince = null }
    await sleep(400)
  }
  return false
}

async function shot(page, name, width) {
  const file = path.join(SHOTS, `${name}-${width}.png`)
  await page.screenshot({ path: file, fullPage: false })
  return file
}

/** axe-core on the page as it stands. */
async function axe(page) {
  await page.addScriptTag({ path: AXE })
  return page.evaluate(async () => {
    const r = await window.axe.run(document, { resultTypes: ['violations'] })
    return r.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.length, first: (v.nodes[0] && v.nodes[0].target && v.nodes[0].target.join(' ')) || '' }))
  })
}

/** A REAL pointer drag: down, a few intermediate moves, up (FullCalendar and any drag library need intermediate pointer events, not a teleport). */
async function drag(page, from, to, steps = 14) {
  await page.mouse.move(from.x, from.y)
  await page.mouse.down()
  await sleep(120)
  for (let i = 1; i <= steps; i++) {
    await page.mouse.move(from.x + ((to.x - from.x) * i) / steps, from.y + ((to.y - from.y) * i) / steps)
    await sleep(25)
  }
  await sleep(150)
  await page.mouse.up()
}

const centre = async (locator) => { const b = await locator.boundingBox(); if (!b) throw new Error('element has no box'); return { x: b.x + b.width / 2, y: b.y + b.height / 2, box: b } }

module.exports = { launch, signedIn, open, settle, shot, axe, drag, centre, redact, sleep, session, WEB, SHOTS, fs, path }
