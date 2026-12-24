/* Real-browser helpers for the module-view end-to-end run (21 Dec 2026). Playwright-core + the Chromium already on D:.
 *
 * Signs a sentinel person in WITHOUT the login form exactly as the earlier audit session did (localStorage `userData` + `gtg-session`, cookie `gtg-session`; `localhost`, never 127.0.0.1),
 * and sends the page's API calls to MY back end built from this working tree (the shared one on :8000 runs something else: it rejects a valid sentinel token). Tokens come from a session
 * file outside the repository and are never printed.
 */
const fs = require('fs')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const WEB = process.env.AU_WEB || 'http://localhost:3000'
const API_FROM = process.env.AU_API_FROM || 'http://127.0.0.1:8000'
const API_TO = process.env.AU_API_TO || 'http://127.0.0.1:8010'
const ROLE = { a_auditor: 'auditor', a_admin: 'administrator', a_employee: 'employee', b_admin: 'administrator' }

async function open(sessionFile, who, width = 1440, height = 900) {
  const person = JSON.parse(fs.readFileSync(sessionFile, 'utf8'))[who]
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width, height } })
  const userData = {
    user_id: person.user_id, user_name: person.user_name, first_name: person.first_name, last_name: person.last_name, user_email: person.user_name + '@au-test.invalid', user_image: null,
    user_profile_name: null, user_profile_id: person.profile_id, role_key: ROLE[who] ?? null, sub_institute_id: person.tenant, birthdate: null, employee_no: null,
    org_name: 'AU TEST ORG', org_id: person.tenant, org_short_code: 'AU', org_logo: null, org_type: null, year_title: '2026', syear: '2026', start_date: '2026-04-01', end_date: '2027-03-31',
    org_user: 'AU', token: person.token,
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
  const log = { api: [], errors: [], requests: [] }
  page.on('pageerror', (e) => log.errors.push('pageerror: ' + String(e).slice(0, 200)))
  page.on('requestfailed', (r) => { if (!r.url().includes('/_next/')) log.errors.push('FAILED ' + r.method() + ' ' + r.url().replace(/\?.*/, '').slice(0, 110) + ' ' + ((r.failure() || {}).errorText || '')) })
  page.on('console', (m) => { if (m.type() === 'error') log.errors.push('console: ' + m.text().slice(0, 200).replace(/token=[^&\s]+/g, 'token=***')) })
  page.on('request', (r) => { const u = r.url(); if (!u.includes('/_next/') && !u.startsWith('data:') && !u.includes('fonts.')) log.requests.push(r.method() + ' ' + u.replace(/\?.*/, '').slice(0, 110)) })
  page.on('response', (r) => {
    const u = r.url()
    if (u.startsWith(API_TO) || u.startsWith(API_FROM)) log.api.push(r.status() + ' ' + r.request().method() + ' ' + u.replace(/^https?:\/\/[^/]+/, '').replace(/([?&](token|password)=)[^&]+/g, '$1***').slice(0, 130))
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

module.exports = { open, text, waitText, WEB, API_TO }
