/* S11: real-browser accessibility matrix for the four named screens.
 *
 * The browser pass uses the same axe-core ruleset through fs_browser_lib. The
 * separate lib/agent/a11y.ts helper is jsdom-side and is exercised by its own
 * test command; it cannot attach to a live Chromium page. Credentials stay in
 * the external FS_SESSION file and are never printed or written to evidence.
 */
const lib = require('./fs_browser_lib.cjs')
const fs = require('fs')

const widths = [1440, 1024, 390]
const DIRECTORY = ['/module/organizational-management/user-management/employee-directory', '/organization/employees']
const EMPLOYEE_ROW = 'Meera Shah a'
const results = { started: new Date().toISOString(), widths, cases: [], browserAxe: 'fs_browser_lib.axe / axe-core' }

async function openDirectory(page) {
  for (const route of DIRECTORY) {
    try {
      await lib.open(page, route, 'button:has-text("Add Employee")', 120000)
      await page.waitForSelector('table tbody tr', { timeout: 60000 }).catch(() => {})
      await lib.sleep(1500)
      return
    } catch { /* try the current app's alternate directory route */ }
  }
  throw new Error('the employee directory did not open')
}

async function openAddEmployee(page) {
  await page.getByRole('button', { name: /add employee/i }).first().click()
  const dialog = page.locator('[role=dialog]').last()
  await dialog.getByLabel('First Name').waitFor({ timeout: 30000 })
  await lib.settle(page, 30000)
}

async function openEditEmployee(page) {
  await page.locator('table tbody tr', { hasText: EMPLOYEE_ROW }).first().click({ timeout: 30000 })
  await page.waitForSelector('text=Personal Information', { timeout: 60000 })
  await page.locator('text=Personal Information').first().click()
  await lib.sleep(2500)
  await lib.settle(page, 30000)
}

async function openApplyLeave(page) {
  await page.goto(lib.WEB + '/module/hrit-solutions/leave-management/leave-requests?apply=1', {
    waitUntil: 'domcontentloaded',
    timeout: 120000,
  })
  const dialog = page.locator('[role=dialog]').last()
  await dialog.getByText('Apply Leave', { exact: true }).waitFor({ timeout: 30000 })
  await lib.settle(page, 30000)
}

async function runCase(browser, name, who, width, openScreen) {
  const height = width === 390 ? 844 : 900
  const record = { name, who, width, seriousOrCritical: [], allViolations: [], error: null }
  const signed = await lib.signedIn(browser, who, width, height)
  try {
    await openScreen(signed.page)
    const violations = await lib.axe(signed.page)
    record.allViolations = violations
    record.seriousOrCritical = violations.filter((violation) => ['serious', 'critical'].includes(violation.impact))
    if (record.seriousOrCritical.length) {
      throw new Error(`${name} ${width}px has ${record.seriousOrCritical.length} serious/critical axe violation(s)`)
    }
    console.log(`  ok  ${name} ${width}px axe serious/critical=0 all=${violations.length}`)
  } catch (error) {
    record.error = String(error && error.stack || error)
    console.log(`  FAIL ${name} ${width}px -> ${record.error.slice(0, 240)}`)
  } finally {
    record.problems = {
      console: signed.problems.console.slice(0, 5),
      page: signed.problems.page.slice(0, 5),
      requests: signed.problems.requests.slice(0, 8),
    }
    results.cases.push(record)
    await signed.context.close()
  }
}

async function main() {
  const browser = await lib.launch()
  try {
    for (const width of widths) {
      await runCase(browser, 'editor', 'a_admin', width, async (page) => {
        await lib.open(page, '/platform-services/fields-configuration', 'text=Add your own questions to a form', 120000)
      })
      await runCase(browser, 'add-employee', 'a_hr', width, async (page) => {
        await openDirectory(page)
        await openAddEmployee(page)
      })
      await runCase(browser, 'edit-employee', 'a_hr', width, async (page) => {
        await openDirectory(page)
        await openEditEmployee(page)
      })
      await runCase(browser, 'apply-leave', 'a_emp', width, openApplyLeave)
    }
  } finally {
    await browser.close()
  }
  const failed = results.cases.filter((record) => record.error || record.seriousOrCritical.length)
  const output = JSON.stringify({ ...results, finished: new Date().toISOString(), failed: failed.length }, null, 2)
  const resultPath = 'D:/dev/fs-browser-2026-12-17/s11-a11y-results.json'
  fs.mkdirSync('D:/dev/fs-browser-2026-12-17', { recursive: true })
  fs.writeFileSync(resultPath, output + '\n')
  console.log(`\n${results.cases.length} cases; ${failed.length} failed; raw results: ${resultPath}`)
  if (failed.length) process.exitCode = 1
}

main().catch((error) => { console.error(error.stack || error); process.exitCode = 1 })
