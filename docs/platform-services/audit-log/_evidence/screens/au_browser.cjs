/* Browser check of the Audit Log screens (Audit Log session). Signs a throwaway test person in WITHOUT the login form (localStorage `userData`, localStorage `gtg-session`,
 * cookie `gtg-session`), as docs/platform-services/roles-permissions/_evidence/rp_browser_lib.cjs does. Tokens come from a session file OUTSIDE the repository and are never printed.
 *
 *   node au_browser.cjs <session.json> <person> <width> <png> [path] [--click "text"] [--text-only]
 *
 * Prints: the page's visible text (trimmed), console errors, failed API calls. `localhost`, never 127.0.0.1 (Next 16 blocks the dev resources for that origin).
 */
const fs = require('fs')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const WEB = process.env.AU_WEB || 'http://localhost:3020'
const ROLE = { a_auditor: 'auditor', a_admin: 'administrator', a_employee: 'employee', a_viewer: null, b_auditor: 'auditor' }

async function main() {
  const [sessionFile, who, width, png, pathArg] = process.argv.slice(2)
  const clicks = []
  for (let i = 0; i < process.argv.length; i++) if (process.argv[i] === '--click') clicks.push(process.argv[i + 1])
  const person = JSON.parse(fs.readFileSync(sessionFile, 'utf8'))[who]
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: Number(width), height: 900 } })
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

  const page = await context.newPage()
  const errors = []
  const failed = []
  const calls = []
  const other = []
  page.on('requestfailed', (r) => other.push('FAILED ' + r.method() + ' ' + r.url().replace(/\?.*/, '').slice(0, 120) + ' ' + (r.failure() && r.failure().errorText)))
  page.on('request', (r) => { const u = r.url(); if (!u.includes('/_next/') && !u.includes('localhost:3020/__') && !u.startsWith('data:') && !u.includes('fonts.')) other.push(r.method() + ' ' + u.replace(/\?.*/, '').slice(0, 120)) })
  page.on('pageerror', (e) => errors.push('pageerror: ' + String(e).slice(0, 220)))
  page.on('console', (m) => { if (m.type() === 'error') errors.push('console: ' + m.text().slice(0, 220).replace(/token=[^&\s]+/g, 'token=***')) })
  page.on('response', (r) => { if (r.url().includes(':8020')) calls.push(r.status() + ' ' + r.request().method() + ' ' + r.url().replace(/\?.*/, '').replace(/^https?:\/\/[^/]+/, ''))
    if (r.url().includes('/api/') && r.status() >= 400) failed.push(r.status() + ' ' + r.request().method() + ' ' + r.url().replace(/\?.*/, '').replace(/^https?:\/\/[^/]+/, '')) })

  await page.goto(WEB + (pathArg || '/platform-services/audit-log'), { waitUntil: 'domcontentloaded', timeout: 120000 })
  await page.waitForTimeout(3000)
  const waitIdx = process.argv.indexOf('--wait')
  if (waitIdx > -1) {
    // The back end is a single-threaded dev server on a remote database: the page's ten calls queue up. Wait for real content, not a fixed time.
    const needle = process.argv[waitIdx + 1]
    await page.waitForFunction((t) => document.body.innerText.includes(t), needle, { timeout: 170000 }).catch(() => errors.push('WAIT TIMED OUT for text: ' + needle))
  } else {
    try { await page.waitForLoadState('networkidle', { timeout: 20000 }) } catch (e) { /* the dev server keeps a socket open */ }
  }
  for (const text of clicks) {
    // "option:Name" picks an entry of an open dropdown (it lives in a portal, so plain text would match the table first)
    const target = text.startsWith('option:') ? page.getByRole('option', { name: text.slice(7) }).first() : page.getByText(text, { exact: false }).first()
    await target.click({ timeout: 8000 }).catch((e) => errors.push('click failed: ' + text))
    await page.waitForTimeout(7000) // the detail call queues behind the page's other calls on the single-threaded dev server
  }
  await page.screenshot({ path: png, fullPage: false })
  const body = (await page.locator('body').innerText()).replace(/\n{2,}/g, '\n').slice(0, 2600)
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)
  console.log('URL: ' + page.url().replace(WEB, ''))
  console.log('HORIZONTAL OVERFLOW: ' + overflow)
  console.log('--- visible text ---\n' + body)
  console.log('--- calls to the API (' + calls.length + ') ---\n' + calls.slice(0, 40).join('\n'))
  console.log('--- other requests (' + other.length + ') ---\n' + other.slice(0, 30).join('\n'))
  console.log('--- console errors (' + errors.length + ') ---\n' + errors.slice(0, 12).join('\n'))
  console.log('--- failed /api calls (' + failed.length + ') ---\n' + failed.slice(0, 12).join('\n'))
  await browser.close()
}
main().catch((e) => { console.error('SCRIPT ERROR: ' + String(e).slice(0, 400)); process.exit(1) })
