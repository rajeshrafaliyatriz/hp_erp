// UI CHECK for the Centers upgrade: real Chrome, real login form, real backend + database (DEV). One scenario per frontend step, run through run-ui-check.sh:
//
//     UI_EMAIL=... UI_PW=... bash docs/organization-structure/_check/run-ui-check.sh step7
//
// The password comes from the environment and is never written or printed. Strictly sequential: `artisan serve` is single-threaded.
// Paths below are this machine's (the Playwright copy under D:\dev and its Chrome); change them if you run elsewhere.
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const fs = require('fs')
const path = require('path')

const FRONT = 'http://localhost:3001' // never 3000: that is the owner's own dev server
const API = 'http://127.0.0.1:8000'
const SCENARIO = process.argv[2]
const OUT = process.env.UI_OUT || path.join(__dirname, '_out')
const EMAIL = process.env.UI_EMAIL
const PW = process.env.UI_PW
if (!SCENARIO || !EMAIL || !PW) { console.error('usage: UI_EMAIL=.. UI_PW=.. node ui-check.cjs <scenario>'); process.exit(2) }
fs.mkdirSync(OUT, { recursive: true })

const results = []
const t0 = Date.now()
const stamp = () => ((Date.now() - t0) / 1000).toFixed(1).padStart(6) + 's'
const say = (m) => console.log(`${stamp()}  ${m}`)
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok }); say(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail ? '  - ' + detail : ''}`) }
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const until = async (label, fn, timeoutMs = 120000) => {
  const end = Date.now() + timeoutMs
  let last = null
  while (Date.now() < end) {
    try { const v = await fn(); if (v) return v } catch (e) { last = e }
    await sleep(300)
  }
  throw new Error('timed out waiting for ' + label + (last ? ' (' + String(last.message).slice(0, 100) + ')' : ''))
}

const CENTERS_URL = '/module/organizational-management/organization-setup/centers'

// ── scenarios: each is (page, helpers) => checks ────────────────────────────────────────────────────────────────────────────────────────────────
const scenarios = {
  // STEP 7: the Centers screen. create, duplicate refused, edit, deactivate/activate, delete refused while linked, delete when free.
  async step7(page, h) {
    await page.goto(FRONT + CENTERS_URL, { waitUntil: 'domcontentloaded', timeout: 240000 })
    await page.waitForSelector('button:has-text("Add Center")', { timeout: 240000 })
    check('7.1 the Centers screen opens from its menu address and shows "Add Center"', true)
    await until('the first load to finish', async () => !(await h.text()).includes('Loading...'))
    check('7.2 an institute with no centers shows the friendly empty state', (await h.text()).includes('No centers yet'))

    // create
    await h.addCenter({ name: 'Adajan', code: 'SRT-ADJ', city: 'Surat' })
    await page.waitForSelector('tr:has-text("Adajan")', { timeout: 60000 })
    check('7.3 a created center appears in the list with its code and city', await page.locator('tr:has-text("Adajan")').first().innerText().then((t) => t.includes('SRT-ADJ') && t.includes('Surat')))
    check('7.4 the server message "Center created." is shown', (await h.text()).includes('Center created.'))

    // duplicate name (case-insensitive) is refused inside the dialog with the server's sentence
    await page.click('button:has-text("Add Center")')
    const dlg = page.locator('[role="dialog"]')
    await dlg.locator('input[placeholder="e.g. Adajan"]').fill('adajan')
    await dlg.locator('button[type="submit"]').click()
    await until('the duplicate message', async () => /already exists/i.test(await dlg.innerText()))
    check('7.5 a duplicate name (different case) is refused and the message stays in the dialog', true, (await dlg.locator('p.text-destructive').innerText()).slice(0, 90))
    await dlg.locator('button:has-text("Cancel")').click()
    await dlg.waitFor({ state: 'hidden' })

    // edit
    await page.click('button[aria-label="Edit Adajan"]')
    await dlg.locator('input').nth(3).fill('Surat City') // City
    await dlg.locator('button[type="submit"]').click()
    await dlg.waitFor({ state: 'hidden' })
    await until('the edited city', async () => (await page.locator('tr:has-text("Adajan")').first().innerText()).includes('Surat City'))
    check('7.6 editing a center saves and the list shows the change', true)

    // deactivate / activate
    await page.click('button[aria-label="Deactivate Adajan"]')
    await until('Inactive badge', async () => (await page.locator('tr:has-text("Adajan")').first().innerText()).includes('Inactive'))
    check('7.7 Deactivate marks the center Inactive', true)
    await page.click('button[aria-label="Activate Adajan"]')
    await until('Active badge', async () => /Active/.test(await page.locator('tr:has-text("Adajan")').first().innerText()) && !/Inactive/.test(await page.locator('tr:has-text("Adajan")').first().innerText()))
    check('7.8 Activate brings it back to Active', true)

    // delete refused while a department points at the center
    await h.addCenter({ name: 'Pal', code: 'SRT-PAL', city: 'Surat' })
    await page.waitForSelector('tr:has-text("Pal")', { timeout: 60000 })
    const palId = await h.api('GET', '/api/org-locations').then((r) => r.data.find((c) => c.name === 'Pal').id)
    const dep = await h.api('POST', '/api/departments-management', { department: 'Sales', location_id: palId })
    check('7.9 (setup) a department is linked to Pal through the API', dep && dep.status === 1)
    await page.click('button[aria-label="Reload"], button:has-text("Refresh")')
    await until('Pal to show 1 department', async () => /\b1\b/.test((await page.locator('tr:has-text("Pal")').first().innerText())))
    await page.click('button[aria-label="Delete Pal"]')
    const confirm = page.locator('[role="alertdialog"], [role="dialog"]').last()
    await until('the warning', async () => /cannot be deleted/i.test(await confirm.innerText()))
    check('7.10 the delete dialog says Pal still has a department and cannot be deleted', true, (await confirm.innerText()).replace(/\s+/g, ' ').slice(0, 110))
    await confirm.locator('button:has-text("Delete")').click()
    // The dialog's own warning says "still has 1 department, so it cannot be deleted"; only the SERVER's refusal says "1 department and 0 employees". Match that
    // phrase, and require the dialog to be gone, or this passes on the dialog's text alone.
    await until('the server refusal on the page', async () => /1 department and 0 employees/i.test(await h.text()))
    await until('the confirm dialog to close', async () => (await page.locator('[role="alertdialog"], [role="dialog"]').count()) === 0)
    check('7.11 the server refuses the delete, its sentence is shown on the page, the dialog is closed and Pal is still listed', (await page.locator('tr:has-text("Pal")').count()) === 1)
    await until('the list to settle', async () => !(await h.text()).includes('Loading...'))
    await h.shot('step7-centers')

    // delete a free center
    await page.click('button[aria-label="Delete Adajan"]')
    await page.locator('[role="alertdialog"], [role="dialog"]').last().locator('button:has-text("Delete")').click()
    await until('Adajan gone', async () => (await page.locator('tr:has-text("Adajan")').count()) === 0)
    check('7.12 a center with nothing linked is deleted and leaves the list', true)
  },
}

;(async () => {
  if (!scenarios[SCENARIO]) { console.error('unknown scenario ' + SCENARIO + '. known: ' + Object.keys(scenarios).join(', ')); process.exit(2) }
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: 1366, height: 900 } })
  const page = await context.newPage()
  page.setDefaultTimeout(60000)
  const consoleErrors = []
  page.on('pageerror', (e) => consoleErrors.push('pageerror: ' + String(e.message).slice(0, 160)))

  const h = {
    text: async () => page.evaluate(() => document.body.innerText),
    shot: async (name) => { await page.screenshot({ path: path.join(OUT, name + '.png') }); say('screenshot ' + name + '.png') },
    // Calls the backend as the signed-in user, from inside the page (same origin rules as the app itself).
    api: async (method, url, body) => page.evaluate(async ({ api, method, url, body }) => {
      const ud = JSON.parse(localStorage.getItem('userData') || 'null') || {}
      const res = await fetch(api + url + (method === 'GET' ? '?sub_institute_id=' + ud.sub_institute_id : ''), {
        method,
        headers: { Authorization: 'Bearer ' + ud.token, Accept: 'application/json', 'Content-Type': 'application/json' },
        body: body ? JSON.stringify({ sub_institute_id: ud.sub_institute_id, ...body }) : undefined,
      })
      return res.json()
    }, { api: API, method, url, body }),
    addCenter: async ({ name, code, city }) => {
      await page.click('button:has-text("Add Center")')
      const dlg = page.locator('[role="dialog"]')
      await dlg.locator('input[placeholder="e.g. Adajan"]').fill(name)
      if (code) await dlg.locator('input[placeholder="e.g. SRT-ADJ"]').fill(code)
      if (city) await dlg.locator('input').nth(3).fill(city)
      await dlg.locator('button[type="submit"]').click()
      await dlg.waitFor({ state: 'hidden', timeout: 60000 })
    },
  }

  try {
    say('opening the login page (the first compile can take a minute)')
    await page.goto(FRONT + '/login', { waitUntil: 'domcontentloaded', timeout: 240000 })
    await page.waitForSelector('#email', { timeout: 240000 })
    // Controlled inputs: filling before React hydrates gets wiped. Fill until the values SURVIVE a pause.
    await until('the login fields to hold what was typed', async () => {
      await page.fill('#email', EMAIL)
      await page.fill('input[type="password"]', PW)
      await sleep(1500)
      return (await page.inputValue('#email')) === EMAIL && (await page.inputValue('input[type="password"]')).length === PW.length
    }, 120000)
    // Not waitForURL: it waits for the page's `load` event, which the dashboard (long-polling, first-compile) can take minutes to fire. The session being
    // stored and the address having left /login is what "signed in" means.
    await page.click('button[type="submit"]')
    await until('sign-in to finish', async () => !new URL(page.url()).pathname.startsWith('/login') && (await page.evaluate(() => !!localStorage.getItem('userData'))), 240000)
    say('signed in, landed on ' + new URL(page.url()).pathname)
    await scenarios[SCENARIO](page, h)
  } catch (e) {
    check('the scenario ran to the end', false, String(e.message).slice(0, 220))
    try { await h.shot('FAILED-' + SCENARIO) } catch { /* page may be gone */ }
  } finally {
    check('no uncaught page errors', consoleErrors.length === 0, consoleErrors.slice(0, 2).join(' | '))
    const failed = results.filter((r) => !r.ok).length
    say(`${results.length - failed} passed, ${failed} failed`)
    fs.writeFileSync(path.join(OUT, SCENARIO + '-results.json'), JSON.stringify(results, null, 2))
    await browser.close()
    process.exit(failed ? 1 : 0)
  }
})()
