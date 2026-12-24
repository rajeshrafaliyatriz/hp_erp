/*
 * Administration > Templates (offer letter templates) through the real login page, as the admin.
 *   LOGIN_EMAIL=... LOGIN_PW=... node templates_ui.cjs <label>
 * The password comes ONLY from the environment of this one command. Request URLs are printed without their query string; "token" JSON is masked.
 * Steps: open Administration, open the Templates tab, create a template with the toolbar and "Insert a detail", watch the live preview (iframe), save,
 * reopen, archive with the confirm, restore. Every step prints what it saw; screenshots in ../2026-12-22/<label>/.
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const ORIGIN = process.env.ORIGIN || 'http://localhost:3000'
const label = process.argv[2] || 'templates'
const email = process.env.LOGIN_EMAIL
const pw = process.env.LOGIN_PW
if (!email || !pw) { console.error('LOGIN_EMAIL and LOGIN_PW are required in the environment'); process.exit(2) }
const outDir = path.join(__dirname, '..', '2026-12-22', label)
fs.mkdirSync(outDir, { recursive: true })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const bare = (u) => u.split('?')[0]
let n = 1
const result = { label, steps: [], requests: [], problems: [] }
const TITLE = 'Offer for Interns (browser test ' + (Date.now() % 100000) + ')'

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
const text = (page, sel = 'main', k = 1500) => page.evaluate(([s, kk]) => (document.querySelector(s) || document.body).innerText.replace(/[ \t]+/g, ' ').replace(/\n{2,}/g, '\n').trim().slice(0, kk), [sel, k])

async function main() {
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } })
  const page = await context.newPage()
  const shot = async (name) => page.screenshot({ path: path.join(outDir, String(n++).padStart(2, '0') + '-' + name + '.png') })
  const step = (name, info) => { result.steps.push({ name, info }); console.log(`\n=== ${name}\n${typeof info === 'string' ? info : JSON.stringify(info)}`) }
  page.on('response', (r) => { if (/\/api\//.test(r.url()) && r.status() >= 400) result.problems.push(`${r.status()} ${r.request().method()} ${bare(r.url())}`) })
  page.on('request', (rq) => { if (/offer-templates/.test(rq.url()) && rq.method() !== 'GET') result.requests.push(`${rq.method()} ${bare(rq.url())} ${(rq.postData() || '').replace(/"token":"[^"]+"/g, '"token":"<hidden>"').replace(/\d{1,6}\|[A-Za-z0-9]{30,}/g, '<hidden>').replace(/"(sub_institute_id|syear|financial_year|user_id|organization_id|org_type|profile_id|type)":"[^"]*",?/g, '').slice(0, 400)}`) })
  page.on('response', (r) => { if (/offer-templates/.test(r.url())) console.log('  ~', r.status(), r.request().method(), bare(r.url())) })
  page.on('requestfailed', (rq) => { if (/offer-templates/.test(rq.url())) console.log('  ~ FAILED', rq.method(), bare(rq.url()), rq.failure() && rq.failure().errorText) })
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

  await page.goto(ORIGIN + '/module/talent-management/administration', { waitUntil: 'domcontentloaded', timeout: 600000 })
  await ready(page)
  await page.getByRole('tab', { name: /templates/i }).or(page.getByRole('button', { name: /^templates$/i })).first().click()
  await sleep(4000)
  await ready(page)
  await shot('templates-list')
  step('templates tab', await text(page))

  await page.getByRole('button', { name: /new template/i }).click()
  await sleep(2500)
  await shot('new-sheet')
  const sheetText = await text(page, '[role="dialog"]', 1500)
  step('new template sheet', sheetText)

  await sleep(8000)
  console.log('details select state:', await page.getByText(/loading details|insert a detail/i).allInnerTexts())
  await page.getByLabel('Title').fill(TITLE)
  const body = page.getByRole('textbox', { name: 'Letter text' })
  await body.fill('Dear ')
  await body.press('End')
  // "Insert a detail": candidate name at the cursor
  await page.getByText('Choose a detail').first().click()
  await sleep(800)
  await page.getByRole('option', { name: /candidate name/i }).click()
  await sleep(800)
  await body.press('End')
  await body.type(',\n\nWe are pleased to offer you the role of ')
  await page.getByText('Choose a detail').first().click()
  await sleep(600)
  await page.getByRole('option', { name: /^position/i }).first().click()
  await sleep(600)
  await body.press('End')
  await body.type(' at ')
  await page.getByText('Choose a detail').first().click()
  await sleep(600)
  await page.getByRole('option', { name: /company name/i }).click()
  await sleep(600)
  await body.press('End')
  await body.type('.\n\nWhat we offer\n')
  // make "What we offer" a heading: select the last line and press Heading
  await body.press('Shift+Home')
  await page.getByRole('button', { name: /^heading/i }).click()
  await body.press('End')
  await body.type('\n- Salary: ')
  await page.getByText('Choose a detail').first().click()
  await sleep(600)
  await page.getByRole('option', { name: /^salary/i }).first().click()
  await sleep(600)
  await body.press('End')
  await body.type('\n- Start date: ')
  await page.getByText('Choose a detail').first().click()
  await sleep(600)
  await page.getByRole('option', { name: /start date/i }).first().click()
  await sleep(600)
  await body.press('End')
  await body.type('\n\nPlease reply by ')
  await page.getByText('Choose a detail').first().click()
  await sleep(600)
  await page.getByRole('option', { name: /reply|deadline/i }).first().click()
  await sleep(600)
  await body.press('End')
  await body.type('.\n\nWarm regards,\n')
  await page.getByText('Choose a detail').first().click()
  await sleep(600)
  await page.getByRole('option', { name: /signed by/i }).first().click()
  await sleep(2500)
  const typed = await body.inputValue()
  step('letter text typed', typed)
  await sleep(3000)

  // the preview: an iframe with an empty sandbox attribute; read the letter inside it
  const frameEl = page.locator('iframe[title*="Preview"]')
  const sandbox = await frameEl.getAttribute('sandbox')
  const frame = page.frameLocator('iframe[title*="Preview"]')
  const letter = await frame.locator('body').innerText().catch((e) => 'ERR ' + e.message)
  await shot('editor-with-preview')
  step('preview iframe', { sandboxAttr: sandbox, letterTextStart: letter.replace(/\s+/g, ' ').slice(0, 700) })

  await page.getByRole('button', { name: /save template/i }).click()
  await sleep(5000)
  await shot('after-save')
  step('after save', (await text(page, '[role="dialog"]', 600)))

  await page.keyboard.press('Escape')
  await sleep(2000)
  const list = await text(page)
  step('list after save', list)
  await shot('list-after-save')

  // archive: reopen the row, press Archive, confirm
  await page.getByRole('button', { name: TITLE }).first().click()
  await sleep(3000)
  await page.getByRole('button', { name: /^archive/i }).click()
  await sleep(1200)
  await shot('archive-confirm')
  step('archive confirm', await text(page, '[role="alertdialog"], [role="dialog"]:last-of-type', 600))
  await page.getByRole('button', { name: /^archive/i }).last().click()
  await sleep(9000)
  await shot('after-archive')
  step('after archive', (await text(page, '[role="dialog"]', 500)))

  fs.writeFileSync(path.join(outDir, 'result.json'), JSON.stringify(result, null, 2))
  console.log('\nwrite requests:', JSON.stringify(result.requests, null, 1))
  console.log('problems:', JSON.stringify(result.problems))
  await browser.close()
}
main().catch((e) => { console.error('ERR', e.message); fs.writeFileSync(path.join(outDir, 'result.json'), JSON.stringify(result, null, 2)); process.exit(1) })
