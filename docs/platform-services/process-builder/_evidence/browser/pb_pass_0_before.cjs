/* Phase 1 — the screens as they were BEFORE the Process Builder (15 Dec 2026). Real Chromium, real front end (3050), real back end (8050), the sentinel organisation 99401.
 *
 *   node pb_pass_0_before.cjs            screenshots go to D:/dev/pb-browser-2026-12-15/before-*.png (outside the repository); the notes go to results-pass0-before.json here.
 *
 * What it looks at: (1) Platform Services > Add process as an administrator, at 1440 and 390 px: the list, the New process form, every option of the three dropdowns, what
 * happens for the CRM module, what the reader says about a step whose actor is followed by a full stop; (2) Department Management > a department > Process tab.
 * It changes nothing it does not have to: "Read it" stores nothing; no process is saved or published by this script.
 */
const L = require('./pb_browser_lib.cjs')

const out = { started: new Date().toISOString(), widths: {} }

async function addProcess(browser, width) {
  const { page, problems, context } = await L.signedIn(browser, 'a_admin', width, width === 1440 ? 900 : 844)
  const r = { problems, notes: [] }
  try {
    const t0 = Date.now()
    await L.open(page, '/platform-services/add-process', 'text=Add process', 180000)
    r.loadMs = Date.now() - t0
    r.title = await page.locator('h1').first().innerText().catch(() => null)
    r.bodyStart = (await page.locator('main').first().innerText().catch(() => page.locator('body').innerText())).slice(0, 700)
    r.shotList = await L.shot(page, 'before-add-process-list', width)

    await page.getByRole('button', { name: /new process/i }).first().click()
    await page.waitForSelector('text=The procedure', { timeout: 30000 })
    const selects = await page.locator('select').evaluateAll((els) => els.map((e) => ({ label: (e.closest('label') || {}).innerText?.split('\n')[0] || e.getAttribute('aria-label') || '', options: [...e.options].map((o) => o.text) })))
    r.dropdowns = selects
    r.shotForm = await L.shot(page, 'before-add-process-new-form', width)

    // CRM has no group and no procedure: do the two extra dropdowns even appear?
    const moduleSelect = page.locator('select').first()
    if ((await moduleSelect.locator('option[value="crm"]').count()) > 0) {
      await moduleSelect.selectOption('crm')
      await page.waitForTimeout(500)
      r.crmDropdownsAfterChoosingCrm = await page.locator('select').evaluateAll((els) => els.map((e) => (e.closest('label') || {}).innerText?.split('\n')[0] || ''))
      r.shotCrm = await L.shot(page, 'before-add-process-crm', width)
      await moduleSelect.selectOption('hrms')
    }

    // The silent failure: a full stop after the actor. Read it; the reader says nothing about the step losing its actor.
    const textarea = page.locator('textarea').first()
    await textarea.fill('Objective: Probe the reader\n1. Raise the IT equipment request (IT).\n2. Confirm the signed contract is filed (HR)\n')
    await page.getByRole('button', { name: /read it/i }).first().click()
    await page.waitForSelector('text=3. Workflow', { timeout: 30000 })
    r.readerOutput = (await page.locator('section').last().innerText()).replace(/\s+/g, ' ').slice(0, 900)
    r.shotRead = await L.shot(page, 'before-add-process-read-it', width)
    r.axe = (await L.axe(page)).slice(0, 12)
    r.measure = await L.measure(page)
  } catch (e) {
    r.error = String(e).slice(0, 400)
    r.shotError = await L.shot(page, 'before-add-process-error', width).catch(() => null)
  }
  await context.close()

  return r
}

async function departmentTab(browser, width) {
  const { page, problems, context } = await L.signedIn(browser, 'a_admin', width, 900)
  const r = { problems, notes: [] }
  try {
    await L.open(page, '/module/organizational-management/organization-setup/department-management', 'text=Department', 180000)
    await page.waitForTimeout(3000)
    r.listText = (await page.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 500)
    r.shotList = await L.shot(page, 'before-department-list', width)
    const row = page.getByText('PB Dept A1').first()
    if ((await row.count()) > 0) {
      await row.click()
      await page.waitForTimeout(3000)
      const tab = page.getByRole('button', { name: /^process$/i }).first()
      if ((await tab.count()) > 0) {
        await tab.click()
        await page.waitForTimeout(2500)
        r.processTabText = (await page.locator('main').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 600)
        r.shotTab = await L.shot(page, 'before-department-process-tab', width)
        const newBtn = page.getByRole('button', { name: /new process/i }).first()
        if ((await newBtn.count()) > 0) {
          await newBtn.click()
          await page.waitForTimeout(1500)
          r.newDialogText = (await page.locator('[role=dialog]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 600)
          r.shotNew = await L.shot(page, 'before-department-new-process', width)
        }
      } else {
        r.notes.push('no Process tab button found')
      }
    } else {
      r.notes.push('department PB Dept A1 not found in the list')
    }
  } catch (e) {
    r.error = String(e).slice(0, 400)
    r.shotError = await L.shot(page, 'before-department-error', width).catch(() => null)
  }
  await context.close()

  return r
}

async function myTasks(browser, width) {
  const { page, problems, context } = await L.signedIn(browser, 'a_emp1', width, 900)
  const r = { problems }
  try {
    await L.open(page, '/module/task-management/my-tasks', 'text=My Tasks', 180000)
    await page.waitForTimeout(6000)
    r.text = (await page.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 700)
    r.shot = await L.shot(page, 'before-my-tasks-emp1', width)
  } catch (e) {
    r.error = String(e).slice(0, 400)
    r.shotError = await L.shot(page, 'before-my-tasks-error', width).catch(() => null)
  }
  await context.close()

  return r
}

;(async () => {
  const browser = await L.launch()
  try {
    out.widths['1440'] = { addProcess: await addProcess(browser, 1440), departmentTab: await departmentTab(browser, 1440), myTasks: await myTasks(browser, 1440) }
    out.widths['390'] = { addProcess: await addProcess(browser, 390) }
  } finally {
    await browser.close()
  }
  out.finished = new Date().toISOString()
  L.fs.writeFileSync(L.path.join(__dirname, 'results-pass0-before.json'), JSON.stringify(out, null, 2))
  console.log('written results-pass0-before.json')
})().catch((e) => { console.error(e); process.exit(1) })
