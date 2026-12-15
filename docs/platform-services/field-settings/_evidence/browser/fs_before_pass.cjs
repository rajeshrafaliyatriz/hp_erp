/* THE "BEFORE" PASS (15 Dec 2026): today's Field settings, Add Employee and Edit Employee in real Chromium, as a first-time administrator of sentinel organisation A.
 * Creates the owner's example field THROUGH TODAY'S SCREEN, then looks for it in Add Employee (the 6-step sheet) and Edit Employee > Additional Details, then removes it through the screen.
 * Nothing is inserted by hand. No employee is created (the Add sheet is walked to Review and closed). Screenshots go to D:/dev/fs-browser-2026-12-15 (outside the repo);
 * the results (no tokens) are written beside this script.
 *   node Docs/platform-services/field-settings/_evidence/browser/fs_before_pass.cjs
 */
const lib = require('./fs_browser_lib.cjs')
const { fs, path } = lib

const results = { started: new Date().toISOString(), web: lib.WEB, steps: [], problems: {} }
const note = (step, data) => { results.steps.push({ step, ...data }); console.log(step, JSON.stringify(data).slice(0, 300)) }
const text = (page) => page.evaluate(() => document.body.innerText || '')

async function run() {
  const browser = await lib.launch()
  try {
    // ---------- 1. Today's Field settings, 1440 and 390 ----------
    const { page, problems } = await lib.signedIn(browser, 'a_admin', 1440, 900)
    page.on('dialog', (d) => d.accept())
    await lib.open(page, '/platform-services/fields-configuration', 'button:has-text("Add field")')
    const t1 = await text(page)
    note('1 fields page 1440', { shot: await lib.shot(page, '01-field-settings-before', 1440), words: t1.length, mentions: { Record: /Record/.test(t1), FieldName: /Field name/.test(t1), StoredValue: /Stored value/.test(t1), Pattern: /Pattern an answer/.test(t1), SortOrder: /Sort order/.test(t1) } })
    note('1b axe', { violations: await lib.axe(page) })
    note('1c measure', await lib.measure(page))

    // ---------- 2. Create the owner's example field through today's screen ----------
    await page.getByRole('button', { name: /add field/i }).click()
    await page.waitForSelector('text=New field', { timeout: 30000 })
    note('2a form open', { shot: await lib.shot(page, '02-add-field-form-before', 1440) })
    await page.locator('label:has-text("Field name") input').fill('emergency_contact')
    await page.locator('label:has-text("Label shown on the form") input').fill('Emergency Contact Number')
    await page.getByRole('button', { name: /save field/i }).click()
    await page.waitForSelector('text=Field added.', { timeout: 60000 })
    note('2b saved', { shot: await lib.shot(page, '03-field-created-before', 1440), rowShown: /Emergency Contact Number/.test(await text(page)) })

    // ---------- 3. Add Employee: walk the six steps and look for the field ----------
    let dirRoute = '/module/organizational-management/user-management/employee-directory'
    try { await lib.open(page, dirRoute, 'button:has-text("Add Employee")', 120000) } catch { dirRoute = '/organization/employees'; await lib.open(page, dirRoute, 'button:has-text("Add Employee")', 120000) }
    note('3a directory', { route: dirRoute, shot: await lib.shot(page, '04-directory-before', 1440) })
    await page.getByRole('button', { name: /add employee/i }).first().click()
    await page.waitForSelector('#add-first_name', { timeout: 60000 })
    const seen = []
    const stepText = async (n) => { const t = await text(page); seen.push({ step: n, emergency: /Emergency/i.test(t), additional: /Additional details/i.test(t) }); return t }
    await stepText(1)
    note('3b add step 1', { shot: await lib.shot(page, '05-add-employee-step1-before', 1440) })
    await page.locator('#add-first_name').fill('Before')
    await page.locator('#add-last_name').fill('Pass')
    await page.locator('#add-email').fill('before.pass@fs-test.invalid')
    const next = async () => { await page.getByRole('button', { name: /^next/i }).click(); await lib.sleep(700) }
    await next(); await stepText(2)
    // User profile is required on step 2: open the custom select and take the first option
    try {
      await page.locator('text=Select profile...').first().click({ timeout: 8000 })
      await page.locator('[role=option]').first().click({ timeout: 8000 })
    } catch (e) { note('3c profile select', { problem: String(e).slice(0, 160) }) }
    await next(); await stepText(3)
    await next(); await stepText(4)
    await next(); await stepText(5)
    await next(); await stepText(6)
    note('3d add steps', { seen, shotReview: await lib.shot(page, '06-add-employee-review-before', 1440), reachedReview: /Review/i.test(await text(page)) })
    await page.keyboard.press('Escape')
    await lib.sleep(800)

    // ---------- 4. Edit Employee: Personal Information > Additional Details ----------
    try {
      await page.locator('table tbody tr').first().click({ timeout: 15000 })
      await page.waitForSelector('text=Personal Information', { timeout: 60000 })
      await page.locator('text=Personal Information').first().click()
      await lib.sleep(2500)
      await lib.settle(page, 30000)
      const hasTab = await page.locator('text=Additional Details').count()
      note('4a edit employee', { hasAdditionalDetails: hasTab > 0, shot: await lib.shot(page, '07-edit-employee-before', 1440) })
      if (hasTab > 0) {
        await page.locator('text=Additional Details').first().click()
        await lib.sleep(1500)
        note('4b additional details', { fieldShown: /Emergency Contact Number/.test(await text(page)), shot: await lib.shot(page, '08-additional-details-before', 1440) })
      }
    } catch (e) { note('4 edit employee', { problem: String(e).slice(0, 200) }) }

    // ---------- 5. The same Field settings screen at 390 ----------
    const small = await lib.signedIn(browser, 'a_admin', 390, 844)
    await lib.open(small.page, '/platform-services/fields-configuration', 'button:has-text("Add field")')
    note('5 fields page 390', { shot: await lib.shot(small.page, '09-field-settings-before', 390), measure: await lib.measure(small.page) })
    results.problems.mobile = { page: small.problems.page, console: small.problems.console.slice(0, 5) }
    await small.context.close()

    // ---------- 6. Remove the example field through the screen (so the next pass can create it again) ----------
    await lib.open(page, '/platform-services/fields-configuration', 'button:has-text("Add field")')
    await page.getByRole('button', { name: /remove emergency contact number/i }).click()
    await page.waitForSelector('text=Field removed.', { timeout: 60000 })
    note('6 removed', { shot: await lib.shot(page, '10-field-removed-before', 1440) })

    results.problems.desktop = { page: problems.page, console: problems.console.slice(0, 10), requests: problems.requests.slice(0, 20) }
    results.api_calls = [...new Set(problems.calls.map((c) => c.replace(/\/\d+/g, '/{id}')))].slice(0, 80)
  } catch (e) {
    results.fatal = String(e).slice(0, 400)
    console.error('FATAL', results.fatal)
  } finally {
    results.finished = new Date().toISOString()
    fs.writeFileSync(path.join(__dirname, 'before-pass-results.json'), JSON.stringify(results, null, 2))
    await browser.close()
  }
}
run()
