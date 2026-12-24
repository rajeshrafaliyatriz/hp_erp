/* Shared helpers for the real-browser pass of the Shift / Attendance / Schedule merge, Track B (22 Dec 2026).
 * Follows Docs/platform-services/workflows-schedules/_evidence/browser/wf_browser_lib.cjs: a sentinel person is signed in WITHOUT the login form
 * (localStorage `userData`, localStorage `gtg-session`, the cookie `gtg-session`), real Chromium, every console error and refused request recorded,
 * screenshots saved under _evidence/screens/ with the prefix ss_. Tokens come from a session file OUTSIDE the repository and are never logged.
 * The front end runs from a copy on port 3090 (the shared :3000 is busy); its .env points the API at 8000, so those requests are sent to 8090.
 */
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const fs = require('fs')
const path = require('path')

const WEB = process.env.SS_WEB || 'http://localhost:3090' // never 127.0.0.1: Next 16 blocks the dev resources for that origin and every authenticated page stays blank
const API = process.env.SS_API || 'http://127.0.0.1:8090'
const SHOTS = process.env.SS_SHOTS || 'C:/Users/MILAN/Downloads/hp_erp/Docs/platform-services/shift-schedule/_evidence/screens'
const SESSION = process.env.SS_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/18313b05-1cb8-41a3-9216-a538fe425692/scratchpad/ss_b_session.json'
const AXE = 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js'

fs.mkdirSync(SHOTS, { recursive: true })

const session = () => JSON.parse(fs.readFileSync(SESSION, 'utf-8'))
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

async function launch() {
  return chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
}

/** A browser context already signed in as `who` (a key of the session file), at the given width. */
async function signedIn(browser, who, width = 1440, height = 900) {
  const person = session()[who]
  if (!person) throw new Error('no such person in the session file: ' + who)
  const context = await browser.newContext({ viewport: { width, height } })
  const userData = {
    user_id: person.user_id, user_name: person.user_name || who, first_name: person.first_name || who, last_name: 'SsTest', user_email: (person.user_name || who) + '@ss-test.invalid', user_image: null,
    user_profile_name: person.role, user_profile_id: person.profile_id, role_key: person.role,
    sub_institute_id: person.org, birthdate: null, employee_no: null, org_name: 'SS TEST ORG ' + person.org, org_id: person.org, org_short_code: 'SS', org_logo: null,
    org_type: null, year_title: '2026', syear: '2026', start_date: '2026-04-01', end_date: '2027-03-31', org_user: 'SS', token: person.token,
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
  await context.route(/^http:\/\/127\.0\.0\.1:8000\//, (route) => route.continue({ url: route.request().url().replace('127.0.0.1:8000', '127.0.0.1:8090') }))
  const page = await context.newPage()
  const problems = { console: [], page: [], requests: [] }
  page.on('pageerror', (e) => problems.page.push(String(e).slice(0, 240)))
  page.on('console', (m) => { if (m.type() === 'error') problems.console.push(m.text().slice(0, 240).replace(/token=[^&\s]+/g, 'token=***')) })
  page.on('response', (r) => {
    const status = r.status()
    // A server fault anywhere (not only under /api/) is worth knowing: a 500 the console reports with no address is one of these.
    if (status >= 500 && !/\/api\//.test(r.url())) problems.requests.push(`${status} ${r.request().method()} ${r.url().replace(/^https?:\/\/[^/]+/, '').replace(/token=[^&\s]+/g, 'token=***').slice(0, 140)}`)
    if (status >= 400 && /\/api\//.test(r.url())) problems.requests.push(`${status} ${r.request().method()} ${r.url().replace(/^https?:\/\/[^/]+/, '').replace(/token=[^&\s]+/g, 'token=***').slice(0, 140)}`)
  })
  return { context, page, problems, who, width }
}

/** Go to a path and wait until the real content is there (Next compiles a page the first time it is asked for, which can take a minute). */
async function open(page, route, readySelector, timeout = 180000) {
  await page.goto(WEB + route, { waitUntil: 'domcontentloaded', timeout })
  if (readySelector) await page.waitForSelector(readySelector, { timeout })
  await page.waitForLoadState('networkidle', { timeout: 30000 }).catch(() => {})
}

async function shot(page, name, width, fullPage = true) {
  const file = path.join(SHOTS, `ss_${name}_${width}.png`)
  await page.screenshot({ path: file, fullPage })
  return file
}

async function axe(page) {
  await page.addScriptTag({ path: AXE })
  return page.evaluate(async () => {
    const r = await window.axe.run(document, { resultTypes: ['violations'] })
    return r.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.length, first: (v.nodes[0] && v.nodes[0].target && v.nodes[0].target.join(' ')) || '' }))
  })
}

/** Horizontal scroll and the controls smaller than 24px (WCAG 2.2 minimum target), for the page as it stands. */
async function measure(page) {
  return page.evaluate(() => {
    const small = []
    for (const el of document.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, [role=tab], [role=radio], [role=switch], [role=checkbox]')) {
      const r = el.getBoundingClientRect()
      if (r.width === 0 || r.height === 0) continue
      if (r.height < 24 || r.width < 24) small.push(`${Math.round(r.width)}x${Math.round(r.height)} ${el.tagName.toLowerCase()} "${(el.getAttribute('aria-label') || el.textContent || el.tagName).trim().slice(0, 40)}"`)
    }
    return { smallCount: small.length, small: small.slice(0, 20), horizontalScroll: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1, scrollWidth: document.documentElement.scrollWidth, clientWidth: document.documentElement.clientWidth }
  })
}

/** Direct API call as `who` (for set-up and for reading back what the screen did). */
async function api(who, method, p, body) {
  const person = session()[who]
  const sep = p.includes('?') ? '&' : '?'
  const res = await fetch(API + p + sep + 'sub_institute_id=' + person.org, {
    method, headers: { Authorization: 'Bearer ' + person.token, Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined,
  })
  return { status: res.status, json: await res.json().catch(() => null) }
}

module.exports = { launch, signedIn, open, shot, axe, measure, sleep, session, api, WEB, API, SHOTS, fs, path }
