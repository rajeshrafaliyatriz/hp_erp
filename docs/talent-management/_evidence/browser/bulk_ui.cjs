/*
 * Bulk actions on candidates (Assign recruiter, Add tag, Send e-mail) through the real login page, as the admin, on the SYNTHETIC candidates of the local clone only
 * (their name contains "O'Neil" and their address ends in .invalid: made by e2e/offer_with_template.py). Nothing here may touch a real candidate.
 *   LOGIN_EMAIL=... LOGIN_PW=... node bulk_ui.cjs <label> [explore|run]
 * The password comes ONLY from the environment of this one command. Request bodies are printed without the session token.
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const ORIGIN = process.env.ORIGIN || 'http://localhost:3000'
const label = process.argv[2] || 'bulk'
const mode = process.argv[3] || 'explore'
const email = process.env.LOGIN_EMAIL
const pw = process.env.LOGIN_PW
if (!email || !pw) { console.error('LOGIN_EMAIL and LOGIN_PW are required in the environment'); process.exit(2) }
const outDir = path.join(__dirname, '..', '2026-12-22', label)
fs.mkdirSync(outDir, { recursive: true })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const bare = (u) => u.split('?')[0]
let n = 1
const result = { label, steps: [], requests: [], problems: [] }

async function ready(page, ms = 300000) {
  const start = Date.now()
  while (Date.now() - start < ms) {
    const ok = await page.evaluate(() => {
      const main = document.querySelector('main') || document.body
      const sk = Array.from(document.querySelectorAll('[class*="animate-pulse"], [data-slot="skeleton"], [class*="skeleton"]')).filter((el) => !el.closest('aside, nav, header')).length
      return main.innerText.trim().length > 80 && !/\bLoading\b/.test(main.innerText) && sk === 0
    }).catch(() => false)
    if (ok) { await sleep(2500); return true }
    await sleep(700)
  }
  return false
}
const text = (page, sel = 'main', k = 1600) => page.evaluate(([s, kk]) => (document.querySelector(s) || document.body).innerText.replace(/[ \t]+/g, ' ').replace(/\n{2,}/g, '\n').trim().slice(0, kk), [sel, k])

const confirmDialog = async (page) => {
  const dlg = page.getByRole('alertdialog')
  const buttons = dlg.getByRole('button')
  const count = await buttons.count()
  for (let i = count - 1; i >= 0; i -= 1) {
    const name = (await buttons.nth(i).innerText()).trim()
    if (!/^cancel$/i.test(name)) { await buttons.nth(i).click(); return name }
  }
  return null
}

async function main() {
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } })
  const page = await context.newPage()
  const shot = async (name) => page.screenshot({ path: path.join(outDir, String(n++).padStart(2, '0') + '-' + name + '.png') })
  const step = (name, info) => { result.steps.push({ name, info }); console.log(`\n=== ${name}\n${typeof info === 'string' ? info : JSON.stringify(info)}`) }
  const scrub = (s) => (s || '').replace(/"token":"[^"]+"/g, '"token":"<hidden>"').replace(/\d{1,6}\|[A-Za-z0-9]{30,}/g, '<hidden>').replace(/"(sub_institute_id|syear|financial_year|user_id|organization_id|org_type|profile_id|type)":"[^"]*",?/g, '')
  page.on('response', (r) => { if (/\/api\//.test(r.url()) && r.status() >= 400) result.problems.push(`${r.status()} ${r.request().method()} ${bare(r.url())}`) })
  page.on('request', (rq) => { if (/talent\/(applications\/bulk|recruiters|application-tags)/.test(rq.url())) { const line = `${rq.method()} ${bare(rq.url())} ${scrub(rq.postData()).slice(0, 360)}`; result.requests.push(line); console.log('  >>', line) } })
  page.on('console', (m) => { if (m.type() === 'error') result.problems.push('console: ' + m.text().slice(0, 150).replace(/token=[^&\s]+/g, 'token=<hidden>')) })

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
  step('signed in', { at: new URL(page.url()).pathname })
  await ready(page)

  await page.goto(ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 600000 })
  await ready(page)
  await shot('recruitment')
  step('recruitment screen', await text(page, 'main', 1400))

  // the candidates tab and the table view
  const candidatesTab = page.getByRole('tab', { name: /candidates/i }).or(page.getByRole('button', { name: /^candidates$/i })).first()
  if (await candidatesTab.count()) { await candidatesTab.click(); await sleep(3000) }
  const tableToggle = page.getByRole('button', { name: /table/i }).or(page.getByLabel(/table view/i)).first()
  if (await tableToggle.count()) { await tableToggle.click().catch(() => {}); await sleep(2500) }
  await shot('candidates-table')
  step('buttons on the screen', (await page.getByRole('button').allInnerTexts()).map((t) => t.replace(/\s+/g, ' ').trim()).filter(Boolean).slice(0, 80))
  if (mode === 'explore') { fs.writeFileSync(path.join(outDir, 'result.json'), JSON.stringify(result, null, 2)); await browser.close(); return }

  // search the synthetic candidates only
  const search = page.getByPlaceholder(/search/i).first()
  await search.fill("O'Neil")
  await sleep(3000)
  await shot('searched')
  const rows = page.locator('tbody tr')
  const rowCount = await rows.count()
  step('rows after search', { rowCount, firstRows: (await rows.allInnerTexts()).slice(0, 4).map((t) => t.replace(/\s+/g, ' ').slice(0, 140)) })
  const names = await rows.allInnerTexts()
  if (rowCount === 0 || names.some((t) => !/O'Neil/.test(t))) throw new Error('safety stop: the search shows a row that is not a synthetic candidate')
  // tick the first three rows
  for (let i = 0; i < Math.min(3, rowCount); i += 1) await rows.nth(i).getByRole('checkbox').check()
  await sleep(800)
  await shot('three-selected')
  step('bulk bar', await text(page, 'main', 500))

  // ---- assign recruiter
  await page.getByRole('button', { name: /assign recruiter/i }).click()
  await sleep(3000)
  await shot('assign-dialog')
  step('assign dialog', await text(page, '[role="dialog"]', 700))
  await page.getByRole('combobox', { name: /recruiter/i }).or(page.getByLabel(/^recruiter$/i)).first().click()
  await sleep(800)
  await page.getByRole('option', { name: /Vivek Gajera/i }).click()
  await page.getByRole('button', { name: /^assign recruiter$/i }).last().click()
  await sleep(1500)
  await shot('assign-confirm')
  step('assign confirm', await text(page, '[role="alertdialog"], [role="dialog"]:last-of-type', 500))
  step('assign confirm button', await confirmDialog(page))
  await sleep(6000)
  await shot('assign-done')
  step('assign result', await text(page, '[role="dialog"]', 600))
  await page.keyboard.press('Escape'); await sleep(2500)

  // ---- tags (the dialog may have cleared the selection after a reload: select again if needed)
  const selectedNow = await text(page, 'main', 300)
  step('after assign: selection text', selectedNow.slice(0, 160))
  const boxes = page.locator('tbody tr').getByRole('checkbox')
  for (let i = 0; i < Math.min(3, await boxes.count()); i += 1) await boxes.nth(i).check().catch(() => {})
  await page.getByRole('button', { name: /add tag/i }).click()
  await sleep(2500)
  await page.getByLabel(/add a tag/i).fill('Priority')
  await page.getByRole('button', { name: /^add$/i }).click()
  await page.getByLabel(/add a tag/i).fill('Gujarati speaker')
  await page.keyboard.press('Enter')
  await sleep(600)
  await shot('tag-dialog')
  step('tag dialog', await text(page, '[role="dialog"]', 800))
  await page.getByRole('button', { name: /apply|save|add tags/i }).last().click()
  await sleep(2000)
  await shot('tag-confirm-or-done')
  step('tag after apply', await text(page, '[role="dialog"], [role="alertdialog"]', 600))
  if (await page.getByRole('alertdialog').count()) { step('tag confirm button', await confirmDialog(page)); await sleep(5000) }
  await page.getByText(/tags changed|could not|not available/i).first().waitFor({ timeout: 90000 })
  await shot('tag-done')
  step('tag result', await text(page, '[role="dialog"]', 600))
  await page.getByRole('button', { name: /^close$/i }).last().click(); await sleep(2500)
  step('table after tags', await text(page, 'main', 900))
  await shot('table-with-recruiter-and-tags')

  // ---- send e-mail (the clone cannot deliver: expect honest per-candidate failures, nothing real leaves)
  const boxes2 = page.locator('tbody tr').getByRole('checkbox')
  for (let i = 0; i < Math.min(3, await boxes2.count()); i += 1) await boxes2.nth(i).check().catch(() => {})
  await page.getByRole('button', { name: /send email|send e-mail/i }).click()
  await sleep(2500)
  await page.getByLabel(/^subject/i).fill('About your application, {candidate_name}')
  await page.getByLabel(/^message/i).fill('Dear {candidate_name},\n\nThank you for applying for {position} at {company_name}. We will be in touch.\n\nRegards')
  await shot('email-dialog')
  step('email dialog', await text(page, '[role="dialog"]', 900))
  await page.getByRole('button', { name: /review and send/i }).click()
  await sleep(1500)
  await shot('email-confirm')
  step('email confirm', await text(page, '[role="alertdialog"], [role="dialog"]:last-of-type', 600))
  step('email confirm button', await confirmDialog(page))
  await page.getByRole('alertdialog').waitFor({ state: 'detached', timeout: 240000 })
  await sleep(3000)
  await shot('email-result')
  step('email result', await text(page, '[role="dialog"]', 1200))

  fs.writeFileSync(path.join(outDir, 'result.json'), JSON.stringify(result, null, 2))
  console.log('\nrequests:', JSON.stringify(result.requests, null, 1))
  console.log('problems:', JSON.stringify(result.problems.filter((p) => !/next-steps|Failed to load resource/.test(p))))
  await browser.close()
}
main().catch((e) => { console.error('ERR', e.message); fs.writeFileSync(path.join(outDir, 'result.json'), JSON.stringify(result, null, 2)); process.exit(1) })
