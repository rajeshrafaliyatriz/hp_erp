/* Phase 1, third try — the Department > Process tab BEFORE the Process Builder (15 Dec 2026). The department list opens a department with the "view" (eye) icon in its row,
 * not with a click on the row. The page is data-heavy and the dev back end is single-threaded, hence the long first wait. Screenshots go outside the repository. */
const L = require('./pb_browser_lib.cjs')
const out = { started: new Date().toISOString() }

;(async () => {
  const browser = await L.launch()
  const { page, problems, context } = await L.signedIn(browser, 'a_admin', 1440, 900)
  const r = { problems }
  try {
    await page.goto(L.WEB + '/module/organizational-management/organization-setup/department-management', { waitUntil: 'domcontentloaded', timeout: 180000 })
    await page.waitForSelector('text=PB Dept A1', { timeout: 170000 })
    await page.waitForTimeout(3000)
    // The eye icon of the first row: the first button/link inside the Actions cell.
    const eye = page.locator('table tbody tr').first().locator('button, a').filter({ hasNot: page.locator('svg.lucide-trash') }).first()
    r.eyeFound = (await eye.count()) > 0
    if (r.eyeFound) {
      await eye.click()
      await page.waitForFunction(() => !document.body.innerText.includes('Compiling'), null, { timeout: 120000 }).catch(() => {})
      await page.waitForTimeout(Number(process.env.PB_WAIT2 || 45000))
      r.shotDetail = await L.shot(page, 'before-department-detail', 1440)
      r.tabs = await page.locator('[role=tab], button').evaluateAll((els) => els.map((e) => (e.textContent || '').trim()).filter((t) => t && t.length < 30).slice(0, 60))
      const tab = page.getByText('Process', { exact: true }).first()
      r.processTabFound = (await tab.count()) > 0
      if (r.processTabFound) {
        await tab.click()
        // the tab says "Loading..." while the single-threaded dev back end answers: wait for that to go, not for a fixed time
        await page.waitForFunction(() => !/Loading\.\.\./.test(document.body.innerText), null, { timeout: 170000 }).catch(() => {})
        await page.waitForTimeout(2500)
        r.processTabText = (await page.locator('main').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 900)
        r.shotTab = await L.shot(page, 'before-department-process-tab', 1440)
        const newBtn = page.getByRole('button', { name: /new process/i }).first()
        r.newButtonFound = (await newBtn.count()) > 0
        if (r.newButtonFound) {
          await newBtn.click()
          await page.waitForTimeout(3000)
          r.newDialogText = (await page.locator('[role=dialog]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 900)
          r.shotNew = await L.shot(page, 'before-department-new-process', 1440)
        }
      }
    }
  } catch (e) {
    r.error = String(e).slice(0, 300)
    r.shotError = await L.shot(page, 'before-department-error', 1440).catch(() => null)
  }
  out.departmentTab = r
  await context.close()
  await browser.close()
  out.finished = new Date().toISOString()
  L.fs.writeFileSync(L.path.join(__dirname, 'results-pass0c-before.json'), JSON.stringify(out, null, 2))
  console.log(JSON.stringify({ eyeFound: r.eyeFound, processTabFound: r.processTabFound, newButtonFound: r.newButtonFound, error: r.error }))
})().catch((e) => { console.error(e); process.exit(1) })
