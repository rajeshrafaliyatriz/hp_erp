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
const DEPT_URL = '/module/organizational-management/organization-setup/department-management'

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
  // STEP 9: Department Management UI (create in center, duplicate to centers, 409/422 refusal, center filter, R5 center lock).
  async step9(page, h) {
    const A = (await h.api('POST', '/api/org-locations', { name: 'Adajan', code: 'SRT-ADJ' })).data.id
    const P = (await h.api('POST', '/api/org-locations', { name: 'Pal', code: 'SRT-PAL' })).data.id
    await h.api('POST', '/api/departments-management', { department: 'Org Wide HR' })
    check('9.0 (setup) two centers (Adajan, Pal) and one institute-wide department (Org Wide HR) exist', Boolean(A && P))

    let deptMgmtAnswers = 0
    let orgLocAnswers = 0
    page.on('response', (r) => {
      if (r.url().includes('/api/departments-management') && r.request().method() === 'GET') deptMgmtAnswers += 1
      if (r.url().includes('/api/org-locations') && r.request().method() === 'GET') orgLocAnswers += 1
    })

    await page.goto(FRONT + DEPT_URL, { waitUntil: 'domcontentloaded', timeout: 240000 })
    await page.waitForSelector('button:has-text("Add Department")', { timeout: 240000 })
    await until('department management initial data (twice in dev)', async () => deptMgmtAnswers >= 2 && orgLocAnswers >= 2, 150000).catch(() => say(`saw ${deptMgmtAnswers} dept / ${orgLocAnswers} loc loads; continuing`))
    await until('departments to finish loading', async () => !(await h.text()).includes('Loading departments...'), 120000)

    const treeSection = page.locator('section').filter({ hasText: 'Department Hierarchy' })
    const listSection = page.locator('section').filter({ hasText: 'Department List' })
    const listSearch = listSection.locator('input[placeholder="Search department..."]')

    // Check Org Wide HR is visible (search if paginated past page 1)
    if ((await listSection.locator('tbody tr', { hasText: 'Org Wide HR' }).count()) === 0) {
      await listSearch.fill('Org Wide HR')
      await sleep(300)
    }
    await listSection.locator('tbody tr', { hasText: 'Org Wide HR' }).first().waitFor({ state: 'visible', timeout: 30000 })
    const hrRowText = await listSection.locator('tbody tr', { hasText: 'Org Wide HR' }).first().innerText()
    const treeText0 = await treeSection.innerText()
    check(
      '9.1 Department Management opens, shows Org Wide HR as Institute-wide, and groups tree under Institute-wide',
      hrRowText.includes('Institute-wide') && /Institute-wide \(\d+\)/i.test(treeText0),
      hrRowText.replace(/\s+/g, ' ').slice(0, 80),
    )
    if ((await listSearch.inputValue()) !== '') {
      await listSearch.fill('')
      await sleep(200)
    }

    // Create Sales in Adajan via the Create Department wizard (Basics -> Review -> Finish & activate)
    const prevLoc1 = orgLocAnswers
    await page.click('button:has-text("Add Department")')
    const wizard = page.locator('[role="dialog"]').last()
    await wizard.locator('#wizard-name').waitFor({ state: 'visible' })
    await until('wizard centers to load', async () => orgLocAnswers > prevLoc1, 30000).catch(() => {})
    await sleep(300)
    await wizard.locator('#wizard-name').fill('Sales')
    const wizCenterOpts = await h.readAndPick(wizard, 'Center', 'Adajan')
    check('9.2a Create Department wizard Basics step offers Center picker with Adajan', wizCenterOpts.includes('Adajan') && wizCenterOpts.includes('Institute-wide'), wizCenterOpts.join(' | '))
    await wizard.locator('button:has-text("Save & continue")').click()
    await wizard.locator('button:has-text("Next")').waitFor({ state: 'visible', timeout: 60000 })
    for (let i = 0; i < 4; i++) {
      await wizard.locator('button:has-text("Next")').click()
      await sleep(200)
    }
    await wizard.locator('button:has-text("Finish & activate")').waitFor({ state: 'visible', timeout: 60000 })
    check('9.2b Create Department wizard Review step shows Center Adajan', /Center\s*Adajan/.test((await wizard.innerText()).replace(/\n+/g, ' ')))
    await wizard.locator('button:has-text("Finish & activate")').click()
    await until('wizard to close', async () => (await page.locator('[role="dialog"]').count()) === 0, 60000)

    await listSearch.fill('Sales')
    await until('Sales (Adajan) row active in table', async () => {
      const row = listSection.locator('tbody tr', { hasText: 'Sales' }).filter({ hasText: 'Adajan' })
      if ((await row.count()) === 0) return false
      const t = await row.first().innerText()
      return t.includes('Adajan') && t.includes('Active')
    }, 60000)
    await until('tree header Adajan (1)', async () => /Adajan \(1\)/i.test(await treeSection.innerText()), 30000)
    check('9.2c created Sales appears in table with center Adajan and tree header shows Adajan (1)', true)

    // Duplicate Sales (Adajan) -> Pal via RowMenu -> Duplicate to centers
    const salesAdajanRow = listSection.locator('tbody tr', { hasText: 'Sales' }).filter({ hasText: 'Adajan' }).first()
    await salesAdajanRow.locator('button[aria-label="Department actions"]').click()
    await page.locator('[role="menuitem"]:has-text("Duplicate to centers")').click()
    const dupDlg = page.locator('[role="dialog"]').last()
    await dupDlg.locator('text=Duplicate to centers').waitFor({ state: 'visible' })
    const rolesChecked = await dupDlg.locator('#duplicate-copy-roles').isChecked()
    const docsChecked = await dupDlg.locator('#duplicate-copy-documents').isChecked()
    const palBoxVisible = await dupDlg.locator(`#duplicate-center-${P}`).isVisible()
    const adajanBoxCount = await dupDlg.locator(`#duplicate-center-${A}`).count()
    check(
      '9.3a Duplicate dialog excludes source center (Adajan), offers Pal, and defaults both copy checkboxes on',
      palBoxVisible && adajanBoxCount === 0 && rolesChecked && docsChecked,
    )
    await dupDlg.locator(`#duplicate-center-${P}`).check()
    await dupDlg.locator('button:has-text("Duplicate")').click()
    await until('server-backed created result for Pal', async () => {
      const txt = await dupDlg.innerText()
      return /Created \(1\)/i.test(txt) && txt.includes('Pal')
    }, 60000)
    check('9.3b Duplicate dialog shows server-backed result listing Pal in Created (1)', true, (await dupDlg.innerText()).replace(/\s+/g, ' ').slice(0, 120))
    await dupDlg.locator('button:has-text("Done")').click()
    await until('duplicate dialog closed', async () => (await page.locator('[role="dialog"]').count()) === 0, 30000)

    await until('Sales (Pal) row appears in table', async () => {
      const adajanCount = await listSection.locator('tbody tr', { hasText: 'Sales' }).filter({ hasText: 'Adajan' }).count()
      const palCount = await listSection.locator('tbody tr', { hasText: 'Sales' }).filter({ hasText: 'Pal' }).count()
      return adajanCount >= 1 && palCount >= 1
    }, 60000)
    await until('tree headers Adajan (1) and Pal (1)', async () => {
      const t = await treeSection.innerText()
      return /Adajan \(1\)/i.test(t) && /Pal \(1\)/i.test(t)
    }, 30000)
    check('9.3c both Sales (Adajan) and Sales (Pal) appear in the table and tree headers show Adajan (1) and Pal (1)', true)

    // Duplicate Sales (Adajan) -> Pal AGAIN -> verify 422 skipped reason from server
    await salesAdajanRow.locator('button[aria-label="Department actions"]').click()
    await page.locator('[role="menuitem"]:has-text("Duplicate to centers")').click()
    await dupDlg.locator('text=Duplicate to centers').waitFor({ state: 'visible' })
    await dupDlg.locator(`#duplicate-center-${P}`).check()
    await dupDlg.locator('button:has-text("Duplicate")').click()
    await until('422 skipped reason in duplicate dialog', async () => {
      const txt = await dupDlg.innerText()
      return /Skipped \(1\)/i.test(txt) && /already exists/i.test(txt)
    }, 60000)
    check('9.4 duplicating Sales (Adajan) to Pal again surfaces server 422 skipped reason ("already exists")', true)
    await dupDlg.locator('button:has-text("Done")').click()
    await until('duplicate dialog closed after skip check', async () => (await page.locator('[role="dialog"]').count()) === 0, 30000)

    // Create a second Sales in Adajan via wizard -> verify server 409 message ("already exists")
    const prevLoc2 = orgLocAnswers
    await page.click('button:has-text("Add Department")')
    await wizard.locator('#wizard-name').waitFor({ state: 'visible' })
    await until('wizard centers to load (2)', async () => orgLocAnswers > prevLoc2, 30000).catch(() => {})
    await sleep(300)
    await wizard.locator('#wizard-name').fill('Sales')
    await h.readAndPick(wizard, 'Center', 'Adajan')
    await wizard.locator('button:has-text("Save & continue")').click()
    await until('409 duplicate message in wizard', async () => /already exists/i.test(await wizard.locator('p.text-destructive').innerText().catch(() => '')), 60000)
    check('9.5 creating a second Sales in Adajan shows the server 409 message in the wizard', true, (await wizard.locator('p.text-destructive').innerText()).slice(0, 90))
    await wizard.locator('button:has-text("Cancel")').click()
    await until('wizard closed after 409 check', async () => (await page.locator('[role="dialog"]').count()) === 0, 30000)

    // Filter by Center (Adajan vs Pal vs Institute-wide vs All centers)
    await listSearch.fill('')
    await sleep(200)
    await h.readAndPick(listSection, 'Center', 'Adajan')
    await until('Adajan filter applied', async () => {
      const hasAdajan = (await listSection.locator('tbody tr', { hasText: 'Sales' }).filter({ hasText: 'Adajan' }).count()) === 1
      const hasPal = (await listSection.locator('tbody tr', { hasText: 'Pal' }).count()) > 0
      const hasHr = (await listSection.locator('tbody tr', { hasText: 'Org Wide HR' }).count()) > 0
      return hasAdajan && !hasPal && !hasHr
    }, 30000)
    check('9.6a Center filter "Adajan" shows only Adajan departments', true)

    await h.readAndPick(listSection, 'Center', 'Pal')
    await until('Pal filter applied', async () => {
      const hasPal = (await listSection.locator('tbody tr', { hasText: 'Sales' }).filter({ hasText: 'Pal' }).count()) === 1
      const hasAdajan = (await listSection.locator('tbody tr', { hasText: 'Adajan' }).count()) > 0
      const hasHr = (await listSection.locator('tbody tr', { hasText: 'Org Wide HR' }).count()) > 0
      return hasPal && !hasAdajan && !hasHr
    }, 30000)
    check('9.6b Center filter "Pal" shows only Pal departments', true)

    await h.readAndPick(listSection, 'Center', 'Institute-wide')
    if ((await listSection.locator('tbody tr', { hasText: 'Org Wide HR' }).count()) === 0) {
      await listSearch.fill('Org Wide HR')
    }
    await until('Institute-wide filter applied', async () => {
      const hasHr = (await listSection.locator('tbody tr', { hasText: 'Org Wide HR' }).count()) >= 1
      const hasSales = (await listSection.locator('tbody tr', { hasText: 'Sales' }).count()) > 0
      return hasHr && !hasSales
    }, 30000)
    check('9.6c Center filter "Institute-wide" shows Org Wide HR and excludes centered Sales rows', true)

    await listSearch.fill('')
    await h.readAndPick(listSection, 'Center', 'All centers')
    await listSearch.fill('Sales')
    await until('All centers shows both Sales rows', async () => {
      const hasAdajan = (await listSection.locator('tbody tr', { hasText: 'Sales' }).filter({ hasText: 'Adajan' }).count()) >= 1
      const hasPal = (await listSection.locator('tbody tr', { hasText: 'Sales' }).filter({ hasText: 'Pal' }).count()) >= 1
      return hasAdajan && hasPal
    }, 30000)
    check('9.6d Center filter "All centers" restores both Adajan and Pal rows', true)

    // Edit dialog R5 center lock: create ui.test.dept employee in Sales@Adajan via API, refresh, open Edit dialog
    const refData = await h.api('GET', '/api/employees-management/reference-data')
    const profileId = refData?.data?.user_profiles?.[0]?.id
    const deptData = await h.api('GET', '/api/departments-management')
    const salesAdajanDept = (deptData?.main_departments ?? []).find((d) => d.department === 'Sales' && Number(d.location_id) === Number(A))
    const empCreated = await h.api('POST', '/api/employees-management', {
      first_name: 'UiTest',
      last_name: 'DeptLock',
      email: 'ui.test.dept@g2g-demo.example',
      user_profile_id: profileId,
      department_id: salesAdajanDept?.id,
      location_id: A,
    })
    check('9.7a (setup) created ui.test.dept employee in Sales (Adajan)', empCreated && empCreated.status === 1, empCreated?.message || '')

    await listSection.locator('button:has-text("Refresh")').click()
    await until('Sales (Adajan) shows 1 employee after refresh', async () => {
      const t = await listSection.locator('tbody tr', { hasText: 'Sales' }).filter({ hasText: 'Adajan' }).first().innerText()
      return /\b1\b/.test(t)
    }, 60000)

    await listSection.locator('tbody tr', { hasText: 'Sales' }).filter({ hasText: 'Adajan' }).first().locator('button[aria-label="Edit department"]').click()
    const editDlg = page.locator('[role="dialog"]').last()
    await editDlg.locator('#edit-department-name').waitFor({ state: 'visible' })
    const centerSelectDisabled = await editDlg.locator('button[role="combobox"][aria-label="Center"]').isDisabled()
    const editDlgText = await editDlg.innerText()
    check(
      '9.7b Edit dialog locks Center select (disabled) and shows R5 "Transfer the employees first" notice',
      centerSelectDisabled && editDlgText.includes('Transfer the employees first'),
      `disabled=${centerSelectDisabled}`,
    )
    await editDlg.locator('button:has-text("Cancel")').click()
    await until('edit dialog closed', async () => (await page.locator('[role="dialog"]').count()) === 0, 30000)
    await h.shot('step9-departments')
  },
  // STEP 10: Employee Directory Center column/filter, Bulk Assign Center (including skipped report), Transfer (row menu & drawer), Transfer History.
  async step10(page, h) {
    const refSetup = await h.api('GET', '/api/employees-management/reference-data')
    const profileId = refSetup?.data?.user_profiles?.[0]?.id
    const hrRes = await h.api('POST', '/api/departments-management', { department: 'Org Wide HR' })
    const hrId = hrRes?.data?.id
    const createdEmps = []
    for (const [fn, ln, email] of [
      ['UiTest1', 'Alpha', 'ui.test1@g2g-demo.example'],
      ['UiTest2', 'Beta', 'ui.test2@g2g-demo.example'],
      ['UiTest3', 'Gamma', 'ui.test3@g2g-demo.example'],
    ]) {
      createdEmps.push(
        await h.api('POST', '/api/employees-management', {
          first_name: fn,
          last_name: ln,
          email,
          user_profile_id: profileId,
          department_id: hrId,
        }),
      )
    }
    const A = (await h.api('POST', '/api/org-locations', { name: 'Adajan', code: 'SRT-ADJ' })).data.id
    const P = (await h.api('POST', '/api/org-locations', { name: 'Pal', code: 'SRT-PAL' })).data.id
    await h.api('POST', '/api/departments-management', { department: 'Sales', location_id: A })
    await h.api('POST', '/api/departments-management', { department: 'Accounts', location_id: P })
    check(
      '10.0 (setup) created 3 ui.test* employees with No center, then Adajan/Pal centers and Sales/Accounts departments',
      Boolean(A && P && hrId) && createdEmps.every((r) => r && r.status === 1),
    )

    let referenceAnswers = 0
    page.on('response', (r) => {
      if (r.url().includes('/employees-management/reference-data')) referenceAnswers += 1
    })

    await page.goto(FRONT + '/module/organizational-management/user-management/employee-directory', {
      waitUntil: 'domcontentloaded',
      timeout: 240000,
    })
    await page.waitForSelector('button:has-text("Add Employee")', { timeout: 240000 })
    await until('reference data to arrive (twice in dev)', async () => referenceAnswers >= 2, 150000).catch(() =>
      say('only ' + referenceAnswers + ' reference-data answer(s) seen; continuing'),
    )
    await sleep(1000)
    await until('directory to finish loading', async () => !(await h.text()).includes('Loading...'), 120000)

    const pickFilter = async (labelText, optionText) => {
      const wrap = page.locator('div.flex.flex-col.gap-1', {
        has: page.locator('label', { hasText: new RegExp('^' + labelText + '$') }),
      })
      await wrap.locator('button[role="combobox"]').click()
      const box = page.locator('[role="listbox"]').last()
      await box.waitFor({ state: 'visible' })
      const exact = new RegExp('^\\s*' + optionText.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*$')
      await box.locator('[role="option"]').filter({ hasText: exact }).first().click()
      await until('filter listbox to close', async () => (await page.locator('[role="listbox"]').count()) === 0)
    }

    // Filter by "No center" and verify all 3 ui.test* employees appear with "No center"
    await pickFilter('Center', 'No center')
    await until('No center rows loaded', async () => {
      const c1 = await page.locator('tbody tr', { hasText: 'ui.test1@g2g-demo.example' }).count()
      const c2 = await page.locator('tbody tr', { hasText: 'ui.test2@g2g-demo.example' }).count()
      const c3 = await page.locator('tbody tr', { hasText: 'ui.test3@g2g-demo.example' }).count()
      return c1 === 1 && c2 === 1 && c3 === 1
    }, 60000)
    const r1NoCenter = await page.locator('tbody tr', { hasText: 'ui.test1@g2g-demo.example' }).first().innerText()
    check('10.1 Center column shows "No center" and Center filter "No center" lists the 3 ui.test* employees', r1NoCenter.includes('No center'))

    // Select the 3 ui.test* rows and bulk-assign center -> Adajan
    for (const email of ['ui.test1@g2g-demo.example', 'ui.test2@g2g-demo.example', 'ui.test3@g2g-demo.example']) {
      await page.locator('tbody tr', { hasText: email }).first().locator('input[type="checkbox"]').check()
    }
    const bulkBar = page.locator('div.rounded-lg.border', { hasText: '3 selected' }).first()
    await bulkBar.waitFor({ state: 'visible', timeout: 30000 })
    await h.readAndPick(bulkBar, 'Assign center', 'Adajan')
    await bulkBar.locator('button:has-text("Assign")').click()
    await until('3 people updated notice', async () => (await h.text()).includes('3 people updated.'), 60000)
    check('10.2a BulkActionsBar assigns Adajan and surfaces server message "3 people updated."', true)

    await pickFilter('Center', 'All')
    await page.fill('input[placeholder="Search..."]', 'UiTest')
    await until('all 3 ui.test* rows show Adajan', async () => {
      for (const email of ['ui.test1@g2g-demo.example', 'ui.test2@g2g-demo.example', 'ui.test3@g2g-demo.example']) {
        const row = page.locator('tbody tr', { hasText: email }).first()
        if ((await row.count()) === 0) return false
        if (!(await row.innerText()).includes('Adajan')) return false
      }
      return true
    }, 60000)
    check('10.2b Center column updates to Adajan for all 3 selected employees', true)

    // Row menu -> Transfer ui.test1 to Adajan + Sales ("Assigned to Sales")
    const row1 = page.locator('tbody tr', { hasText: 'ui.test1@g2g-demo.example' }).first()
    await row1.locator('td').last().locator('button').click()
    await page.locator('[role="menuitem"]:has-text("Transfer")').click()
    const xferDlg1 = page.locator('[role="dialog"]', { hasText: 'Transfer employee' }).last()
    await xferDlg1.locator('#transfer-reason').waitFor({ state: 'visible' })
    check('10.3a Row menu Transfer dialog shows current center & department', (await xferDlg1.innerText()).includes('Adajan · Org Wide HR'))
    await h.readAndPick(xferDlg1, 'Department', 'Sales')
    await xferDlg1.locator('#transfer-reason').fill('Assigned to Sales')
    await xferDlg1.locator('button[type="submit"]:has-text("Transfer")').click()
    await until('row transfer dialog closed', async () => (await page.locator('[role="dialog"]', { hasText: 'Transfer employee' }).count()) === 0, 60000)
    await until('ui.test1 moved to Sales in Adajan', async () => {
      const txt = await page.locator('tbody tr', { hasText: 'ui.test1@g2g-demo.example' }).first().innerText()
      return txt.includes('Adajan') && txt.includes('Sales')
    }, 60000)
    check('10.3b Row menu transfer updates ui.test1 to Adajan · Sales', (await h.text()).includes('Employee transferred.'))

    // Open ui.test1 drawer -> click Transfer in header -> move to Pal + Accounts ("Relocated to Pal")
    await page.locator('tbody tr', { hasText: 'ui.test1@g2g-demo.example' }).first().click()
    const drawer = page.locator('[role="dialog"]').last()
    const drawerTransferBtn = drawer.locator('button', { hasText: /^\s*Transfer\s*$/ })
    await drawerTransferBtn.waitFor({ state: 'visible', timeout: 90000 })
    await drawerTransferBtn.click()
    const xferDlg2 = page.locator('[role="dialog"]', { hasText: 'Transfer employee' }).last()
    await xferDlg2.locator('#transfer-reason').waitFor({ state: 'visible' })
    check('10.4a Drawer Transfer dialog shows From: Adajan · Sales', (await xferDlg2.innerText()).includes('Adajan · Sales'))
    await h.readAndPick(xferDlg2, 'Center', 'Pal')
    await h.readAndPick(xferDlg2, 'Department', 'Accounts')
    await xferDlg2.locator('#transfer-reason').fill('Relocated to Pal')
    const [xferResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/transfer') && r.request().method() === 'POST', { timeout: 60000 }),
      xferDlg2.locator('button[type="submit"]:has-text("Transfer")').click(),
    ])
    const xferJson = await xferResp.json()
    check('10.4b Drawer transfer returns server message "Employee transferred."', xferJson?.status === 1 && xferJson?.message === 'Employee transferred.', xferJson?.message)
    await until('drawer transfer dialog closed', async () => (await page.locator('[role="dialog"]', { hasText: 'Transfer employee' }).count()) === 0, 60000)
    await until('drawer header updated to Pal and Accounts', async () => {
      const t = await drawer.innerText()
      return t.includes('• Pal') && t.includes('• Accounts')
    }, 60000)
    check('10.4c Drawer header updates live to • Accounts • Pal', true)

    // Transfer History tab
    await drawer.locator('button:has-text("Transfer History")').click()
    await until('transfer history loaded', async () => {
      const t = await drawer.innerText()
      return !t.includes('Loading transfer history...') && t.includes('Relocated to Pal')
    }, 60000)
    const histText = await drawer.innerText()
    check(
      '10.4d Transfer History tab shows Adajan -> Pal, Sales -> Accounts, and "Relocated to Pal"',
      histText.includes('Adajan') && histText.includes('Pal') && histText.includes('Sales') && histText.includes('Accounts') && histText.includes('Relocated to Pal'),
    )
    await drawer.locator('button:has(span.sr-only:has-text("Close"))').first().click()
    await until('drawer closed', async () => (await page.locator('[role="dialog"]').count()) === 0, 30000)

    // Filter by Center = Pal -> shows ui.test1, excludes ui.test2/ui.test3
    await page.fill('input[placeholder="Search..."]', '')
    await pickFilter('Center', 'Pal')
    await until('Pal filter applied', async () => {
      const has1 = (await page.locator('tbody tr', { hasText: 'ui.test1@g2g-demo.example' }).count()) === 1
      const has2 = (await page.locator('tbody tr', { hasText: 'ui.test2@g2g-demo.example' }).count()) > 0
      const has3 = (await page.locator('tbody tr', { hasText: 'ui.test3@g2g-demo.example' }).count()) > 0
      return has1 && !has2 && !has3
    }, 60000)
    check('10.5 Center filter "Pal" shows ui.test1 and excludes Adajan employees (ui.test2, ui.test3)', true)

    // BulkActionsBar skip reporting: select ui.test1 (in Accounts@Pal) and bulk-assign to Adajan -> skipped reason surfaced
    await page.locator('tbody tr', { hasText: 'ui.test1@g2g-demo.example' }).first().locator('input[type="checkbox"]').check()
    const bulkBar1 = page.locator('div.rounded-lg.border', { hasText: '1 selected' }).first()
    await bulkBar1.waitFor({ state: 'visible', timeout: 30000 })
    await h.readAndPick(bulkBar1, 'Assign center', 'Adajan')
    await bulkBar1.locator('button:has-text("Assign")').click()
    await until('bulk skip notice shown', async () => {
      const t = await h.text()
      return t.includes('Skipped (1):') && /department|Accounts|Pal/i.test(t)
    }, 60000)
    const noticeLine = await page.locator('div.rounded-lg.border', { hasText: 'Skipped (1):' }).first().innerText()
    check('10.6 BulkActionsBar surfaces skipped employee and server reason in page notice', true, noticeLine.slice(0, 120))
    await h.shot('step10-directory')
  },
  // STEP 11: Organization Profile tabs (Profile, Institutes for group admin, Centers, Structure) + institute switch.
  async step11(page, h) {
    const ORG_PROFILE_URL = '/module/organizational-management/organization-setup/organization-profile'

    const A = (await h.api('POST', '/api/org-locations', { name: 'Adajan', code: 'SRT-ADJ' })).data.id
    const P = (await h.api('POST', '/api/org-locations', { name: 'Pal', code: 'SRT-PAL' })).data.id
    const palUpd = await h.api('PUT', '/api/org-locations/' + P, { name: 'Pal', code: 'SRT-PAL', status: 0 })
    const salesRes = await h.api('POST', '/api/departments-management', { department: 'Sales', location_id: A })
    await h.api('POST', '/api/departments-management', { department: 'Org Wide HR' })
    const refSetup = await h.api('GET', '/api/employees-management/reference-data')
    const profileId = refSetup?.data?.user_profiles?.[0]?.id
    const empRes = await h.api('POST', '/api/employees-management', {
      first_name: 'UiTest',
      last_name: 'Struct',
      email: 'ui.test.struct@g2g-demo.example',
      user_profile_id: profileId,
      department_id: salesRes?.data?.id,
      location_id: A,
    })
    check(
      '11.0 (setup) Adajan (active) with Sales + 1 ui.test employee, Pal (inactive), and Org Wide HR exist',
      Boolean(A && P && palUpd?.status === 1 && salesRes?.data?.id && empRes?.status === 1),
    )

    // Institute admin view
    await page.goto(FRONT + ORG_PROFILE_URL, { waitUntil: 'domcontentloaded', timeout: 240000 })
    await page.waitForSelector('[role="tablist"] [role="tab"]', { timeout: 240000 })
    await sleep(1000)
    const adminTabs = (await page.locator('[role="tablist"] [role="tab"]').allInnerTexts()).map((t) => t.trim())
    check(
      '11.1 Institute admin sees exactly 3 tabs (Profile, Centers, Structure) and no Institutes tab',
      adminTabs.length === 3 &&
        adminTabs.includes('Profile') &&
        adminTabs.includes('Centers') &&
        adminTabs.includes('Structure') &&
        !adminTabs.includes('Institutes'),
      adminTabs.join(' | '),
    )

    // Centers tab + Manage centers navigation
    await page.locator('[role="tab"]', { hasText: 'Centers' }).click()
    await until('Centers summary loaded', async () => {
      const t = await h.text()
      return !t.includes('Loading centers...') && t.includes('Adajan') && t.includes('Pal')
    }, 60000)
    const centersText = await h.text()
    check(
      '11.2a Centers tab shows Adajan (Active, 1 departments, 1 people) and Pal (Inactive)',
      centersText.includes('Adajan') &&
        centersText.includes('Active') &&
        centersText.includes('Pal') &&
        centersText.includes('Inactive') &&
        centersText.includes('1 departments') &&
        centersText.includes('1 people'),
    )
    await page.locator('button:has-text("Manage centers")').click()
    await until('navigated to Centers page', async () => new URL(page.url()).pathname.endsWith('/centers'), 60000)
    await page.waitForSelector('button:has-text("Add Center")', { timeout: 60000 })
    check('11.2b "Manage centers" routes to /centers', true)

    // Back to Organization Profile -> Structure tab
    await page.goto(FRONT + ORG_PROFILE_URL, { waitUntil: 'domcontentloaded', timeout: 240000 })
    await page.locator('[role="tab"]', { hasText: 'Structure' }).waitFor({ state: 'visible', timeout: 60000 })
    await page.locator('[role="tab"]', { hasText: 'Structure' }).click()
    await until('Structure tree loaded', async () => {
      const t = await h.text()
      return !t.includes('Loading organization structure...') && t.includes('Adajan') && t.includes('Org Wide HR')
    }, 60000)
    const structText = await h.text()
    check(
      '11.3a Structure tab shows Branch 1, Adajan (1 department · 1 people, Sales), Pal (Inactive), Org Wide HR, and No center count',
      /G2G Demo Branch 1/i.test(structText) &&
        structText.includes('Adajan') &&
        structText.includes('1 department · 1 people') &&
        structText.includes('Sales') &&
        structText.includes('Pal') &&
        structText.includes('Inactive') &&
        structText.includes('Org Wide HR') &&
        /No center:\s*\d+\s*people/.test(structText),
    )

    // Expand/collapse Adajan node in Structure tree
    const adajanToggle = page.locator('button[aria-expanded]', { hasText: 'Adajan' }).first()
    await adajanToggle.click()
    await until('Adajan collapsed', async () => (await adajanToggle.getAttribute('aria-expanded')) === 'false', 10000)
    await adajanToggle.click()
    await until('Adajan expanded', async () => (await adajanToggle.getAttribute('aria-expanded')) === 'true', 10000)
    check('11.3b Structure tree expand/collapse toggles Adajan cleanly', true)
    await h.shot('step11-admin-structure')

    // Group admin view: clear storage & cookies, sign in as demo.group.admin@g2g-demo.example
    const GROUP_EMAIL = 'demo.group.admin@g2g-demo.example'
    await page.context().clearCookies()
    await page.evaluate(() => {
      localStorage.clear()
      sessionStorage.clear()
    })
    await page.goto(FRONT + '/login', { waitUntil: 'domcontentloaded', timeout: 240000 })
    await page.waitForSelector('#email', { timeout: 240000 })
    await until('group login fields to hold values', async () => {
      await page.fill('#email', GROUP_EMAIL)
      await page.fill('input[type="password"]', PW)
      await sleep(1500)
      return (await page.inputValue('#email')) === GROUP_EMAIL && (await page.inputValue('input[type="password"]')).length === PW.length
    }, 120000)
    await page.click('button[type="submit"]')
    await until(
      'group admin sign-in to finish',
      async () => !new URL(page.url()).pathname.startsWith('/login') && (await page.evaluate(() => !!localStorage.getItem('userData'))),
      240000,
    )

    await page.goto(FRONT + ORG_PROFILE_URL, { waitUntil: 'domcontentloaded', timeout: 240000 })
    await until('4 tabs visible for group admin', async () => {
      const tabs = await page.locator('[role="tablist"] [role="tab"]').allInnerTexts()
      return tabs.length === 4 && tabs.some((t) => t.trim() === 'Institutes')
    }, 60000)
    const groupTabs = (await page.locator('[role="tablist"] [role="tab"]').allInnerTexts()).map((t) => t.trim())
    check(
      '11.4 Group admin sees all 4 tabs (Profile, Institutes, Centers, Structure)',
      groupTabs.includes('Profile') && groupTabs.includes('Institutes') && groupTabs.includes('Centers') && groupTabs.includes('Structure'),
      groupTabs.join(' | '),
    )

    // Structure tab as group admin shows organization + branches
    await page.locator('[role="tab"]', { hasText: 'Structure' }).click()
    await until('group structure loaded', async () => {
      const t = await h.text()
      return !t.includes('Loading organization structure...') && /Branch 1/i.test(t) && /Branch 2/i.test(t) && /Branch 3/i.test(t)
    }, 60000)
    const groupStructText = await h.text()
    check(
      '11.5 Group admin Structure tab shows G2G Demo Institute (Group) and Branches 1, 2, 3',
      /G2G Demo Institute/i.test(groupStructText) && /Branch 1/i.test(groupStructText) && /Branch 2/i.test(groupStructText) && /Branch 3/i.test(groupStructText),
    )

    // Institutes tab -> verify Group HQ + 3 branches -> Open Branch 1 -> verify session switches to sub_institute_id === 19
    await page.locator('[role="tab"]', { hasText: 'Institutes' }).click()
    await until('Institutes tab loaded', async () => {
      const t = await h.text()
      return !t.includes('Loading institutes...') && /Branch 1/i.test(t) && /Branch 2/i.test(t) && /Branch 3/i.test(t)
    }, 60000)
    const instText = await h.text()
    check(
      '11.6a Institutes tab lists G2G Demo Institute (Group) and all 3 branches with counts',
      /G2G Demo Institute/i.test(instText) && /Group HQ/i.test(instText) && /Branch 1/i.test(instText) && /Branch 2/i.test(instText) && /Branch 3/i.test(instText),
    )

    const branch1Card = page.locator('div.rounded-xl', { hasText: 'G2G Demo Branch 1' }).filter({ has: page.locator('button:has-text("Open")') }).last()
    await branch1Card.locator('button:has-text("Open")').click()
    await until(
      'session switched to Branch 1 (sub_institute_id === 19)',
      async () => {
        const subId = await page.evaluate(() => {
          try {
            return Number(JSON.parse(localStorage.getItem('userData') || 'null')?.sub_institute_id)
          } catch {
            return 0
          }
        })
        return subId === 19 && new URL(page.url()).pathname.startsWith('/dashboard')
      },
      120000,
    )
    check('11.6b Clicking Open on Branch 1 switches session to sub_institute_id === 19', true)

    await page.goto(FRONT + ORG_PROFILE_URL, { waitUntil: 'domcontentloaded', timeout: 240000 })
    await page.locator('[role="tab"]', { hasText: 'Centers' }).waitFor({ state: 'visible', timeout: 60000 })
    await page.locator('[role="tab"]', { hasText: 'Centers' }).click()
    await until('Branch 1 centers visible after switch', async () => {
      const t = await h.text()
      return !t.includes('Loading centers...') && t.includes('Adajan') && t.includes('Pal')
    }, 60000)
    check('11.6c Switched session Centers tab reflects Branch 1 (Adajan & Pal)', true)
    await h.shot('step11-group-switched')
  },
  // STEP 12: HR Dashboard Center filter + diagnostics notice.
  async step12(page, h) {
    const A = (await h.api('POST', '/api/org-locations', { name: 'Adajan', code: 'SRT-ADJ' })).data.id
    const P = (await h.api('POST', '/api/org-locations', { name: 'Pal', code: 'SRT-PAL' })).data.id
    const salesRes = await h.api('POST', '/api/departments-management', { department: 'Sales', location_id: A })
    const accountsRes = await h.api('POST', '/api/departments-management', { department: 'Accounts', location_id: P })
    const refSetup = await h.api('GET', '/api/employees-management/reference-data')
    const profileId = refSetup?.data?.user_profiles?.[0]?.id
    const empRes = await h.api('POST', '/api/employees-management', {
      first_name: 'UiTest',
      last_name: 'HrDash',
      email: 'ui.test.hr@g2g-demo.example',
      user_profile_id: profileId,
      department_id: salesRes?.data?.id,
      location_id: A,
    })
    check(
      '12.0 (setup) Adajan (with Sales + 1 ui.test employee) and Pal (with Accounts, 0 employees) exist',
      Boolean(A && P && salesRes?.data?.id && accountsRes?.data?.id && empRes?.status === 1),
    )

    await page.goto(FRONT + '/dashboard', { waitUntil: 'domcontentloaded', timeout: 240000 })
    const centerCombo = page.locator('button[role="combobox"][aria-label="Center"]')
    await centerCombo.waitFor({ state: 'visible', timeout: 240000 })
    const headcountVal = page.locator('p:text-is("Total Employees")').locator('..').locator('span.text-2xl')
    const attendanceVal = page.locator('p:text-is("Attendance Today")').locator('..').locator('span.text-2xl')
    await headcountVal.waitFor({ state: 'visible', timeout: 120000 })
    await until('Center filter enabled with All centers', async () => !(await centerCombo.isDisabled()) && (await h.comboText(page, 'Center')) === 'All centers', 60000)

    const bodyInit = await h.text()
    const initialHeadcount = Number((await headcountVal.innerText()).replace(/,/g, ''))
    check(
      '12.1a Center filter "All centers" is enabled and visible (not "All Locations — n/a")',
      !bodyInit.includes('All Locations — n/a') && (await h.comboText(page, 'Center')) === 'All centers',
    )
    check(
      '12.1b Initial Total Employees >= 7 and "people have no center" notice is hidden',
      initialHeadcount >= 7 && !/people have no center/i.test(bodyInit),
      `initial=${initialHeadcount}`,
    )

    // Pick Adajan -> headcount drops to 1, Sales in department distribution, attendance updates, unassigned notice shows
    const [adajanSumResp] = await Promise.all([
      page.waitForResponse((r) => r.url().includes('/api/dashboard/hr/summary') && r.url().includes('location_id=' + A), { timeout: 60000 }),
      h.readAndPick(page, 'Center', 'Adajan'),
    ])
    const adajanSumJson = await adajanSumResp.json()
    const expectedWithoutCenter = adajanSumJson?.data?.diagnostics?.employees_without_center
    await until('Adajan headcount updates to 1', async () => (await headcountVal.innerText()).trim() === '1', 60000)
    await until('without-center notice appears', async () => /\d+\s+people have no center/i.test(await h.text()), 30000)
    const adajanBody = await h.text()
    const deptWidgetText = await page.locator('h2:text-is("Top Departments by Headcount")').locator('../..').innerText()
    const hasHc1 = (await headcountVal.innerText()).trim() === '1'
    const hasSalesDept = deptWidgetText.includes('Sales')
    const hasAttVis = await attendanceVal.isVisible()
    const hasNoCenterNote = adajanBody.includes(`${expectedWithoutCenter} people have no center`)
    check(
      '12.2 Picking "Adajan" filters Total Employees to 1, shows Sales in department distribution, renders Attendance Today, and shows "N people have no center"',
      hasHc1 && hasSalesDept && hasAttVis && hasNoCenterNote,
      `hc1=${hasHc1} sales=${hasSalesDept} att=${hasAttVis} note=${hasNoCenterNote} without_center=${expectedWithoutCenter}`,
    )

    // Pick Pal -> headcount drops to 0
    await Promise.all([
      page.waitForResponse((r) => r.url().includes('/api/dashboard/hr/summary') && r.url().includes('location_id=' + P), { timeout: 60000 }),
      h.readAndPick(page, 'Center', 'Pal'),
    ])
    await until('Pal headcount updates to 0', async () => (await headcountVal.innerText()).trim() === '0', 60000)
    check('12.3 Picking "Pal" filters Total Employees to 0', true)

    // Pick All centers -> restores initial headcount and hides unassigned notice
    await h.readAndPick(page, 'Center', 'All centers')
    await until('All centers restores headcount', async () => Number((await headcountVal.innerText()).replace(/,/g, '')) === initialHeadcount, 60000)
    await until('without-center notice hidden', async () => !/people have no center/i.test(await h.text()), 30000)
    check('12.4 Picking "All centers" restores initial headcount and hides "people have no center" notice', true, `restored=${initialHeadcount}`)
    await h.shot('step12-hr-dashboard')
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
