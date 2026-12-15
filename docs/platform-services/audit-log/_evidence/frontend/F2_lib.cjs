/* F2 browser library (Audit Log session, 15 Dec 2026). Signs a throwaway test person in WITHOUT the login form (localStorage `userData`, localStorage `gtg-session`, cookie
 * `gtg-session`), as _evidence/screens/au_browser.cjs does. Tokens come from a session file OUTSIDE the repository and are never printed.
 *
 * WHY THE API IS REDIRECTED: Next 16 allows ONE `next dev` per project folder, and the owner's server (port 3000, its API base compiled in as 127.0.0.1:8000) was already running, so a
 * second one on 3020 refused to start. The page is therefore loaded from the existing front-end server (passively: page loads only) and every request it sends to port 8000 is
 * re-sent to MY API server on 8020, so the owner's single-threaded PHP server on 8000 never sees a request from this check.
 */
const fs = require('fs')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const WEB = process.env.F2_WEB || 'http://localhost:3000'
const SESSION = process.env.F2_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/c7689b02-6bcc-4fb8-9952-8a1e780073e0/scratchpad/au_session.json'
const SHOTS = 'C:/Users/MILAN/Downloads/hp_erp/Docs/platform-services/audit-log/_evidence/screens/'
const ROLE = { a_auditor: 'auditor', a_admin: 'administrator', a_hr: 'hr_manager', a_employee: 'employee', a_viewer: null, b_auditor: 'auditor' }

async function open(who, width, height = 900) {
  const person = JSON.parse(fs.readFileSync(SESSION, 'utf8'))[who]
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width, height }, acceptDownloads: true })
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

  // Every request meant for the owner's API server (8000) goes to mine (8020).
  await context.route(/:\/\/(127\.0\.0\.1|localhost):8000\//, (route) => route.continue({ url: route.request().url().replace(/:\/\/(127\.0\.0\.1|localhost):8000\//, '://127.0.0.1:8020/') }))

  const page = await context.newPage()
  const t0 = Date.now()
  const log = { calls: [], errors: [], failed: [], downloads: [] }
  const path = (u) => u.replace(/^https?:\/\/[^/]+/, '')
  page.on('request', (r) => { if (r.url().includes('/api/')) log.calls.push({ t: Date.now() - t0, m: r.method(), p: path(r.url()).replace(/token=[^&]+/, 'token=***'), start: true }) })
  page.on('response', (r) => { if (r.url().includes('/api/') && r.status() >= 400) log.failed.push(r.status() + ' ' + r.request().method() + ' ' + path(r.url()).replace(/\?.*/, '')) })
  page.on('pageerror', (e) => log.errors.push('pageerror: ' + String(e).slice(0, 220)))
  page.on('console', (m) => { if (m.type() === 'error') log.errors.push('console: ' + m.text().slice(0, 220).replace(/token=[^&\s]+/g, 'token=***')) })
  page.on('download', (d) => log.downloads.push(d))
  return { browser, context, page, log, t0, shot: (name) => page.screenshot({ path: SHOTS + name, fullPage: false }) }
}

/** Calls to /api/audit, grouped: how many times each path was asked, and how far apart the first two were (ms). */
function auditCallSummary(log) {
  const by = {}
  for (const c of log.calls) {
    if (!c.p.includes('/api/audit/')) continue
    const k = c.m + ' ' + c.p.replace(/\?.*/, '')
    ;(by[k] = by[k] || []).push(c.t)
  }
  return Object.entries(by).map(([k, ts]) => `${ts.length}x ${k}` + (ts.length > 1 ? `  (starts at ${ts.join(', ')} ms)` : ''))
}

async function waitText(page, text, ms = 170000) {
  return page.waitForFunction((t) => document.body.innerText.includes(t), text, { timeout: ms }).then(() => true).catch(() => false)
}

module.exports = { open, auditCallSummary, waitText, WEB, SHOTS }
