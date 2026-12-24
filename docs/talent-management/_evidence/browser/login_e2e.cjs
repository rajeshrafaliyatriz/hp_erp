/*
 * REAL LOGIN through the login page (no injected session): proves the sign-in path and what each person sees afterwards.
 *   LOGIN_EMAIL=... LOGIN_PW=... node login_e2e.cjs <label> <route-key ...>
 * The password comes ONLY from the environment of this one command; it is never written to a file, a log or a screenshot name.
 * The token the app stores is never printed. Output: OUT/<label>/*.png + login-result.json (role, screen texts, no secrets).
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const ORIGIN = 'http://localhost:3000'
const label = process.argv[2] || 'login'
const keys = process.argv.slice(3).length ? process.argv.slice(3) : ['recruitment']
const ROUTES = {
  dashboard: '/module/talent-management/talent-dashboard',
  recruitment: '/module/talent-management/recruitment',
  onboarding: '/module/talent-management/onboarding',
  offboarding: '/module/talent-management/offboarding',
  mobility: '/module/talent-management/mobility-and-succession',
  administration: '/module/talent-management/administration',
}
const email = process.env.LOGIN_EMAIL
const pw = process.env.LOGIN_PW
if (!email || !pw) { console.error('LOGIN_EMAIL and LOGIN_PW are required in the environment'); process.exit(2) }
const outDir = path.join(__dirname, '..', '2026-12-21', label)
fs.mkdirSync(outDir, { recursive: true })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

async function ready(page, ms = 300000) {
  const start = Date.now()
  while (Date.now() - start < ms) {
    const ok = await page.evaluate(() => {
      const main = document.querySelector('main') || document.body
      // a screen has really loaded only when no skeleton placeholder is left (the first version of this check accepted a half-loaded page)
      const skeletons = Array.from(document.querySelectorAll('[class*="animate-pulse"], [data-slot="skeleton"], [class*="skeleton"]')).filter((el) => !el.closest('aside, nav, header')).length
      return main.innerText.trim().length > 80 && !/\bLoading\b/.test(main.innerText) && skeletons === 0
    }).catch(() => false)
    if (ok) { await sleep(3000); return true }
    await sleep(700)
  }
  return false
}

async function main() {
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  const page = await context.newPage()
  const result = { label, signedIn: false, screens: {} }
  await page.goto(ORIGIN + '/login', { waitUntil: 'domcontentloaded', timeout: 300000 })
  // the dev server hydrates slowly: a value typed before hydration is wiped by React, so wait, fill, and VERIFY before clicking
  await sleep(15000)
  for (let attempt = 0; attempt < 5; attempt += 1) {
    await page.getByLabel('Email address').fill(email)
    await page.getByLabel('Password', { exact: true }).fill(pw)
    await sleep(1500)
    if ((await page.getByLabel('Email address').inputValue()) === email && (await page.getByLabel('Password', { exact: true }).inputValue()) === pw) break
    await sleep(5000)
  }
  await page.screenshot({ path: path.join(outDir, '01-login-filled.png') }) // the password field is masked
  await page.getByRole('button', { name: 'Sign in' }).click()
  const start = Date.now()
  while (Date.now() - start < 300000 && /\/login/.test(page.url())) await sleep(1000)
  result.signedIn = !/\/login/.test(page.url())
  result.landedOn = new URL(page.url()).pathname
  result.profile = await page.evaluate(() => { try { const d = JSON.parse(localStorage.getItem('userData') || '{}'); return { profile: d.user_profile_name, role_key: d.role_key, tenant: d.sub_institute_id, hasToken: !!d.token } } catch (e) { return null } }).catch(() => null)
  await ready(page)
  await page.screenshot({ path: path.join(outDir, '02-after-login.png') })
  console.log('signedIn:', result.signedIn, 'landed:', result.landedOn, 'profile:', JSON.stringify(result.profile))
  let n = 3
  for (const k of keys) {
    await page.goto(ORIGIN + ROUTES[k], { waitUntil: 'domcontentloaded', timeout: 600000 })
    const ok = await ready(page)
    const text = await page.evaluate(() => (document.querySelector('main') || document.body).innerText.replace(/\s+/g, ' ').trim().slice(0, 220))
    result.screens[k] = { loaded: ok, path: new URL(page.url()).pathname, text }
    await page.screenshot({ path: path.join(outDir, String(n++).padStart(2, '0') + '-' + k + '.png') })
    console.log(`${k}: loaded=${ok} :: ${text.slice(0, 140)}`)
  }
  fs.writeFileSync(path.join(outDir, 'login-result.json'), JSON.stringify(result, null, 2))
  await browser.close()
}
main().catch((e) => { console.error('ERR', e.message); process.exit(1) })
