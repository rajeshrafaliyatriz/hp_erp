/* THE 16 DECEMBER PASS: what the cold review of 16 Dec made me change, driven through the REAL screens in real Chromium as real sentinel people with real tokens. Nothing is inserted by hand
 * and no source is changed for a demonstration.
 *
 *   1. The editor's tabs for the Employee record are the two forms (Add employee, Edit employee), and both open (no "That screen has no custom fields").
 *   2. A's administrator makes three fields through the panel, each placed in a different place ("Where it shows"): Landmark (Address), Union member number (Employment), Cost centre (Reporting & bank).
 *   3. A's HR person opens Add Employee: each question is on the step its place names (Employment step 2, Address step 3, Reporting & bank step 4).
 *   4. A's HR person opens an employee's Edit sheet: each question is on the part its place maps to; changes Landmark to a formula ("=1+1"), saves, and ONLY that answer travels in the PUT.
 *   5. The Directory's download holds the answer, made safe (starts with an apostrophe), so Excel shows it instead of running it.
 *   6. Suspend on a list that is being searched keeps the search (the list is read again with the text in the box).
 *
 *   node Docs/platform-services/field-settings/_evidence/browser/fs_review_pass.cjs            all steps
 *   STEPS=1,2 node ...                                                                          only those steps
 * Screenshots go OUTSIDE the repository: FS_SHOTS (default D:/dev/fs-browser-2026-12-16).
 */
process.env.FS_SHOTS = process.env.FS_SHOTS || 'D:/dev/fs-browser-2026-12-16'
const lib = require('./fs_browser_lib.cjs')
const { fs } = lib

const only = process.env.STEPS ? process.env.STEPS.split(',').map((s) => s.trim()) : null
const results = { started: new Date().toISOString(), web: lib.WEB, checks: [], steps: [], problems: {} }
const run = (n) => !only || only.includes(String(n))
const check = (name, ok, detail) => { results.checks.push({ name, ok: Boolean(ok), detail: detail === undefined ? undefined : String(detail).slice(0, 300) }); console.log(ok ? '  ok  ' : '  FAIL', name, ok ? '' : (detail === undefined ? '' : '-> ' + String(detail).slice(0, 240))) }
const say = (m) => { results.steps.push(m); console.log('\n#', m) }
const text = (page) => page.evaluate(() => document.body.innerText || '')
const sheetOf = (page) => page.locator('[role=dialog]').last(), sheetText = (page) => sheetOf(page).innerText()
// a formula-looking answer that is new on every run: a run that types what is already stored changes nothing, and an unchanged answer is (rightly) never sent
const FORMULA = '=1+' + (Date.now() % 100000)
const DIRECTORY = ['/module/organizational-management/user-management/employee-directory', '/organization/employees']
const EDITOR = '/platform-services/fields-configuration'
const EDITOR_READY = 'text=Add your own questions to a form'
const EMPLOYEE_ROW = 'Meera Shah a'   // made by the 15 Dec pass in organisation A

async function addField(page, { section, name, typeTitle = 'Short text', label }) {
  if (await page.getByText(name, { exact: true }).count() > 0) { console.log('  (already there, not made again:', name + ')'); return null }
  await page.getByRole('button', { name: `Add field to ${section}` }).click()
  const panel = page.getByRole('dialog')
  await panel.waitFor({ timeout: 30000 })
  await panel.getByLabel(/^Name/).fill(name)
  await panel.locator('label', { hasText: typeTitle }).first().click()
  await panel.getByRole('button', { name: 'Save and show' }).click()
  await page.waitForSelector(`text=Saved. “${name}”`, { timeout: 60000 }).catch(() => page.waitForSelector(`text=Saved. "${name}"`, { timeout: 20000 }))
  const said = (await panel.innerText()).replace(/\s+/g, ' ')
  await panel.getByRole('button', { name: 'Done' }).click()
  await panel.waitFor({ state: 'detached', timeout: 30000 }).catch(() => {})
  await lib.settle(page, 30000)
  return said
}

async function openDirectory(page) {
  let opened = false
  for (const route of DIRECTORY) {
    try { await lib.open(page, route, 'button:has-text("Add Employee")', 120000); opened = true; break } catch { /* next */ }
  }
  if (!opened) throw new Error('the Directory did not open')
  await page.waitForSelector('table tbody tr', { timeout: 60000 }).catch(() => {})
  await lib.sleep(1500)
}

async function openEditSheet(page) {
  await page.locator('table tbody tr', { hasText: EMPLOYEE_ROW }).first().click({ timeout: 30000 })
  await page.waitForSelector('text=Personal Information', { timeout: 60000 })
  await page.locator('text=Personal Information').first().click()
  await lib.sleep(2500)
  await lib.settle(page, 30000)
}

async function main() {
  const browser = await lib.launch()
  try {
    // ── 1. the editor's tabs ───────────────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(1)) {
      say('1. the editor for Employee has the two forms as its tabs, and both open')
      for (const width of [1440, 1024, 390]) {
        const { page, problems } = await lib.signedIn(browser, 'a_admin', width, width === 390 ? 844 : 900)
        await lib.open(page, EDITOR, EDITOR_READY)
        await lib.sleep(1500)
        const tabs = await page.getByRole('tab').allInnerTexts()
        if (width === 1440) {
          check('1a the tabs are exactly "Add employee" and "Edit employee"', JSON.stringify(tabs.map((t) => t.trim())) === JSON.stringify(['Add employee', 'Edit employee']), JSON.stringify(tabs))
          check('1b no tab for the profile or the directory', !tabs.some((t) => /profile|directory/i.test(t)), JSON.stringify(tabs))
          await page.getByRole('tab', { name: 'Edit employee' }).click()
          await lib.settle(page, 90000)
          await lib.sleep(500)
          const t = await text(page)
          check('1c the Edit employee tab opens without the load-failed card', !/That screen has no custom fields/.test(t) && /Personal details/.test(t), t.slice(0, 120))
        }
        await lib.shot(page, 'review-01-editor', width)
        if (width === 1440) results.problems.step1 = { page: problems.page.slice(0, 5), console: problems.console.slice(0, 5), requests: problems.requests.slice(0, 8) }
        await page.context().close()
      }
    }

    // ── 2. three fields, three places ──────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(2)) {
      say('2. A\'s administrator makes three fields through the panel, each in a different place')
      const { page, problems } = await lib.signedIn(browser, 'a_admin', 1440, 900)
      await lib.open(page, EDITOR, EDITOR_READY)
      for (const spec of [
        { section: 'Address', name: 'Landmark', label: 'review-02a' },
        { section: 'Employment', name: 'Union member number', label: 'review-02b' },
        { section: 'Reporting & bank', name: 'Cost centre', label: 'review-02c' },
      ]) {
        const said = await addField(page, spec)
        if (said) check(`2 "${spec.name}" is saved and the panel says where it now shows`, /is now on Add employee/.test(said), said)
      }
      const t = await text(page)
      check('2d all three are listed under their own places', /Landmark/.test(t) && /Union member number/.test(t) && /Cost centre/.test(t))
      await lib.shot(page, 'review-02-three-fields', 1440)
      results.problems.step2 = { page: problems.page.slice(0, 5), console: problems.console.slice(0, 5), requests: problems.requests.slice(0, 8) }
      await page.context().close()
    }

    // ── 3. Add Employee ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(3)) {
      say('3. HR of A opens Add Employee: each question is on the step its place names')
      const { page } = await lib.signedIn(browser, 'a_hr', 1440, 900)
      await openDirectory(page)
      await page.getByRole('button', { name: /add employee/i }).first().click()
      await page.waitForSelector('#add-first_name', { timeout: 60000 })
      await lib.sleep(1500)
      await page.locator('#add-first_name').fill('Review')
      await page.locator('#add-last_name').fill('Pass')
      await page.locator('#add-email').fill(`review.pass.${Date.now()}@fs-test.invalid`)
      const next = async () => { await page.getByRole('button', { name: /^next step/i }).click(); await lib.sleep(900) }
      await next()                                                  // -> step 2, Employment
      let t = await sheetText(page)
      check('3a step 2 (Employment) asks for "Union member number"', /Union member number/.test(t) && !/Landmark/.test(t), t.slice(0, 80))
      await lib.shot(page, 'review-03a-step2', 1440)
      await page.locator('text=Select profile...').first().click({ timeout: 15000 })
      const options = page.locator('[role=option]')
      const names = await options.allInnerTexts()
      let pick = names.findIndex((n) => /employee/i.test(n))
      if (pick < 0) pick = names.length - 1
      await options.nth(pick).click({ timeout: 15000 })
      await next()                                                  // -> step 3, Address
      t = await sheetText(page)
      check('3b step 3 (Address) asks for "Landmark"', /Landmark/.test(t) && !/Union member number/.test(t))
      await lib.shot(page, 'review-03b-step3', 1440)
      await next()                                                  // -> step 4, Reporting & bank
      t = await sheetText(page)
      check('3c step 4 (Reporting & bank) asks for "Cost centre"', /Cost centre/.test(t))
      check('3d HR has no right to Field settings, so no "Add or change custom fields" link is offered', !(await page.getByRole('link', { name: 'Add or change custom fields' }).count()))
      await page.context().close()
    }

    // ── 4. Edit Employee, by part ──────────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(4)) {
      say('4. HR of A opens an employee: each question is on its part; only the changed answer is sent')
      const { page, problems } = await lib.signedIn(browser, 'a_hr', 1440, 900)
      const puts = []
      page.on('request', (r) => {
        if (r.method() === 'PUT' && /employees-management\/\d+/.test(r.url())) { try { puts.push(JSON.parse(r.postData() || '{}')) } catch { puts.push({}) } }
      })
      await openDirectory(page)
      await openEditSheet(page)
      const writes = []
      page.on('request', (r) => { if (r.method() !== 'GET') writes.push(`${r.method()} ${r.url().replace(/^.*\/api/, '/api').slice(0, 70)}`) })
      const showing = async () => (await sheetOf(page).locator('label').allInnerTexts()).map((s) => s.replace(/\*$/, '').trim())
      // the questions arrive after the sheet's own data (this dev server answers its legacy feeds slowly): wait for them instead of reading the sheet too early
      await page.getByRole('button', { name: 'Address', exact: true }).click()
      await sheetOf(page).getByLabel('Landmark').waitFor({ timeout: 60000 }).catch(() => {})
      await page.getByRole('button', { name: 'Personal Details', exact: true }).click(); await lib.sleep(700)
      let labels = await showing()
      check('4a Personal Details shows "Union member number" (Employment maps here on Edit)', labels.includes('Union member number') && !labels.includes('Landmark'), JSON.stringify(labels).slice(0, 200))
      await lib.shot(page, 'review-04a-personal', 1440)
      await page.getByRole('button', { name: 'Address', exact: true }).click(); await lib.sleep(700)
      labels = await showing()
      check('4b Address shows "Landmark"', labels.includes('Landmark'), JSON.stringify(labels).slice(0, 200))
      await lib.shot(page, 'review-04b-address', 1440)
      await page.getByRole('button', { name: 'Reporting', exact: true }).click(); await lib.sleep(700)
      labels = await showing()
      check('4c Reporting shows "Cost centre"', labels.includes('Cost centre'), JSON.stringify(labels).slice(0, 200))

      // change ONE answer to a formula and save: only it travels
      await page.getByRole('button', { name: 'Address', exact: true }).click(); await lib.sleep(500)
      await sheetOf(page).getByLabel('Landmark').fill(FORMULA)
      await page.getByRole('button', { name: /save changes/i }).click()
      await lib.sleep(4500)
      const body = puts[puts.length - 1] || {}
      const sent = body.custom_fields ? Object.keys(body.custom_fields).length : 0
      check('4d the save sends exactly ONE custom answer (the one that changed)', sent === 1, JSON.stringify({ puts: puts.length, custom: body.custom_fields, writes, has_custom_key: 'custom_fields' in body }))
      const screen = await text(page)
      check('4e the save did not end in an error sentence', !/could not be saved|Could not save|is required/i.test(screen), screen.slice(0, 160))
      results.problems.step4 = { page: problems.page.slice(0, 5), console: problems.console.slice(0, 5), requests: problems.requests.slice(0, 8) }
      await page.context().close()
    }

    // ── 5. the download ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(5)) {
      say('5. the Directory download holds the answer, made safe for Excel')
      const { page } = await lib.signedIn(browser, 'a_hr', 1440, 900)
      await openDirectory(page)
      const [download] = await Promise.all([
        page.waitForEvent('download', { timeout: 60000 }),
        page.getByRole('button', { name: 'Export', exact: true }).click(),
      ])
      const file = `${lib.SHOTS}/review-05-employees.csv`
      await download.saveAs(file)
      const csv = fs.readFileSync(file, 'utf-8')
      const header = csv.split('\r\n')[0]
      check('5a the file has a column for each custom field', /Landmark/.test(header) && /Union member number/.test(header) && /Cost centre/.test(header), header.slice(0, 200))
      const line = csv.split('\r\n').find((l) => /Meera/.test(l) && /Shah a/.test(l)) || ''
      check('5b the formula answer is neutralised: it starts with an apostrophe inside the quotes', line.includes('"\'' + FORMULA + '"'), line.slice(0, 260))
      check('5c no cell of the file starts a formula', !csv.split('\r\n').some((l) => /(^|,)"[=@]/.test(l)), '')
      await page.context().close()
    }

    // ── 6. Suspend on a searched list ──────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(6)) {
      say('6. suspending somebody from a list that is being searched keeps the search')
      const { page } = await lib.signedIn(browser, 'a_hr', 1440, 900)
      page.on('dialog', (d) => d.accept())
      await openDirectory(page)
      const total = await page.locator('table tbody tr').count()
      await page.locator('input[placeholder="Search..."]').fill('Meera')
      await lib.sleep(1800)
      await lib.settle(page, 30000)
      const searched = await page.locator('table tbody tr').count()
      check('6a the search narrows the list', searched >= 1 && searched < total, `${searched} of ${total}`)
      const isList = (r) => r.request().method() === 'GET' && /employees-management\?/.test(r.url())
      const menuOfFirstRow = () => page.locator('table tbody tr').first().locator('button').last().click()
      // a row left suspended by an earlier run is put back first, so this run starts from Active
      await menuOfFirstRow()
      await page.getByRole('menu').waitFor({ timeout: 15000 })
      const restore = page.getByRole('menuitem', { name: /Restore Access/ })
      if (await restore.count()) { const back = page.waitForResponse(isList, { timeout: 90000 }).catch(() => null); await restore.click(); await back; await lib.settle(page, 30000) } else { await page.keyboard.press('Escape'); await page.getByRole('menu').waitFor({ state: 'detached', timeout: 15000 }).catch(() => {}) }
      // the Suspend call and then the list read again each take seconds on this dev server: wait for the read, do not guess a delay
      const reread = page.waitForResponse(isList, { timeout: 90000 }).catch(() => null)
      await menuOfFirstRow()
      await page.getByRole('menu').waitFor({ timeout: 15000 })
      await page.getByRole('menuitem', { name: /Suspend Access/ }).click()
      const again = await reread
      await lib.sleep(1500)
      await lib.settle(page, 30000)
      const after = await page.locator('table tbody tr').count()
      check('6b after Suspend the list is still the searched one (not everybody)', !!again && after === searched, `${after} rows, was ${searched}`)
      check('6c the list was read again WITH the search', !!again && /[?&]q=Meera/.test(again.url()), again ? again.url().slice(0, 160) : 'no list read after Suspend')
      await lib.shot(page, 'review-06-after-suspend', 1440)
      // put the sentinel back as it was, and say so
      const back2 = page.waitForResponse(isList, { timeout: 90000 }).catch(() => null)
      await menuOfFirstRow()
      await page.getByRole('menu').waitFor({ timeout: 15000 })
      await page.getByRole('menuitem', { name: /Restore Access/ }).click()
      await back2
      await lib.settle(page, 30000)
      check('6d the person is Active again (the sentinel is as it was)', (await page.locator('table tbody tr').first().innerText()).includes('Active'), '')
      await page.context().close()
    }
  } finally {
    await browser.close()
    results.finished = new Date().toISOString()
    const failed = results.checks.filter((c) => !c.ok)
    console.log(`\n${results.checks.length - failed.length} of ${results.checks.length} checks ok`)
    if (failed.length) console.log('FAILED:', failed.map((c) => c.name).join(' | '))
    const outFile = `${__dirname}/review-pass-results${only ? '-' + only.join('') : ''}.json`
    fs.writeFileSync(outFile, JSON.stringify(results, null, 2))
    console.log('results:', outFile)
  }
}
main().catch((e) => { console.error('FATAL', String(e).slice(0, 600)); process.exitCode = 1 })
