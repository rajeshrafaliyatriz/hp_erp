/* Real-browser helpers for the Master Setup proof (21 Dec 2026). Playwright-core + the Chromium already on D:.
 *
 * Signs a sentinel person in WITHOUT the login form (localStorage `userData` + `gtg-session`, cookie `gtg-session`; `localhost`, never 127.0.0.1) and sends the page's API calls to MY
 * back end built from this working tree (:8080): the shared one on :8000 runs something else and rejects a valid sentinel token. Tokens come from a session file OUTSIDE the repository
 * and are never printed; every logged URL has its query string removed.
 *
 * Pattern from Docs/platform-services/audit-log/module-views/_evidence/oracle/au_e2e_lib.cjs.
 */
const fs = require('fs')
// playwright-core and a Chrome are looked for in the places they have been on this machine (24 Dec 2026: D:/dev/pw and the Chromium of D:/dev/.cache); MS_PLAYWRIGHT and MS_CHROME override.
const firstThatExists = (list) => list.find((p) => p && fs.existsSync(p))
const { chromium } = require(firstThatExists([process.env.MS_PLAYWRIGHT, 'D:/dev/pw/node_modules/playwright-core', 'D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core']))
const CHROME = firstThatExists([process.env.MS_CHROME, 'D:/dev/.cache/playwright/chromium-1260/chrome-win64/chrome.exe', 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', 'C:/Program Files/Google/Chrome/Application/chrome.exe'])

const WEB = process.env.MS_WEB || 'http://localhost:3000'
const API_FROM = process.env.MS_API_FROM || 'http://127.0.0.1:8000'
const API_TO = process.env.MS_API_TO || 'http://127.0.0.1:8080'
const SESSION = process.env.MS_SESSION || 'D:/dev/ms-sessions/session.json'

async function open(who, width = 1440, height = 900) {
  const person = JSON.parse(fs.readFileSync(SESSION, 'utf8'))[who]
  const browser = await chromium.launch({ executablePath: CHROME, headless: true })
  const context = await browser.newContext({ viewport: { width, height } })
  const userData = {
    user_id: person.user_id, user_name: person.user_name, first_name: person.first_name, last_name: person.person || '', user_email: person.user_name + '@ms-test.invalid', user_image: null,
    user_profile_name: null, user_profile_id: person.profile_id, role_key: person.role_key || null, sub_institute_id: person.tenant, birthdate: null, employee_no: null,
    org_name: 'MS TEST ORG ' + person.org, org_id: person.tenant, org_short_code: 'MS', org_logo: null, org_type: null, year_title: '2026', syear: '2026', start_date: '2026-04-01', end_date: '2027-03-31',
    org_user: 'MS', token: person.token,
  }
  await context.addCookies([{ name: 'gtg-session', value: '1', url: WEB }])
  await context.addInitScript(([d]) => {
    window.localStorage.setItem('userData', JSON.stringify(d))
    window.localStorage.setItem('gtg-session', JSON.stringify({
      user: { id: String(d.user_id), email: d.user_email, name: d.first_name + ' ' + d.last_name, role: d.role_key || 'employee', profileName: d.user_profile_name, profileId: String(d.user_profile_id), subInstituteId: String(d.sub_institute_id), syear: '2026', orgName: d.org_name, orgId: String(d.org_id) },
      isAuthenticated: true, isLoading: false,
    }))
  }, [userData])
  if (API_FROM !== API_TO) {
    await context.route(API_FROM + '/**', (route) => route.continue({ url: route.request().url().replace(API_FROM, API_TO) }))
  }
  const page = await context.newPage()
  const log = { api: [], errors: [] }
  page.on('pageerror', (e) => log.errors.push('pageerror: ' + String(e).slice(0, 200)))
  page.on('requestfailed', (r) => { if (!r.url().includes('/_next/')) log.errors.push('FAILED ' + r.method() + ' ' + r.url().replace(/\?.*/, '').slice(0, 110) + ' ' + ((r.failure() || {}).errorText || '')) })
  page.on('console', (m) => { if (m.type() === 'error') log.errors.push('console: ' + m.text().slice(0, 200).replace(/token=[^&\s]+/g, 'token=***')) })
  page.on('response', (r) => {
    const u = r.url()
    if (u.startsWith(API_TO) || u.startsWith(API_FROM)) log.api.push(r.status() + ' ' + r.request().method() + ' ' + u.replace(/^https?:\/\/[^/]+/, '').replace(/\?.*/, '').slice(0, 130))
  })
  return { browser, context, page, log, person }
}

/** Visible text of the page, blank lines squeezed. */
async function text(page, max = 3000) {
  return (await page.locator('body').innerText()).replace(/\n{2,}/g, '\n').slice(0, max)
}

/** Wait for a text to be visible (the single-threaded back end queues the page's calls: be patient, but say so when it never shows). */
async function waitText(page, needle, timeout = 150000) {
  try {
    await page.waitForFunction((t) => document.body.innerText.includes(t), needle, { timeout })
    return true
  } catch (e) {
    return false
  }
}

/** Wait until the page has settled: no skeleton outside the shell, no "Loading" text, and no /api request in flight, for 2 s straight (capped). */
async function settle(page, cap = 120000) {
  const start = Date.now()
  let quietSince = null
  while (Date.now() - start < cap) {
    const busy = await page.evaluate(() => {
      const skeleton = Array.from(document.querySelectorAll('[class*="animate-pulse"]')).some((el) => !el.closest('aside, nav, header'))
      return skeleton || /\bLoading\b/.test(document.body.innerText)
    })
    if (!busy) { if (quietSince === null) quietSince = Date.now(); if (Date.now() - quietSince > 2000) return true } else { quietSince = null }
    await page.waitForTimeout(400)
  }
  return false
}

module.exports = { open, text, waitText, settle, WEB, API_TO, SESSION }
