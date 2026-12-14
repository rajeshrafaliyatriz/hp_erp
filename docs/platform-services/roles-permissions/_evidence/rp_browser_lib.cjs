/* Shared helpers for the browser pass of the Roles and Permissions review (14 Dec 2026): signs a throwaway person in WITHOUT the login form
 * (the three things g2gv0 reads before the first navigation: localStorage `userData`, localStorage `gtg-session`, cookie `gtg-session`),
 * waits for real content, and takes screenshots. Tokens come from a session file outside the repository and are never logged.
 */
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const fs = require('fs')
const path = require('path')

const WEB = 'http://localhost:3000' // never 127.0.0.1: Next 16 blocks the dev resources for that origin and every authenticated page stays blank
const SCREEN = '/module/organizational-management/user-management/role-and-permissions'

async function launch() {
  return chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
}

/** A browser context that is already signed in as `person` (an entry of the session file). */
async function signedIn(browser, person, opts = {}) {
  const context = await browser.newContext({ viewport: opts.viewport || { width: 1440, height: 900 } })
  const userData = {
    user_id: person.user_id, user_name: person.user_name, first_name: person.first_name, last_name: 'RPTest', user_email: person.user_name + '@rp-test.invalid', user_image: null,
    user_profile_name: person.profile_name || null, user_profile_id: person.profile_id, role_key: person.role_key || null,
    sub_institute_id: person.tenant, birthdate: null, employee_no: null, org_name: 'RP TEST ORG ' + (person.tenant === 99001 ? 'A' : 'B'), org_id: person.tenant, org_short_code: 'RP', org_logo: null,
    org_type: null, year_title: '2026', syear: '2026', start_date: '2026-04-01', end_date: '2027-03-31', org_user: 'RP', token: person.token,
  }
  await context.addCookies([{ name: 'gtg-session', value: '1', url: WEB }])
  await context.addInitScript(([data]) => {
    window.localStorage.setItem('userData', JSON.stringify(data))
    window.localStorage.setItem('gtg-session', JSON.stringify({
      user: { id: String(data.user_id), email: data.user_email, name: data.first_name + ' ' + data.last_name, role: data.role_key || 'employee', profileName: data.user_profile_name, profileId: String(data.user_profile_id), subInstituteId: String(data.sub_institute_id), syear: '2026', orgName: data.org_name, orgId: String(data.org_id) },
      isAuthenticated: true,
      isLoading: false,
    }))
  }, [userData])
  const page = await context.newPage()
  const errors = []
  page.on('pageerror', (e) => errors.push('pageerror: ' + String(e).slice(0, 200)))
  page.on('console', (m) => { if (m.type() === 'error') errors.push('console: ' + m.text().slice(0, 200).replace(/token=[^&\s]+/g, 'token=***')) })
  return { context, page, errors }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

module.exports = { launch, signedIn, sleep, WEB, SCREEN, fs, path }
