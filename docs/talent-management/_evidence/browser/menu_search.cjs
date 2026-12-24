/*
 * Does the Performance / Compensation menu show up for a person? Through the real login page, then the "Find a screen" search of the shell.
 *   LOGIN_EMAIL=... LOGIN_PW=... node menu_search.cjs <label>
 * The password comes ONLY from the environment of this one command.
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const ORIGIN = process.env.ORIGIN || 'http://localhost:3000'
const label = process.argv[2] || 'menu'
const email = process.env.LOGIN_EMAIL
const pw = process.env.LOGIN_PW
if (!email || !pw) { console.error('LOGIN_EMAIL and LOGIN_PW are required in the environment'); process.exit(2) }
const outDir = path.join(__dirname, '..', '2026-12-22', label)
fs.mkdirSync(outDir, { recursive: true })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

async function main() {
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage()
  await page.goto(ORIGIN + '/login', { waitUntil: 'domcontentloaded', timeout: 300000 })
  await sleep(15000)
  for (let a = 0; a < 5; a += 1) {
    await page.getByLabel('Email address').fill(email)
    await page.getByLabel('Password', { exact: true }).fill(pw)
    await sleep(1500)
    if ((await page.getByLabel('Email address').inputValue()) === email && (await page.getByLabel('Password', { exact: true }).inputValue()) === pw) break
    await sleep(5000)
  }
  await page.getByRole('button', { name: 'Sign in' }).click()
  const t0 = Date.now()
  while (Date.now() - t0 < 300000 && /\/login/.test(page.url())) await sleep(1000)
  console.log('signed in at', new URL(page.url()).pathname)
  await sleep(8000)
  const profile = await page.evaluate(() => { try { const d = JSON.parse(localStorage.getItem('userData') || '{}'); return d.user_profile_name } catch (e) { return null } }).catch(() => null)
  console.log('profile:', profile)
  for (const term of ['Performance', 'Compensation', 'Mobility']) {
    const box = page.getByPlaceholder(/find a screen/i).first()
    await box.fill('')
    await box.fill(term)
    await sleep(3500)
    const results = await page.evaluate(() => Array.from(document.querySelectorAll('[role="option"], [role="listbox"] *, [cmdk-item]')).map((e) => (e.textContent || '').replace(/\s+/g, ' ').trim()).filter(Boolean).slice(0, 12))
    console.log(`search "${term}":`, JSON.stringify([...new Set(results)]).slice(0, 400))
    await page.screenshot({ path: path.join(outDir, `search-${term}.png`) })
    await box.fill('')
  }
  await browser.close()
}
main().catch((e) => { console.error('ERR', e.message); process.exit(1) })
