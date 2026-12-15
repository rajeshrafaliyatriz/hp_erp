/* THE "AFTER" PASS, part 1 (15 Dec 2026): the owner's own example through the REAL screens in real Chromium, as real sentinel people with real tokens. Nothing is inserted by hand and no
 * source is changed for a demonstration.
 *
 *   1. Administrator of organisation A adds "Employee Identification" (short text) and "Emergency Contact Number" (phone number) in Field settings.
 *   2. Administrator of organisation B adds "Professional Registration Number" (short text).
 *   3. The HR person of A opens Add Employee: A's two fields are there (and B's is not); a bad phone number is refused beside the field; the employee is created with both answers.
 *   4. B's and C's administrators open Add Employee: B sees only its own field, C sees none.
 * The database is read afterwards by fs_after_verify.php. No message is sent: the sentinel organisations are not on the mail allowlist, so the invite comes back as a link.
 *
 *   node Docs/platform-services/field-settings/_evidence/browser/fs_after_pass.cjs            all steps
 *   STEPS=1,3 node ...                                                                         only those steps
 */
const lib = require('./fs_browser_lib.cjs')
const { fs, path } = lib

const only = process.env.STEPS ? process.env.STEPS.split(',').map((s) => s.trim()) : null
const results = { started: new Date().toISOString(), web: lib.WEB, checks: [], steps: [], problems: {} }
const run = (n) => !only || only.includes(String(n))
const check = (name, ok, detail) => { results.checks.push({ name, ok: Boolean(ok), detail: detail === undefined ? undefined : String(detail).slice(0, 240) }); console.log(ok ? '  ok  ' : '  FAIL', name, ok ? '' : (detail === undefined ? '' : '-> ' + String(detail).slice(0, 200))) }
const say = (m) => { results.steps.push(m); console.log('\n#', m) }
const text = (page) => page.evaluate(() => document.body.innerText || '')
const DIRECTORY = ['/module/organizational-management/user-management/employee-directory', '/organization/employees']

/** Adds a field on the Employee record through the editor, the way a first-time administrator would. */
async function addField(page, { section = 'Additional details', name, typeTitle, required = false, label }) {
  if (await page.getByText(name, { exact: true }).count() > 0) { console.log('  (already there, not made again:', name + ')'); return null }   // the pass can be run again
  await page.getByRole('button', { name: `Add field to ${section}` }).click()
  const panel = page.getByRole('dialog')
  await panel.waitFor({ timeout: 30000 })
  await panel.getByLabel(/^Name/).fill(name)
  await panel.locator('label', { hasText: typeTitle }).first().click()
  if (required) await panel.getByRole('checkbox', { name: /Required/ }).check()
  await lib.shot(page, `${label}-panel`, 1440)
  await panel.getByRole('button', { name: 'Save and show' }).click()
  await page.waitForSelector(`text=Saved. “${name}”`, { timeout: 60000 }).catch(() => page.waitForSelector(`text=Saved. "${name}"`, { timeout: 20000 }))
  const said = (await panel.innerText()).replace(/\s+/g, ' ')
  await lib.shot(page, `${label}-saved`, 1440)
  await panel.getByRole('button', { name: 'Done' }).click()   // the panel stays open to say where the field now shows; Done closes it
  await panel.waitFor({ state: 'detached', timeout: 30000 }).catch(() => {})
  await lib.settle(page, 30000)
  return said
}

/** Opens the Directory and the Add Employee sheet and fills the three required boxes of step 1. */
async function openAddEmployee(page, label) {
  let opened = false
  for (const route of DIRECTORY) {
    try { await lib.open(page, route, 'button:has-text("Add Employee")', 120000); opened = true; break } catch { /* try the next address */ }
  }
  if (!opened) throw new Error('the Directory did not open')
  await page.getByRole('button', { name: /add employee/i }).first().click()
  await page.waitForSelector('#add-first_name', { timeout: 60000 })
  await lib.sleep(1500)   // the sheet's own fields load
  await lib.shot(page, `${label}-wizard-step1`, 1440)
}

async function walkToStep5(page, who) {
  await page.locator('#add-first_name').fill('Meera')
  await page.locator('#add-last_name').fill('Shah ' + who)
  await page.locator('#add-email').fill(`meera.${who}.${Date.now()}@fs-test.invalid`)
  const next = async () => { await page.getByRole('button', { name: /^next step/i }).click(); await lib.sleep(800) }
  await next()                                                                  // -> 2
  // a role the HR person may hand out: Roles and Permissions (RP-021) refuses HR giving an Administrator role, so take the Employee profile, never the first one in the list
  await page.locator('text=Select profile...').first().click({ timeout: 15000 })
  const options = page.locator('[role=option]')
  const names = await options.allInnerTexts()
  let pick = names.findIndex((n) => /employee/i.test(n))
  if (pick < 0) pick = names.length - 1
  console.log('  profiles offered:', JSON.stringify(names), '-> taking', JSON.stringify(names[pick]))
  await options.nth(pick).click({ timeout: 15000 })
  await next()                                                                  // -> 3
  await next()                                                                  // -> 4
  await next()                                                                  // -> 5
  await lib.sleep(800)
}

async function main() {
  const browser = await lib.launch()
  try {
    // ── 1. A's administrator makes two fields ───────────────────────────────────────────────────────────────────────────────────────────────
    if (run(1)) {
      say('1. administrator of A adds two fields in Field settings')
      const { page, problems } = await lib.signedIn(browser, 'a_admin', 1440, 900)
      await lib.open(page, '/platform-services/fields-configuration', 'text=Add your own questions to a form')
      check('1a the editor opens on the Employee record, on the Add employee screen', /Add employee/.test(await text(page)) && /Employee/.test(await text(page)))
      const said1 = await addField(page, { name: 'Employee Identification', typeTitle: 'Short text', label: 'after-01a' })
      if (said1) check('1b2 the panel says where it now shows', /is now on Add employee/.test(said1), said1)
      check('1b "Employee Identification" shows in the list after saving', /Employee Identification/.test(await text(page)))
      await lib.shot(page, 'after-01b-first-field', 1440)
      const said2 = await addField(page, { name: 'Emergency Contact Number', typeTitle: 'Phone number', label: 'after-01c' })
      const t = await text(page)
      check('1c both fields are listed', /Employee Identification/.test(t) && /Emergency Contact Number/.test(t))
      if (said2) check('1d the panel says where it now shows', /is now on Add employee/.test(said2), said2)
      await lib.shot(page, 'after-01d-two-fields', 1440)
      results.problems.step1 = { page: problems.page.slice(0, 5), console: problems.console.slice(0, 5), requests: problems.requests.slice(0, 8) }
      await page.context().close()
    }

    // ── 2. B's administrator makes one ──────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(2)) {
      say('2. administrator of B adds a field')
      const { page } = await lib.signedIn(browser, 'b_admin', 1440, 900)
      await lib.open(page, '/platform-services/fields-configuration', 'text=Add your own questions to a form')
      const before = await text(page)
      check('2a B does not see A\'s fields', !/Employee Identification|Emergency Contact Number/.test(before))
      await addField(page, { name: 'Professional Registration Number', typeTitle: 'Short text', label: 'after-02a' })
      check('2b B\'s field is listed', /Professional Registration Number/.test(await text(page)))
      await page.context().close()
    }

    // ── 3. A's HR person uses Add Employee ──────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(3)) {
      say('3. HR person of A opens Add Employee')
      const { page, problems } = await lib.signedIn(browser, 'a_hr', 1440, 900)
      await openAddEmployee(page, 'after-03a')
      check('3a the Add employee sheet is open', await page.locator('#add-first_name').count() > 0)
      await walkToStep5(page, 'a')
      const step5 = await text(page)
      check('3b A\'s two fields are on the last step, under "Additional details"', /Additional details/.test(step5) && /Employee Identification/.test(step5) && /Emergency Contact Number/.test(step5))
      check('3c B\'s field is not there', !/Professional Registration Number/.test(step5))
      await lib.shot(page, 'after-03b-wizard-step5', 1440)

      // a bad phone number is refused beside the field, and the step does not move
      await page.getByLabel('Emergency Contact Number').fill('abc')
      await page.getByLabel('Employee Identification').fill('EMP-0042')
      await page.getByRole('button', { name: /^next step/i }).click()
      await lib.sleep(900)
      const refused = await text(page)
      check('3d a bad phone number is refused with a sentence and the step stays', /Enter a phone number such as/.test(refused) && /Attendance/.test(refused) && !/Create Employee/.test(refused), refused.slice(0, 120))
      await lib.shot(page, 'after-03c-bad-phone', 1440)

      await page.getByLabel('Emergency Contact Number').fill('+91 98200 12345')
      // the organisation has no default week and the wizard's own rule wants one working day: tick Monday, then copy it to Tuesday-Friday
      await page.getByRole('checkbox', { name: /Monday/ }).check()
      await page.getByRole('button', { name: /Apply Monday to Tue/ }).click()
      await page.getByRole('button', { name: /^next step/i }).click()
      await lib.sleep(1200)
      const review = await text(page)
      check('3e Review lists the organisation\'s own answers', /additional details/i.test(review) && /EMP-0042/.test(review) && /\+91 98200 12345/.test(review))
      await lib.shot(page, 'after-03d-review', 1440)

      await page.getByRole('button', { name: /create employee/i }).click()
      const closed = await page.waitForSelector('#add-first_name', { state: 'detached', timeout: 90000 }).then(() => true).catch(() => false)
      await lib.sleep(3000)
      const after = await text(page)
      check('3f the sheet closed after Create Employee', closed, (await page.locator('[role=alert], .text-destructive').allInnerTexts()).join(' | ').slice(0, 200))
      check('3g the new person is in the Directory list', /Meera Shah a/.test(after), after.slice(0, 160))
      await lib.shot(page, 'after-03e-created', 1440)
      results.problems.step3 = { page: problems.page.slice(0, 5), console: problems.console.slice(0, 5), requests: problems.requests.slice(0, 8) }
      await page.context().close()
    }

    // ── 4. B and C see only their own ───────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(4)) {
      for (const [who, expect, others] of [['b_admin', /Professional Registration Number/, /Employee Identification|Emergency Contact Number/], ['c_admin', null, /Employee Identification|Emergency Contact Number|Professional Registration Number/]]) {
        say(`4. ${who} opens Add Employee`)
        const { page } = await lib.signedIn(browser, who, 1440, 900)
        await openAddEmployee(page, `after-04-${who}`)
        await walkToStep5(page, who)
        const t = await text(page)
        if (expect) check(`4 ${who} sees its own field on the last step`, expect.test(t) && /Additional details/.test(t))
        else check(`4 ${who} sees no custom fields and no empty heading`, !/Additional details/.test(t))
        check(`4 ${who} never sees another organisation's field`, !others.test(t))
        await lib.shot(page, `after-04-${who}-step5`, 1440)
        await page.context().close()
      }
    }
  } catch (e) {
    results.fatal = String(e).slice(0, 500)
    console.error('FATAL', results.fatal)
  } finally {
    results.finished = new Date().toISOString()
    results.passed = results.checks.filter((c) => c.ok).length
    results.failed = results.checks.filter((c) => !c.ok).length
    fs.writeFileSync(path.join(__dirname, `after-pass-results${only ? '-' + only.join('') : ''}.json`), JSON.stringify(results, null, 2))
    console.log(`\n${results.passed} checks passed, ${results.failed} failed${results.fatal ? ' (FATAL: ' + results.fatal.slice(0, 120) + ')' : ''}`)
    await browser.close()
  }
}
main()
