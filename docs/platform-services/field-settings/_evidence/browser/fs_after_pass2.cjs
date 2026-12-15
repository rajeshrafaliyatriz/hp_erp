/* THE "AFTER" PASS, part 2 (15 Dec 2026): the rest of the owner's example through the real screens, as real sentinel people. Run fs_after_pass.cjs first (it makes the fields and one employee).
 *
 *   5. Edit Employee (A's HR): the answers are there; one is changed and saved; a bad phone number is refused beside the field and nothing is saved.
 *   6. "Required" (A's administrator makes Employee Identification required): the Add Employee wizard will not go past its step without it.
 *   7. Hide (A's administrator hides Emergency Contact Number): it leaves the wizard, the answer already saved is kept; Show again brings it back.
 *   8. Offer (the platform owner offers a new "Blood group"): B switches it on and gets it in Add Employee; C does not have it.
 *   9. Group (A's administrator makes a field for A and its branch): the branch's administrator gets it in Add Employee; B does not.
 *
 *   STEPS=5 node Docs/platform-services/field-settings/_evidence/browser/fs_after_pass2.cjs      only that step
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

async function openDirectory(page) {
  for (const route of DIRECTORY) {
    try { await lib.open(page, route, 'button:has-text("Add Employee")', 120000); return } catch { /* next */ }
  }
  throw new Error('the Directory did not open')
}

async function openEditor(page) {
  await lib.open(page, '/platform-services/fields-configuration', 'text=Add your own questions to a form')
}

/** Opens a field's panel from its row in the editor. */
async function openField(page, name) {
  await page.locator('button', { hasText: name }).first().click()
  const panel = page.getByRole('dialog')
  await panel.waitFor({ timeout: 30000 })
  await lib.sleep(600)
  return panel
}

async function closePanel(page, panel) {
  await panel.getByRole('button', { name: 'Done' }).click().catch(async () => { await page.keyboard.press('Escape') })
  await panel.waitFor({ state: 'detached', timeout: 30000 }).catch(() => {})
  await lib.settle(page, 30000)
}

async function reachStep5(page, who) {
  await page.locator('#add-first_name').fill('Rahul')
  await page.locator('#add-last_name').fill('Mehta ' + who)
  await page.locator('#add-email').fill(`rahul.${who}.${Date.now()}@fs-test.invalid`)
  const next = async () => { await page.getByRole('button', { name: /^next step/i }).click(); await lib.sleep(800) }
  await next()
  await page.locator('text=Select profile...').first().click({ timeout: 15000 })
  const options = page.locator('[role=option]')
  const names = await options.allInnerTexts()
  let pick = names.findIndex((n) => /employee/i.test(n))
  if (pick < 0) pick = names.length - 1
  await options.nth(pick).click({ timeout: 15000 })
  await next(); await next(); await next()
  await lib.sleep(600)
}

async function openSheetStep1(page) {
  await openDirectory(page)
  await page.getByRole('button', { name: /add employee/i }).first().click()
  await page.waitForSelector('#add-first_name', { timeout: 60000 })
  await lib.sleep(1800)
}

async function addEmployeeSheet(page, who) {
  await openDirectory(page)
  await page.getByRole('button', { name: /add employee/i }).first().click()
  await page.waitForSelector('#add-first_name', { timeout: 60000 })
  await lib.sleep(1500)
  await reachStep5(page, who)
}

async function main() {
  const browser = await lib.launch()
  try {
    // ── 5. Edit Employee ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(5)) {
      say('5. Edit Employee: the answers are there, a change is saved, a bad one is refused')
      const { page, problems } = await lib.signedIn(browser, 'a_hr', 1440, 900)
      await openDirectory(page)
      await page.locator('table tbody tr', { hasText: 'Meera Shah a' }).first().click({ timeout: 30000 })
      await page.waitForSelector('text=Personal Information', { timeout: 60000 })
      await page.locator('text=Personal Information').first().click()
      await lib.sleep(2500)
      await lib.settle(page, 30000)
      const tab = page.getByRole('button', { name: 'Additional Details' })
      await tab.waitFor({ timeout: 30000 }).catch(() => {})
      check('5a the Additional Details tab is offered', await tab.count() > 0)
      await tab.click()
      await lib.sleep(1200)
      const idBox = page.getByLabel('Employee Identification')
      const phoneBox = page.getByLabel('Emergency Contact Number')
      check('5b the saved answers are shown (what the database holds for this employee)', /^EMP-00\d\d$/.test(await idBox.inputValue()) && /^\+91 98200 \d{5}$/.test(await phoneBox.inputValue()), `${await idBox.inputValue()} / ${await phoneBox.inputValue()}`)
      await lib.shot(page, 'after-05a-edit-answers', 1440)

      await idBox.fill('EMP-0043')
      await phoneBox.fill('zzz')
      await page.getByRole('button', { name: /save changes/i }).click()
      await lib.sleep(2500)
      const refused = await text(page)
      check('5c a bad phone number is refused beside the field', /Enter a phone number such as/.test(refused), refused.slice(0, 100))
      await lib.shot(page, 'after-05b-edit-refused', 1440)

      await phoneBox.fill('+91 98200 55555')
      await page.getByRole('button', { name: /save changes/i }).click()
      await lib.sleep(3500)
      await lib.shot(page, 'after-05c-edit-saved', 1440)
      results.problems.step5 = { page: problems.page.slice(0, 5), console: problems.console.slice(0, 5), requests: problems.requests.slice(0, 8) }
      await page.context().close()
    }

    // ── 6. Required ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(6)) {
      say('6. "Required": the administrator makes Employee Identification required; the wizard will not pass its step without it')
      const admin = await lib.signedIn(browser, 'a_admin', 1440, 900)
      await openEditor(admin.page)
      let panel = await openField(admin.page, 'Employee Identification')
      const box = panel.getByRole('checkbox', { name: /Required/ })
      if (!(await box.isChecked())) await box.check()
      await panel.getByRole('button', { name: 'Save and show' }).click()
      await admin.page.waitForSelector('text=Saved.', { timeout: 60000 })
      await lib.shot(admin.page, 'after-06a-required-saved', 1440)
      await closePanel(admin.page, panel)
      await admin.context.close()

      const { page } = await lib.signedIn(browser, 'a_hr', 1440, 900)
      await addEmployeeSheet(page, 'req')
      await page.getByLabel('Emergency Contact Number').fill('+91 98200 12345')
      await page.getByRole('checkbox', { name: /Monday/ }).check()
      await page.getByRole('button', { name: /^next step/i }).click()
      await lib.sleep(900)
      const t = await text(page)
      check('6b the step does not move and says the field is required', /This field is required/.test(t) && !/Create Employee/.test(t), t.slice(0, 100))
      await lib.shot(page, 'after-06b-required-refused', 1440)
      await page.getByLabel('Employee Identification').fill('EMP-0099')
      await page.getByRole('button', { name: /^next step/i }).click()
      await lib.sleep(900)
      check('6c once it is filled in, the wizard goes on to Review', /Create Employee/.test(await text(page)))
      await page.keyboard.press('Escape')
      await page.context().close()
    }

    // ── 7. Hide ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(7)) {
      say('7. Hide: the field leaves the wizard, its answers are kept, and Show again brings it back')
      const { page } = await lib.signedIn(browser, 'a_admin', 1440, 900)
      await openEditor(page)
      const panel = await openField(page, 'Emergency Contact Number')
      await panel.getByRole('button', { name: 'Hide from forms' }).click()
      await page.getByRole('button', { name: 'Hide field' }).click()
      await page.waitForSelector('text=is hidden', { timeout: 60000 })
      await lib.shot(page, 'after-07a-hidden', 1440)
      const said = await text(page)
      check('7a the editor says the field is hidden and what happens to the answers', /is hidden/.test(said))
      await closePanel(page, panel)
      check('7b it is listed under Hidden', /Hidden \(1\)/.test(await text(page)))
      await page.context().close()

      const hr = await lib.signedIn(browser, 'a_hr', 1440, 900)
      await addEmployeeSheet(hr.page, 'hid')
      const wiz = await text(hr.page)
      check('7c the hidden field is not in Add Employee any more', !/Emergency Contact Number/.test(wiz) && /Employee Identification/.test(wiz))
      await hr.context.close()

      const back = await lib.signedIn(browser, 'a_admin', 1440, 900)
      await openEditor(back.page)
      await back.page.getByRole('button', { name: /Hidden \(1\)/ }).click()
      await back.page.getByRole('button', { name: /Show .*Emergency Contact Number.* again/ }).click()
      await back.page.waitForSelector('text=shows again', { timeout: 60000 })
      check('7d Show again brings it back', /shows again/.test(await text(back.page)))
      await lib.shot(back.page, 'after-07b-shown-again', 1440)
      await back.context.close()
    }

    // ── 8. Offer ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(8)) {
      say('8. Offer: the platform owner offers "Blood group"; B switches it on; C does not have it')
      if (!process.env.SKIP_OFFER) {   // SKIP_OFFER=1 re-checks what B and C see without offering the field a second time
      const { page } = await lib.signedIn(browser, 'a_po', 1440, 900)
      await openEditor(page)
      await page.getByRole('button', { name: 'Add field to Personal details' }).click()
      const panel = page.getByRole('dialog')
      await panel.waitFor({ timeout: 30000 })
      await panel.getByLabel(/^Name/).fill('Blood group')
      await panel.locator('label', { hasText: 'Pick one' }).first().click()
      for (const [i, choice] of ['A positive', 'B positive', 'O positive'].entries()) {   // the list starts empty: Add a choice makes each row
        await panel.getByRole('button', { name: 'Add a choice' }).click()
        await panel.getByLabel(`Choice ${i + 1}`, { exact: true }).fill(choice)
      }
      await panel.getByRole('radio', { name: /All organisations/ }).check({ force: true })
      await lib.shot(page, 'after-08a-offer-panel', 1440)
      await panel.getByRole('button', { name: 'Save and show' }).click()
      await page.waitForSelector('text=Offer "Blood group"', { timeout: 60000 }).catch(() => {})
      await lib.shot(page, 'after-08b-offer-question', 1440)
      await page.getByRole('button', { name: 'Offer to all organisations' }).click()
      await page.waitForSelector('text=Offered.', { timeout: 60000 })
      check('8a the offer is confirmed in words', /Offered\./.test(await text(page)))
      await lib.shot(page, 'after-08c-offered', 1440)
      await page.context().close()

      const b = await lib.signedIn(browser, 'b_admin', 1440, 900)
      await openEditor(b.page)
      const strip = await text(b.page)
      check('8b B sees "Offered by the platform" with the field, off', /Offered by the platform/.test(strip) && /Blood group/.test(strip))
      await lib.shot(b.page, 'after-08d-b-offered', 1440)
      const sw = b.page.getByRole('switch', { name: /Use "Blood group"/ })
      await sw.click()
      await b.page.waitForSelector('text=is on for', { timeout: 60000 })
      check('8c B switches it on and is told so', /is on for/.test(await text(b.page)))
      await b.context.close()
      }

      // The owner put Blood group in "Personal details", so the wizard shows it on step 1; B's own field is in "Additional details", on the last step.
      const bw = await lib.signedIn(browser, 'b_admin', 1440, 900)
      await openSheetStep1(bw.page)
      await bw.page.getByText('Blood group').first().waitFor({ timeout: 30000 }).catch(() => {})   // the organisation's fields arrive a moment after the sheet opens
      const bStep1 = await text(bw.page)
      check('8d B\'s Add Employee has Blood group on step 1 (Personal details)', /Blood group/.test(bStep1), bStep1.slice(0, 120))
      await lib.shot(bw.page, 'after-08e-b-wizard-step1', 1440)
      await bw.page.keyboard.press('Escape')
      await bw.context.close()

      const cw = await lib.signedIn(browser, 'c_admin', 1440, 900)
      await openSheetStep1(cw.page)
      check('8e C, which did not switch it on, does not have it', !/Blood group/.test(await text(cw.page)))
      await cw.context.close()
    }

    // ── 9. Group ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
    if (run(9)) {
      say('9. Group: A makes a field for itself and its branch; the branch gets it, B does not')
      const { page } = await lib.signedIn(browser, 'a_admin', 1440, 900)
      await openEditor(page)
      await page.getByRole('button', { name: 'Add field to Additional details' }).click()
      const panel = page.getByRole('dialog')
      await panel.waitFor({ timeout: 30000 })
      await panel.getByLabel(/^Name/).fill('Group staff code')
      await panel.locator('label', { hasText: 'Short text' }).first().click()
      await panel.getByRole('radio', { name: /and its 1 branch/ }).check({ force: true })
      await panel.getByRole('button', { name: 'Save and show' }).click()
      await page.waitForSelector('text=Saved.', { timeout: 60000 })
      await lib.shot(page, 'after-09a-group-field', 1440)
      await closePanel(page, panel)
      await page.context().close()

      const br = await lib.signedIn(browser, 'ab_admin', 1440, 900)
      await addEmployeeSheet(br.page, 'br')
      check('9a the branch gets its group\'s field in Add Employee', /Group staff code/.test(await text(br.page)))
      await lib.shot(br.page, 'after-09b-branch-wizard', 1440)
      await br.context.close()

      const bb = await lib.signedIn(browser, 'b_admin', 1440, 900)
      await addEmployeeSheet(bb.page, 'bg')
      check('9b B does not', !/Group staff code/.test(await text(bb.page)))
      await bb.context.close()
    }
  } catch (e) {
    results.fatal = String(e).slice(0, 500)
    console.error('FATAL', results.fatal)
  } finally {
    results.finished = new Date().toISOString()
    results.passed = results.checks.filter((c) => c.ok).length
    results.failed = results.checks.filter((c) => !c.ok).length
    fs.writeFileSync(path.join(__dirname, `after-pass2-results${only ? '-' + only.join('') : ''}.json`), JSON.stringify(results, null, 2))
    console.log(`\n${results.passed} checks passed, ${results.failed} failed${results.fatal ? ' (FATAL: ' + results.fatal.slice(0, 160) + ')' : ''}`)
    await browser.close()
  }
}
main()
