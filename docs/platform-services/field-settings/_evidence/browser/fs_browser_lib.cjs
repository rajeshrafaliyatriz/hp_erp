/* Shared helpers for the real-browser passes of Field Settings (15 Dec 2026). ADAPTED from the Process Builder / Workflows / Roles sessions' *_browser_lib.cjs (same session injection).
 * Signs a throwaway sentinel person in WITHOUT the login form (the three things g2gv0 reads before the first navigation: localStorage `userData`, localStorage `gtg-session`, the cookie
 * `gtg-session`), drives real Chromium, records every console error and failed request, runs axe-core, and saves screenshots OUTSIDE the repository. Tokens come from a session file
 * outside the repository and are never logged.
 *
 * The front end: this pass reuses a `next dev` already running in the g2gv0 folder (a second one in the same folder is refused by Next), by default http://localhost:3050 (never
 * 127.0.0.1: Next 16 blocks the dev resources for that origin and every authenticated page stays blank). The browser sends the app's API calls (127.0.0.1:8000 in the front end's
 * .env) to MY back end on 127.0.0.1:8060 (same code, same dev database).
 */
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const fs = require('fs')
const path = require('path')

const WEB = process.env.FS_WEB || 'http://localhost:3050'
const API_FROM = 'http://127.0.0.1:8000'
const API_TO = process.env.FS_API || 'http://127.0.0.1:8060'
const SHOTS = process.env.FS_SHOTS || 'D:/dev/fs-browser-2026-12-15'
const AXE = 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js'
const SESSION = process.env.FS_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/e574c161-81d1-4901-af55-49188f59cdd2/scratchpad/fs_session.json'
const ROLE = { a_admin: 'administrator', a_group: 'administrator', a_po: 'administrator', a_hr: 'hr_manager', a_emp: 'employee', b_admin: 'administrator', b_emp: 'employee', c_admin: 'administrator', c_emp: 'employee', ab_admin: 'administrator', ab_emp: 'employee' }
const ORG_NAME = { 99501: 'FS TEST ORG A', 99502: 'FS TEST ORG B', 99503: 'FS TEST ORG C', 99504: 'FS TEST BRANCH OF A' }

fs.mkdirSync(SHOTS, { recursive: true })

const session = () => JSON.parse(fs.readFileSync(SESSION, 'utf-8'))
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

async function launch() {
  return chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
}

/** A browser context already signed in as `who` (a key of the session file), at the given width. Returns the page and the lists of what went wrong, plus every /api/ call made. */
async function signedIn(browser, who, width = 1440, height = 900) {
  const person = session()[who]
  if (!person) throw new Error('no such person in the session file: ' + who)
  const context = await browser.newContext({ viewport: { width, height } })
  const role = ROLE[who] || 'employee'
  const userData = {
    user_id: person.user_id, user_name: person.user_name, first_name: person.first_name, last_name: 'FSTest', user_email: person.user_name + '@fs-test.invalid', user_image: null,
    user_profile_name: role, user_profile_id: person.profile_id, role_key: role,
    sub_institute_id: person.tenant, birthdate: null, employee_no: null, org_name: ORG_NAME[person.tenant] || 'FS TEST ORG', org_id: person.tenant, org_short_code: 'FS', org_logo: null,
    org_type: null, year_title: '2026', syear: '2026', start_date: '2026-04-01', end_date: '2027-03-31', org_user: 'FS', token: person.token,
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
  if (!process.env.FS_API_KEEP) {
    await context.route(new RegExp('^' + API_FROM.replace(/[.*+?^${}()|[\]\\\/]/g, '\\$&') + '/'), (route) => route.continue({ url: route.request().url().replace(API_FROM, API_TO) }))
  }
  const page = await context.newPage()
  const problems = { console: [], page: [], requests: [], calls: [] }
  const clean = (u) => u.replace(/^https?:\/\/[^/]+/, '').replace(/token=[^&\s]+/g, 'token=***').slice(0, 160)
  page.on('pageerror', (e) => problems.page.push(String(e).slice(0, 240)))
  page.on('console', (m) => { if (m.type() === 'error') problems.console.push(m.text().slice(0, 240).replace(/token=[^&\s]+/g, 'token=***')) })
  page.on('request', (r) => { if (/\/api\//.test(r.url())) problems.calls.push(`${r.method()} ${clean(r.url())}`) })
  page.on('response', (r) => { const s = r.status(); if (s >= 400 && /\/api\//.test(r.url())) problems.requests.push(`${s} ${r.request().method()} ${clean(r.url())}`) })
  page.on('requestfailed', (r) => { const why = (r.failure() || {}).errorText || ''; if (/\/api\//.test(r.url()) && !/ERR_ABORTED/.test(why)) problems.requests.push(`FAILED ${why} ${r.method()} ${clean(r.url())}`) })
  return { context, page, problems, who, width }
}

/** Go to a path and wait until the real content is there (Next compiles a page the first time it is asked for, which can take a minute). */
async function open(page, route, readySelector, timeout = 120000) {
  await page.goto(WEB + route, { waitUntil: 'domcontentloaded', timeout })
  if (readySelector) await page.waitForSelector(readySelector, { timeout })
  await settle(page)
}

/** Settled = no /api/ request in flight, no skeleton (animate-pulse) outside the chrome, no "Loading" text, for 2 s in a row (cap 90 s). */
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

/** Controls smaller than 24 px (WCAG 2.2 target size) and horizontal scroll. */
async function measure(page) {
  return page.evaluate(() => {
    const small = []
    for (const el of document.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, [role=tab], [role=menuitem], [role=switch], [role=checkbox]')) {
      const r = el.getBoundingClientRect()
      if (r.width === 0 || r.height === 0) continue
      if (r.height < 24 || r.width < 24) small.push(`${Math.round(r.width)}x${Math.round(r.height)} ${el.tagName.toLowerCase()} "${(el.getAttribute('aria-label') || el.textContent || el.getAttribute('placeholder') || el.tagName).trim().slice(0, 40)}"`)
    }
    return { smallTargets24: small.slice(0, 40), smallCount: small.length, horizontalScroll: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1 }
  })
}

module.exports = { launch, signedIn, open, settle, shot, axe, measure, sleep, session, WEB, SHOTS, fs, path }
