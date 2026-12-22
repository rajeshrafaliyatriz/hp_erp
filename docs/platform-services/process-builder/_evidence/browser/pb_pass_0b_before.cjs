/* Phase 1, second half — Department Management > Process tab and My Tasks as they were BEFORE the Process Builder (15 Dec 2026). Same setup as pb_pass_0_before.cjs; fixed
 * waits instead of a text selector (the sidebar also contains the words, so a text selector waits on a hidden element). Saves screenshots outside the repository. */
const L = require('./pb_browser_lib.cjs')
const out = { started: new Date().toISOString() }

async function settle(page, ms) {
  await page.waitForTimeout(ms)
}

;(async () => {
  const browser = await L.launch()
  try {
    // 1. Department Management > PB Dept A1 > Process tab (administrator of sentinel organisation A)
    {
      const { page, problems, context } = await L.signedIn(browser, 'a_admin', 1440, 900)
      const r = { problems }
      try {
        await page.goto(L.WEB + '/module/organizational-management/organization-setup/department-management', { waitUntil: 'domcontentloaded', timeout: 180000 })
        await settle(page, Number(process.env.PB_WAIT || 30000))
        r.listText = (await page.locator('main').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 600)
        r.shotList = await L.shot(page, 'before-department-list', 1440)
        const row = page.getByText('PB Dept A1').first()
        r.rowFound = (await row.count()) > 0
        if (r.rowFound) {
          await row.click()
          await settle(page, 12000)
          r.shotDetail = await L.shot(page, 'before-department-detail', 1440)
          const tab = page.getByRole('button', { name: /^process$/i }).first()
          r.tabFound = (await tab.count()) > 0
          if (r.tabFound) {
            await tab.click()
            await settle(page, 8000)
            r.processTabText = (await page.locator('main').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 800)
            r.shotTab = await L.shot(page, 'before-department-process-tab', 1440)
            const newBtn = page.getByRole('button', { name: /new process/i }).first()
            r.newButtonFound = (await newBtn.count()) > 0
            if (r.newButtonFound) {
              await newBtn.click()
              await settle(page, 3000)
              r.newDialogText = (await page.locator('[role=dialog]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 800)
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
    }

    // 2. My Tasks as the person the old process assigned a task to (emp1, school year 2025)
    {
      const { page, problems, context } = await L.signedIn(browser, 'a_emp1', 1440, 900)
      const r = { problems }
      try {
        await page.goto(L.WEB + '/module/task-management/my-tasks', { waitUntil: 'domcontentloaded', timeout: 180000 })
        await settle(page, 30000)
        r.text = (await page.locator('main').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 900)
        r.mentionsProbeTask = /Raise the IT equipment request/i.test(await page.locator('body').innerText())
        r.shot = await L.shot(page, 'before-my-tasks-emp1', 1440)
      } catch (e) {
        r.error = String(e).slice(0, 300)
        r.shotError = await L.shot(page, 'before-my-tasks-error', 1440).catch(() => null)
      }
      out.myTasks = r
      await context.close()
    }
  } finally {
    await browser.close()
  }
  out.finished = new Date().toISOString()
  L.fs.writeFileSync(L.path.join(__dirname, 'results-pass0b-before.json'), JSON.stringify(out, null, 2))
  console.log(JSON.stringify({ rowFound: out.departmentTab.rowFound, tabFound: out.departmentTab.tabFound, newButtonFound: out.departmentTab.newButtonFound, myTasksSeesProbeTask: out.myTasks.mentionsProbeTask, errors: [out.departmentTab.error, out.myTasks.error] }))
})().catch((e) => { console.error(e); process.exit(1) })
