/* Track B real-browser pass: the unified attendance desk, end to end, as the sentinel administrator of organisation 99903 (22 Dec 2026).
 *   node ss_b_smoke.cjs 1440      (or 390)
 * Each step records what it saw; a step that fails takes a screenshot and the run goes on, so one broken screen does not hide the rest.
 */
const L = require('./ss_b_lib.cjs')

const width = Number(process.argv[2] || 1440)
const height = width < 600 ? 844 : 900
const results = { width, steps: [], problems: null }

async function step(page, name, fn) {
  const started = Date.now()
  try {
    const detail = await fn()
    results.steps.push({ name, ok: true, ms: Date.now() - started, detail: detail ?? null })
    console.log('ok  ', name, detail ? JSON.stringify(detail).slice(0, 200) : '')
  } catch (error) {
    results.steps.push({ name, ok: false, ms: Date.now() - started, error: String(error).slice(0, 400) })
    console.log('FAIL', name, String(error).slice(0, 300))
    await L.shot(page, `fail_${name}`, width).catch(() => {})
  }
}

const desk = '/module/hrit-solutions/attendance-management/manage-employee-attendance'

;(async () => {
  const browser = await L.launch()
  const admin = await L.signedIn(browser, 'b_admin', width, height)
  const { page } = admin

  await step(page, 'f1_attendance', async () => {
    await L.open(page, desk, 'h1:has-text("Manage Employee Attendance")')
    await page.waitForSelector('[role=tab]', { timeout: 60000 })
    await L.sleep(1500)
    const tabs = await page.$$eval('[role=tab]', (els) => els.map((e) => e.textContent.trim()))
    await L.shot(page, 'f1_attendance', width)
    return { tabs }
  })

  await step(page, 'f2_shifts_empty', async () => {
    await L.open(page, desk + '?tab=shifts', 'text=Add shift')
    await L.sleep(1200)
    const empty = await page.locator('text=No shifts yet').count()
    await L.shot(page, 'f2_shifts_empty', width)
    return { emptyStateShown: empty > 0 }
  })

  await step(page, 'f3_shift_editor', async () => {
    // From the empty state: the Morning starting point.
    await page.locator('button:has-text("Morning")').first().click()
    await page.waitForSelector('#shift-name', { timeout: 20000 })
    await page.fill('#shift-name', 'ss_Morning')
    await page.locator('button:has-text("Half-day Saturday")').click()
    // One long Monday so the working-hours hints have something to say.
    const monday = await page.locator('input[aria-label="Monday end"]').inputValue()
    await page.fill('input[aria-label="Monday end"]', '21:30')
    // The server answers the check a moment after the last keystroke (and a cold dev server takes seconds).
    await page.waitForSelector('section[aria-label="Working-hours hints"] li', { timeout: 40000 })
    await L.sleep(400)
    const hints = await page.locator('section[aria-label="Working-hours hints"] li').allTextContents()
    const summary = await page.locator('[role=dialog] p.tabular-nums, [role=dialog] [id^="radix"][class*="tabular"]').first().textContent().catch(() => null)
    await L.shot(page, 'f3_shift_editor', width, false)
    // Back to a sound Monday before saving.
    await page.fill('input[aria-label="Monday end"]', monday)
    await L.sleep(800)
    return { mondayWas: monday, hints: hints.map((h) => h.slice(0, 90)), summary }
  })

  await step(page, 'f4_shift_saved', async () => {
    await page.locator('[role=dialog] button[type=submit]').click()
    await page.waitForSelector('td:has-text("ss_Morning")', { timeout: 30000 })
    await L.sleep(800)
    await L.shot(page, 'f4_shifts_one', width)
    return { rows: await page.locator('tbody tr').count() }
  })

  await step(page, 'f4b_second_shift', async () => {
    await page.locator('button:has-text("Add shift")').first().click()
    await page.waitForSelector('#shift-name', { timeout: 20000 })
    await page.fill('#shift-name', 'ss_General')
    await page.locator('[role=dialog] button[type=submit]').click()
    await page.waitForSelector('td:has-text("ss_General")', { timeout: 30000 })
    await L.sleep(800)
    await L.shot(page, 'f4b_shifts_two', width)
    return { rows: await page.locator('tbody tr').count() }
  })

  await step(page, 'f5_schedules', async () => {
    await L.open(page, desk + '?tab=schedules', 'text=Put people on a shift')
    await page.waitForSelector('tbody tr', { timeout: 30000 })
    await L.sleep(1000)
    const chips = await page.$$eval('[role=radio]', (els) => els.map((e) => e.getAttribute('aria-label') || e.textContent.trim()))
    await L.shot(page, 'f5_schedules', width)
    return { chips, rows: await page.locator('tbody tr').count() }
  })

  await step(page, 'f6_unset_filter', async () => {
    await page.locator('[role=radio][aria-label^="Not set"]').click()
    await L.sleep(150)
    await L.shot(page, 'f6a_schedules_loading', width, false) // the loading state, as it is while the server answers
    await page.waitForSelector('tbody tr', { timeout: 60000 })
    await L.sleep(500)
    const names = await page.$$eval('tbody tr td:nth-child(2) button span:first-child', (els) => els.map((e) => e.textContent.trim()))
    await L.shot(page, 'f6_schedules_unset', width)
    return { names }
  })

  await step(page, 'f7_assign_preview', async () => {
    for (const name of ['Una Unset', 'Newt NewJoin']) await page.locator(`input[aria-label="Select ${name}"]`).check({ force: true })
    await page.locator('button:has-text("Put on a shift")').first().click()
    await page.waitForSelector('[role=dialog] [aria-label="Shift"]', { timeout: 20000 })
    await page.locator('[role=dialog] [aria-label="Shift"]').first().click()
    await page.locator('[role=option]:has-text("ss_General")').first().click()
    await page.waitForSelector('text=Will change', { timeout: 20000 })
    await L.sleep(800)
    const text = await page.locator('[role=dialog]').innerText()
    await L.shot(page, 'f7_assign_preview', width, false)
    return { figures: text.replace(/\s+/g, ' ').slice(0, 330) }
  })

  await step(page, 'f8_assign_applied', async () => {
    await page.locator('[role=dialog] button:has-text("Apply to")').click()
    await page.waitForSelector('[role=status]', { timeout: 30000 })
    await L.sleep(1500)
    const notice = await page.locator('[role=status]').first().innerText()
    await L.shot(page, 'f8_after_assign', width)
    return { notice: notice.replace(/\s+/g, ' ').slice(0, 160) }
  })

  await step(page, 'f9_person_sheet', async () => {
    await page.locator('[role=radio][aria-label^="Everyone"]').click()
    await L.sleep(1200)
    await page.locator('tbody tr button:has-text("Una Unset")').click()
    await page.waitForSelector('[role=dialog] h2:has-text("Una Unset")', { timeout: 20000 })
    await L.sleep(1500)
    const text = await page.locator('[role=dialog]').innerText()
    await L.shot(page, 'f9_person_sheet', width, false)
    return { text: text.replace(/\s+/g, ' ').slice(0, 300) }
  })

  await step(page, 'f10_defaults', async () => {
    await page.keyboard.press('Escape')
    await page.locator('[role=radio]:has-text("Department defaults")').click()
    await page.waitForSelector('text=ss_Operations', { timeout: 20000 })
    await L.sleep(800)
    await L.shot(page, 'f10_defaults', width)
    return { rows: await page.locator('ul li:has-text("ss_")').count() }
  })

  await step(page, 'f11_history', async () => {
    await L.open(page, desk + '?tab=history', '[role=tab][aria-selected=true]:has-text("History")')
    await L.sleep(2000)
    await L.shot(page, 'f11_history', width)
    return { selected: await page.locator('[role=tab][aria-selected=true]').textContent() }
  })

  await step(page, 'f12_shift_master_redirect', async () => {
    await page.goto(L.WEB + '/module/organizational-management/organization-setup/shift-master', { waitUntil: 'domcontentloaded', timeout: 180000 })
    await page.waitForURL(/manage-employee-attendance\?tab=shifts/, { timeout: 120000 })
    await page.waitForSelector('text=Add shift', { timeout: 60000 })
    return { url: page.url().replace(L.WEB, '') }
  })

  await step(page, 'f13_directory_attendance', async () => {
    await L.open(page, '/module/organizational-management/user-management/employee-directory', 'text=Una Unset')
    await L.sleep(800)
    await page.locator('text=Una Unset').first().click()
    await page.waitForSelector('[role=dialog] button:text-is("Attendance")', { timeout: 60000 })
    await L.sleep(2500)
    // Personal Information is the open tab; its own parts are on the left, and "Attendance" there is the schedule.
    await page.locator('[role=dialog] button:text-is("Attendance")').last().click()
    await L.sleep(1200)
    const text = await page.locator('[role=dialog]').first().innerText()
    await L.shot(page, 'f13_directory_attendance', width, false)
    return { sawSummary: /Schedule not set|Own hours|ss_General/.test(text), header: text.replace(/\s+/g, ' ').slice(0, 200) }
  })

  await step(page, 'f14_directory_change', async () => {
    await page.locator('[role=dialog] button:has-text("Change schedule")').first().click()
    await page.waitForSelector('[role=dialog]:has-text("Put on a shift")', { timeout: 20000 })
    await L.sleep(1500)
    await L.shot(page, 'f14_directory_change', width, false)
    await page.keyboard.press('Escape')
    return {}
  })

  const emp = await L.signedIn(browser, 'b_e1', width, height)
  await step(emp.page, 'f15_my_office_hours', async () => {
    await L.open(emp.page, '/module/hrit-solutions/attendance-management/my-office-hours', 'h1:has-text("My office hours")')
    await L.sleep(2000)
    const text = await emp.page.locator('main, body').first().innerText()
    await L.shot(emp.page, 'f15_my_office_hours', width)
    return { sawShift: /ss_General|Own hours|Schedule not set/.test(text), sawBlankCopy: /starts blank/i.test(text) }
  })

  results.measure = await L.measure(page).catch(() => null)
  results.problems = { admin: admin.problems, employee: emp.problems }
  require('fs').writeFileSync(require('path').join(__dirname, `ss_b_smoke_results_${width}.json`), JSON.stringify(results, null, 2))
  await browser.close()
  const failed = results.steps.filter((s) => !s.ok).length
  console.log(`done: ${results.steps.length - failed}/${results.steps.length} steps ok; console errors ${admin.problems.console.length + emp.problems.console.length}; refused requests ${admin.problems.requests.length + emp.problems.requests.length}`)
})().catch((error) => { console.error(error); process.exit(1) })
