/*
 * The Employee's OWN Talent screens, through the real login page (no injected session).
 *   LOGIN_EMAIL=... LOGIN_PW=... node employee_screens.cjs <label> [step ...]
 * steps: explore (default: open each screen, screenshot, dump text, list failed requests and console errors)
 *        complete-task   (My onboarding: press "Mark complete" on the first own task)
 *        resign          (My exit: fill the form, review, confirm)
 *        withdraw        (My exit: withdraw the resignation, confirm)
 * The password comes ONLY from the environment of this one command; it is never written to a file, a log or a screenshot name.
 * Request URLs are printed WITHOUT their query string (the app puts the token there).
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const ORIGIN = process.env.ORIGIN || 'http://localhost:3000'
const label = process.argv[2] || 'employee'
const steps = process.argv.slice(3).length ? process.argv.slice(3) : ['explore']
const ROUTES = {
  dashboard: '/module/talent-management/talent-dashboard',
  onboarding: '/module/talent-management/onboarding',
  offboarding: '/module/talent-management/offboarding',
  mobility: '/module/talent-management/mobility-and-succession',
  recruitment: '/module/talent-management/recruitment',
  performance: '/module/talent-management/performance-reviews-and-appraisals',
  compensation: '/module/talent-management/compensation',
}
const email = process.env.LOGIN_EMAIL
const pw = process.env.LOGIN_PW
if (!email || !pw) { console.error('LOGIN_EMAIL and LOGIN_PW are required in the environment'); process.exit(2) }
const outDir = path.join(__dirname, '..', '2026-12-21', label)
fs.mkdirSync(outDir, { recursive: true })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const bare = (u) => u.split('?')[0]

async function ready(page, ms = 300000) {
  const start = Date.now()
  while (Date.now() - start < ms) {
    const ok = await page.evaluate(() => {
      const main = document.querySelector('main') || document.body
      const skeletons = Array.from(document.querySelectorAll('[class*="animate-pulse"], [data-slot="skeleton"], [class*="skeleton"]')).filter((el) => !el.closest('aside, nav, header')).length
      return main.innerText.trim().length > 80 && !/\bLoading\b/.test(main.innerText) && skeletons === 0
    }).catch(() => false)
    if (ok) { await sleep(2500); return true }
    await sleep(700)
  }
  return false
}
const mainText = (page, n = 1800) => page.evaluate((k) => (document.querySelector('main') || document.body).innerText.replace(/[ \t]+/g, ' ').replace(/\n{2,}/g, '\n').trim().slice(0, k), n)

async function main() {
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  const page = await context.newPage()
  const problems = []
  page.on('response', (r) => { if (r.status() >= 400 && /\/api\//.test(r.url())) problems.push(`${r.status()} ${r.request().method()} ${bare(r.url())}`) })
  page.on('console', (m) => { if (m.type() === 'error') problems.push('console: ' + m.text().slice(0, 160).replace(/token=[^&\s]+/g, 'token=<hidden>')) })
  if (process.env.DEBUG_LOGIN) page.on('response', (r) => { if (/\/api\//.test(r.url())) console.log('  api', r.status(), r.request().method(), bare(r.url())) })
  page.on('pageerror', (e) => problems.push('pageerror: ' + String(e.message).slice(0, 160)))

  await page.goto(ORIGIN + '/login', { waitUntil: 'domcontentloaded', timeout: 300000 })
  await sleep(15000)
  for (let attempt = 0; attempt < 5; attempt += 1) {
    await page.getByLabel('Email address').fill(email)
    await page.getByLabel('Password', { exact: true }).fill(pw)
    await sleep(1500)
    if ((await page.getByLabel('Email address').inputValue()) === email && (await page.getByLabel('Password', { exact: true }).inputValue()) === pw) break
    await sleep(5000)
  }
  await page.getByRole('button', { name: 'Sign in' }).click()
  const start = Date.now()
  while (Date.now() - start < 300000 && /\/login/.test(page.url())) await sleep(1000)
  const profile = await page.evaluate(() => { try { const d = JSON.parse(localStorage.getItem('userData') || '{}'); return { profile: d.user_profile_name, role_key: d.role_key } } catch (e) { return null } }).catch(() => null)
  console.log('signedIn:', !/\/login/.test(page.url()), 'at', new URL(page.url()).pathname, 'profile:', JSON.stringify(profile))
  if (/\/login/.test(page.url())) { await page.screenshot({ path: path.join(outDir, '00-login-stuck.png') }); console.log('login page text:', (await mainText(page, 400)).split('\n').join(' | ')) }
  await ready(page)

  const result = { label, profile, screens: {}, steps: {} }
  let n = 1
  const shot = async (name) => page.screenshot({ path: path.join(outDir, String(n++).padStart(2, '0') + '-' + name + '.png'), fullPage: true })

  if (steps.includes('explore')) {
    for (const key of (process.env.SCREENS || 'dashboard,onboarding,offboarding,mobility,recruitment,performance,compensation').split(',')) {
      problems.length = 0
      await page.goto(ORIGIN + ROUTES[key], { waitUntil: 'domcontentloaded', timeout: 600000 })
      const ok = await ready(page)
      const text = await mainText(page)
      await shot(key)
      result.screens[key] = { loaded: ok, path: new URL(page.url()).pathname, problems: [...problems], text }
      console.log(`\n=== ${key}: loaded=${ok} problems=${problems.length}`)
      problems.forEach((p) => console.log('   !', p))
      console.log(text.slice(0, 900))
    }
  }

  if (steps.includes('complete-task')) {
    await page.goto(ORIGIN + ROUTES.onboarding, { waitUntil: 'domcontentloaded', timeout: 600000 })
    await ready(page)
    const before = await mainText(page, 4000)
    const buttons = page.getByRole('button', { name: /mark complete/i })
    const count = await buttons.count()
    console.log('complete buttons before:', count)
    await shot('onboarding-before-complete')
    if (count > 0) {
      await buttons.first().click()
      await sleep(6000)
      await ready(page)
    }
    const after = await mainText(page, 4000)
    await shot('onboarding-after-complete')
    result.steps['complete-task'] = { buttonsBefore: count, buttonsAfter: await page.getByRole('button', { name: /mark complete/i }).count(), changed: before !== after, problems: [...problems] }
    console.log('complete buttons after:', result.steps['complete-task'].buttonsAfter, 'text changed:', before !== after)
  }

  if (steps.includes('resign')) {
    await page.goto(ORIGIN + ROUTES.offboarding, { waitUntil: 'domcontentloaded', timeout: 600000 })
    await ready(page)
    await shot('exit-form-empty')
    // an empty form must refuse with a reason beside each field and send nothing
    await page.getByRole('button', { name: /review and submit/i }).click()
    await sleep(1200)
    const emptyAlerts = await page.getByRole('alert').allInnerTexts()
    await shot('exit-form-empty-refused')
    // the date: last enabled day of the calendar
    await page.getByLabel('Last working day').click()
    await sleep(800)
    const days = page.locator('[role="gridcell"] button:not([disabled]), button[name="day"]:not([disabled])')
    const dayCount = await days.count()
    await days.nth(dayCount - 1).click()
    await sleep(800)
    await page.getByRole('combobox', { name: /reason for leaving/i }).click().catch(async () => { await page.getByText('Choose a reason').click() })
    await sleep(600)
    await page.getByRole('option', { name: 'Relocation' }).click()
    await page.getByLabel(/anything you want hr to know/i).fill('Moving to Pune with my family. Happy to hand over everything.')
    await shot('exit-form-filled')
    await page.getByRole('button', { name: /review and submit/i }).click()
    await sleep(1500)
    const dialogText = await page.getByRole('alertdialog').or(page.getByRole('dialog')).first().innerText().catch(() => '')
    await shot('exit-confirm-dialog')
    const requests = []
    page.on('request', (rq) => { if (/me\/talent\/exit\/resign/.test(rq.url())) requests.push(rq.method() + ' ' + bare(rq.url())) })
    await page.getByRole('button', { name: /submit resignation/i }).click()
    await sleep(6000)
    await ready(page)
    const after = await mainText(page, 2500)
    await shot('exit-after-submit')
    result.steps.resign = { emptyAlerts, dayCount, dialogText, requests, after, problems: [...problems] }
    console.log('empty-form alerts:', JSON.stringify(emptyAlerts))
    console.log('confirm dialog:', dialogText.replace(/\n+/g, ' | ').slice(0, 400))
    console.log('resign requests:', JSON.stringify(requests))
    console.log('after submit:\n' + after.slice(0, 900))
  }

  if (steps.includes('apply')) {
    await page.goto(ORIGIN + ROUTES.mobility, { waitUntil: 'domcontentloaded', timeout: 600000 })
    await ready(page)
    const list = await mainText(page, 2500)
    await shot('jobs-list')
    console.log('jobs list:\n' + list.slice(0, 700))
    await page.getByText('Senior Developer (E2E)').first().click()
    await sleep(2500)
    const panel = await page.getByRole('dialog').first().innerText().catch(() => mainText(page, 2500))
    await shot('job-panel')
    console.log('job panel:\n' + panel.slice(0, 900))
    await page.getByRole('button', { name: /^apply/i }).first().click()
    await sleep(1500)
    await shot('apply-confirm')
    const note = page.getByLabel(/note/i).first()
    if (await note.count()) await note.fill('I have led two platform teams and would like to move into this role.')
    const requests = []
    page.on('request', (rq) => { if (/mobility\/applications/.test(rq.url()) && rq.method() === 'POST') requests.push(rq.method() + ' ' + bare(rq.url()) + ' ' + (rq.postData() || '').replace(/token=[^&"]+/g, 'token=<hidden>').replace(/"token":"[^"]+"/g, '"token":"<hidden>"').slice(0, 300)) })
    await page.getByRole('button', { name: /^send|send application|submit/i }).last().click()
    await sleep(6000)
    const after = await page.getByRole('dialog').first().innerText().catch(() => mainText(page, 2500))
    await shot('applied')
    result.steps.apply = { requests, after, problems: [...problems] }
    console.log('apply requests:', JSON.stringify(requests))
    console.log('after apply:\n' + after.slice(0, 600))
  }

  if (steps.includes('withdraw')) {
    await page.goto(ORIGIN + ROUTES.offboarding, { waitUntil: 'domcontentloaded', timeout: 600000 })
    await ready(page)
    const before = await mainText(page, 2500)
    await shot('exit-before-withdraw')
    const canWithdraw = await page.getByRole('button', { name: /withdraw my resignation/i }).count()
    console.log('withdraw button present:', canWithdraw)
    if (canWithdraw) {
      await page.getByRole('button', { name: /withdraw my resignation/i }).first().click()
      await sleep(1200)
      const dialogText = await page.getByRole('alertdialog').or(page.getByRole('dialog')).first().innerText().catch(() => '')
      await shot('exit-withdraw-dialog')
      console.log('withdraw dialog:', dialogText.replace(/\n+/g, ' | ').slice(0, 400))
      await page.getByRole('dialog').or(page.getByRole('alertdialog')).first().getByRole('button', { name: /withdraw/i }).last().click()
      await sleep(6000)
      await ready(page)
    }
    const after = await mainText(page, 2500)
    await shot('exit-after-withdraw')
    result.steps.withdraw = { before, after, canWithdraw, problems: [...problems] }
    console.log('after withdraw:\n' + after.slice(0, 700))
  }

  fs.writeFileSync(path.join(outDir, 'result.json'), JSON.stringify(result, null, 2))
  await browser.close()
}
main().catch((e) => { console.error('ERR', e.message); process.exit(1) })
