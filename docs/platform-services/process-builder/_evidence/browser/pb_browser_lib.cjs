/* Shared helpers for the real-browser pass of the Process Builder (15 Dec 2026). ADAPTED from the Workflows session's wf_browser_lib.cjs (same session injection, same axe and measure helpers).
 * Signs a throwaway sentinel person in WITHOUT the login form (the three things g2gv0 reads before the first navigation: localStorage `userData`, localStorage `gtg-session`,
 * the cookie `gtg-session`; see Docs/platform-services/roles-permissions/_evidence/rp_browser_lib.cjs, which this follows), drives real Chromium, records every console error and
 * every failed or refused request, runs axe-core, and saves screenshots OUTSIDE the repository (binary files stay out of the git history). Tokens come from a session file outside
 * the repository and are never logged.
 */
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const fs = require('fs')
const path = require('path')

const WEB = process.env.PB_WEB || 'http://localhost:3050' // never 127.0.0.1: Next 16 blocks the dev resources for that origin and every authenticated page stays blank
const SHOTS = process.env.PB_SHOTS || 'D:/dev/pb-browser-2026-12-15'
const AXE = 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js'
const SESSION = process.env.PB_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/7dc3d503-9087-4296-a357-0570d9c09f52/scratchpad/pb_session.json'
const ROLE = { a_admin: 'administrator', b_admin: 'administrator', a_hr: 'hr_manager', a_head: 'department_head', a_emp1: 'employee', a_emp2: 'employee', a_viewer: 'employee', a_plain: 'employee', b_emp: 'employee' }

fs.mkdirSync(SHOTS, { recursive: true })

const session = () => JSON.parse(fs.readFileSync(SESSION, 'utf-8'))
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

async function launch() {
  return chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
}

/** A browser context that is already signed in as `who` (a key of the session file), at the given width. Returns the page and the lists of what went wrong. */
async function signedIn(browser, who, width = 1440, height = 900) {
  const person = session()[who]
  if (!person) throw new Error('no such person in the session file: ' + who)
  const context = await browser.newContext({ viewport: { width, height } })
  const role = ROLE[who] || 'employee'
  const userData = {
    user_id: person.user_id, user_name: person.user_name, first_name: person.first_name, last_name: 'PBTest', user_email: person.user_name + '@pb-test.invalid', user_image: null,
    user_profile_name: role, user_profile_id: person.profile_id, role_key: role,
    sub_institute_id: person.tenant, birthdate: null, employee_no: null, org_name: 'PB TEST ORG ' + (person.tenant === 99401 ? 'A' : 'B'), org_id: person.tenant, org_short_code: 'PB', org_logo: null,
    org_type: null, year_title: '2025-2026', syear: '2025', start_date: '2025-04-01', end_date: '2027-03-31', org_user: 'PB', token: person.token,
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
  // The front end's .env points at port 8000, a single-threaded server that other sessions' browsers keep busy; this pass sends the same requests to MY server on 8050 (same code, same dev database).
  if (!process.env.PB_API_KEEP) {
    await context.route(/^http:\/\/127\.0\.0\.1:8000\//, (route) => route.continue({ url: route.request().url().replace('127.0.0.1:8000', '127.0.0.1:' + (process.env.PB_API_PORT || '8050')) }))
  }
  const page = await context.newPage()
  const problems = { console: [], page: [], requests: [] }
  page.on('pageerror', (e) => problems.page.push(String(e).slice(0, 240)))
  page.on('console', (m) => { if (m.type() === 'error') problems.console.push(m.text().slice(0, 240).replace(/token=[^&\s]+/g, 'token=***')) })
  page.on('response', (r) => {
    const status = r.status()
    if (status >= 400 && /\/api\//.test(r.url())) problems.requests.push(`${status} ${r.request().method()} ${r.url().replace(/^https?:\/\/[^/]+/, '').replace(/token=[^&\s]+/g, 'token=***').slice(0, 140)}`)
  })
  page.on('requestfailed', (r) => { const why = (r.failure() || {}).errorText || ''; if (/\/api\//.test(r.url()) && !/ERR_ABORTED/.test(why)) problems.requests.push(`FAILED ${why} ${r.method()} ${r.url().replace(/^https?:\/\/[^/]+/, '').slice(0, 140)}`) }) // an aborted request is the page being left, not a fault
  return { context, page, problems, who, width }
}

/** Go to a path and wait until the real content is there (Next compiles a page the first time it is asked for, which can take a minute). */
async function open(page, route, readySelector, timeout = 120000) {
  await page.goto(WEB + route, { waitUntil: 'domcontentloaded', timeout })
  if (readySelector) await page.waitForSelector(readySelector, { timeout })
  await page.waitForLoadState('networkidle', { timeout: 30000 }).catch(() => {})
}

async function shot(page, name, width) {
  const file = path.join(SHOTS, `${name}-${width}.png`)
  await page.screenshot({ path: file, fullPage: true })
  return file
}

/** axe-core on the page as it stands. Returns the violations in a short form. */
async function axe(page) {
  await page.addScriptTag({ path: AXE })
  const result = await page.evaluate(async () => {
    const r = await window.axe.run(document, { resultTypes: ['violations'] })
    return r.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.length, first: (v.nodes[0] && v.nodes[0].target && v.nodes[0].target.join(' ')) || '' }))
  })
  return result
}

/** The page's own measurements that a class-name test cannot make: every control that is smaller than 40 px in either direction, and horizontal scroll. */
async function measure(page) {
  return page.evaluate(() => {
    const small = []
    for (const el of document.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, [role=tab], [role=menuitem], [role=switch], [role=checkbox]')) {
      const r = el.getBoundingClientRect()
      if (r.width === 0 || r.height === 0) continue
      if (r.height < 40 || r.width < 40) {
        const label = (el.getAttribute('aria-label') || el.textContent || el.getAttribute('placeholder') || el.tagName).trim().slice(0, 40)
        small.push(`${Math.round(r.width)}x${Math.round(r.height)} ${el.tagName.toLowerCase()} "${label}"`)
      }
    }
    return { smallTargets: small.slice(0, 60), smallCount: small.length, horizontalScroll: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1, scrollWidth: document.documentElement.scrollWidth, clientWidth: document.documentElement.clientWidth }
  })
}

module.exports = { launch, signedIn, open, shot, axe, measure, sleep, session, WEB, SHOTS, fs, path }
