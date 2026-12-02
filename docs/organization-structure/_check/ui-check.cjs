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
  // STEP 8: Center -> Department in the Add Employee sheet and in the employee drawer's Personal Details tab.
  async step8(page, h) {
    const A = (await h.api('POST', '/api/org-locations', { name: 'Adajan' })).data.id
    const P = (await h.api('POST', '/api/org-locations', { name: 'Pal' })).data.id
    await h.api('POST', '/api/departments-management', { department: 'Sales', location_id: A })
    await h.api('POST', '/api/departments-management', { department: 'Accounts', location_id: P })
    await h.api('POST', '/api/departments-management', { department: 'Org Wide HR' })
    check('8.0 (setup) two centers, a department in each and one institute-wide department exist', true)

    // The Add Employee sheet RESETS its form whenever the reference data arrives, and behind the single-threaded dev server that can be a minute after the page
    // loads. Wait for that response (and a beat for React to apply it) BEFORE opening the sheet, or whatever the script types is wiped.
    // In `next dev`, React StrictMode runs the page's data-loading effect TWICE: two reference-data requests, the first answer is ignored by design and the
    // SECOND is the one that applies (behind the single-threaded dev server, tens of seconds later). Wait for both, or the form is wiped under the script's hands.
    let referenceAnswers = 0
    page.on('response', (r) => { if (r.url().includes('/employees-management/reference-data')) referenceAnswers += 1 })
    await page.goto(FRONT + '/module/organizational-management/user-management/employee-directory', { waitUntil: 'domcontentloaded', timeout: 240000 })
    await page.waitForSelector('button:has-text("Add Employee")', { timeout: 240000 })
    await until('the reference data to arrive (twice in dev)', async () => referenceAnswers >= 2, 150000).catch(() => say('only ' + referenceAnswers + ' reference-data answer(s) seen; continuing'))
    await sleep(2000)
    await until('the directory to load', async () => !(await h.text()).includes('Loading'), 120000)
    await page.click('button:has-text("Add Employee")')
    const sheet = page.locator('[role="dialog"]').last()
    await sheet.locator('#add-first_name').waitFor({ state: 'visible' })
    // The sheet RESETS its form when the reference data finishes loading, which wipes anything typed before that. Type, pause, and require the values to survive.
    await until('the typed values to survive the reference-data reset', async () => {
      await sheet.locator('#add-first_name').fill('UiTest')
      await sheet.locator('#add-last_name').fill('Check')
      await sheet.locator('#add-email').fill('ui.test1@g2g-demo.example')
      await sleep(1500)
      return (await sheet.locator('#add-first_name').inputValue()) === 'UiTest' && (await sheet.locator('#add-email').inputValue()) === 'ui.test1@g2g-demo.example'
    }, 60000)
    await sheet.locator('button:has-text("Next Step")').click()

    // step 2 (Employment): Center comes first and is marked required
    await sheet.locator('button[role="combobox"][aria-label="Center"]').waitFor({ state: 'visible' })
    check('8.1 Employment step offers a Center picker, marked required (the institute has centers)', /Center\s*\*/.test(await sheet.innerText()))
    // a user profile is mandatory too: pick the first one so only the center is missing
    const profileBox = sheet.locator('div.space-y-2', { hasText: 'User Profile' }).locator('button[role="combobox"]').first()
    await profileBox.click()
    await page.locator('[role="listbox"]').last().locator('[role="option"]').first().click()
    await until('the list to close', async () => (await page.locator('[role="listbox"]').count()) === 0)
    await sheet.locator('button:has-text("Next Step")').click()
    await until('the center error', async () => (await sheet.innerText()).includes('Choose a center.'))
    check('8.2 Next Step without a center is stopped with "Choose a center."', true)

    // with NO center chosen every department is offered, centered ones labelled; choosing one fills the center in
    const noCenter = await h.readAndPick(sheet, 'Department', 'Sales (Adajan)')
    check('8.3 with no center chosen, departments show their center in brackets', noCenter.includes('Sales (Adajan)') && noCenter.includes('Accounts (Pal)') && noCenter.includes('Org Wide HR'), noCenter.join(' | '))
    check('8.4 choosing a department that belongs to a center fills the Center in', (await h.comboText(sheet, 'Center')) === 'Adajan', await h.comboText(sheet, 'Center'))

    // changing the center to another one clears a department of the old center
    await h.readAndPick(sheet, 'Center', 'Pal')
    const afterSwitch = await h.comboText(sheet, 'Department')
    check('8.5 changing the center clears a department that belongs to the old center', !/Sales/.test(afterSwitch), afterSwitch)

    // with Pal chosen: Pal's departments and the institute-wide ones, not Adajan's
    const forPal = await h.readAndPick(sheet, 'Department', 'Org Wide HR')
    check("8.6 with Pal chosen the departments are Pal's and the institute-wide ones, not Adajan's", forPal.includes('Accounts') && forPal.includes('Org Wide HR') && !forPal.some((t) => t.startsWith('Sales')), forPal.join(' | '))

    // go to Review, check the Center row, create
    for (let i = 0; i < 3; i++) await sheet.locator('button:has-text("Next Step")').click()   // Address, Reporting & Bank, Attendance
    // this demo institute has no default working week, and the Attendance step (rightly) wants at least one working day
    await sheet.locator('label:has-text("Monday")').click()
    await sheet.locator('button:has-text("Next Step")').click()
    await sheet.locator('button:has-text("Create Employee")').waitFor({ state: 'visible' })
    check('8.7 the Review step lists the Center', /Center\s*Pal/.test((await sheet.innerText()).replace(/\n+/g, ' ')), '')
    await sheet.locator('button:has-text("Create Employee")').click()
    await until('the sheet to close', async () => (await page.locator('[role="dialog"]').count()) === 0, 90000)
    const made = (await h.api('GET', '/api/employees-management?q=UiTest')).data.find((e) => e.email === 'ui.test1@g2g-demo.example')
    check('8.8 the employee was saved with the chosen center and department', made && made.location_name === 'Pal' && made.department_name === 'Org Wide HR', `center=${made?.location_name} dept=${made?.department_name}`)

    // the drawer: header shows the center; Personal Details offers Center first
    await page.fill('input[placeholder="Search..."]', 'UiTest')
    await page.waitForSelector('tr:has-text("UiTest")', { timeout: 60000 })
    await page.locator('tr:has-text("UiTest")').first().click()
    const drawer = page.locator('[role="dialog"]').last()
    await drawer.locator('button[role="combobox"][aria-label="Center"]').waitFor({ state: 'visible', timeout: 90000 })
    check('8.9 the drawer header shows the center and the form offers the Center picker with the current value', (await drawer.innerText()).includes('• Pal') && (await h.comboText(drawer, 'Center')) === 'Pal')

    // edit: move to Adajan / Sales and save; then an unrelated edit must leave the center alone
    await h.readAndPick(drawer, 'Center', 'Adajan')
    await h.readAndPick(drawer, 'Department', 'Sales')
    await drawer.locator('button[type="submit"]:has-text("Save Changes")').click()
    await until('the saved center', async () => (await h.api('GET', '/api/employees-management/' + made.id)).data.location_name === 'Adajan', 60000)
    const moved = (await h.api('GET', '/api/employees-management/' + made.id)).data
    check('8.10 saving the drawer with a new center and department stores both', moved.location_name === 'Adajan' && moved.department_name === 'Sales', `center=${moved.location_name} dept=${moved.department_name}`)
    const hist = (await h.api('GET', '/api/employees-management/' + made.id + '/transfers')).data
    check('8.11 the move wrote a history row Pal -> Adajan', hist.some((r) => r.from_location === 'Pal' && r.to_location === 'Adajan'), hist.map((r) => `${r.from_location}->${r.to_location}`).join(', '))

    await drawer.locator('input[value="UiTest"]').first().fill('UiTestRenamed')
    await drawer.locator('button[type="submit"]:has-text("Save Changes")').click()
    await until('the rename', async () => (await h.api('GET', '/api/employees-management/' + made.id)).data.first_name === 'UiTestRenamed', 60000)
    const kept = (await h.api('GET', '/api/employees-management/' + made.id)).data
    check('8.12 an unrelated edit (only the name) leaves the center untouched', kept.location_name === 'Adajan' && kept.department_name === 'Sales', `center=${kept.location_name}`)
    await h.shot('step8-drawer')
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
      const res = await fetch(api + url + (method === 'GET' ? (url.includes('?') ? '&' : '?') + 'sub_institute_id=' + ud.sub_institute_id : ''), {
        method,
        headers: { Authorization: 'Bearer ' + ud.token, Accept: 'application/json', 'Content-Type': 'application/json' },
        body: body ? JSON.stringify({ sub_institute_id: ud.sub_institute_id, ...body }) : undefined,
      })
      return res.json()
    }, { api: API, method, url, body }),
    // The app's own Select: a button[role=combobox] (found by its aria-label inside `scope`) and a portalled [role=listbox] of [role=option].
    openCombo: async (scope, label) => {
      await scope.locator(`button[role="combobox"][aria-label="${label}"]`).click()
      const box = page.locator('[role="listbox"]').last()
      await box.waitFor({ state: 'visible' })
      return box
    },
    // Opens it, reads the options, and CHOOSES `pickText` (never Escape: that would close the surrounding sheet).
    readAndPick: async (scope, label, pickText) => {
      const box = await h.openCombo(scope, label)
      const options = (await box.locator('[role="option"]').allInnerTexts()).map((t) => t.trim())
      const exact = new RegExp('^\\s*' + pickText.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*$')
      await box.locator('[role="option"]').filter({ hasText: exact }).first().click()
      await until('the list to close', async () => (await page.locator('[role="listbox"]').count()) === 0)
      return options
    },
    comboText: async (scope, label) => (await scope.locator(`button[role="combobox"][aria-label="${label}"]`).innerText()).trim(),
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
