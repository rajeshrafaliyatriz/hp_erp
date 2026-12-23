/* Walkthrough for guides/talent-management/talent-requisition.md. Runs as the demo administrator of G2G Demo Branch 2 (dev tenant 20; Talent Management switched on with hg_enable_module.cjs).
 * Raises one job posting for the example job role (made by the helper when it does not exist) and removes the posting again at the end. */
const { ROLE, mainReady, pickById, ensureRole, withAppUrl, deletePostings, shotSheet, newestRow, shotNewestOnly } = require('./talent-common.cjs')
module.exports = {
  slug: 'talent-requisition',
  who: 'demo20_admin',
  viewport: { width: 1180, height: 1500 },
  async run(w) {
    const page = w.page
    const sheet = () => page.locator('[role=dialog]').last()

    await withAppUrl(page)
    w.n = 0
    const madeRole = await ensureRole(w)
    w.notes.push('example job role ' + (madeRole ? 'created by the walk (left in place for the next Talent guides)' : 'was already there'))

    w.onCleanup(async () => { await deletePostings(w) }) // Delete job removes the posting with everything attached to it

    await w.step(1, 'open Recruitment from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Talent Management', 'Recruitment'])
      await page.getByRole('button', { name: /Create New/ }).waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      await w.shotTop('recruitment', 330)
    })

    await w.step(2, 'select Create New, then New Job Opening', async () => {
      await w.click('Create New')
      await page.getByRole('menuitem', { name: 'New Job Opening' }).waitFor({ state: 'visible', timeout: 30000 })
      await w.snap() // the open menu is what the guide names
      await page.getByRole('menuitem', { name: 'New Job Opening' }).click()
      w.log('click', 'New Job Opening')
      await sheet().waitFor({ state: 'visible', timeout: 60000 })
      await mainReady(w, 50)
    })

    await w.step(3, 'choose the Department', async () => {
      w.log('choose', 'Department', { option: await pickById(w, 'jp-department', /^Sales$/, { within: sheet() }) })
    })

    await w.step(4, 'choose the Job Title', async () => {
      await page.waitForTimeout(2500)
      w.log('choose', 'Job Title', { option: await pickById(w, 'jp-title', new RegExp(ROLE), { within: sheet() }) })
    })

    await w.step(5, 'Employment Type, Work Mode and Priority Level', async () => {
      w.log('choose', 'Employment Type', { option: await pickById(w, 'jp-employmentType', /Full.?Time/i, { within: sheet() }) })
      w.log('choose', 'Work Mode', { option: await pickById(w, 'jp-workMode', /On.?site|Office/i, { within: sheet() }) })
      w.log('choose', 'Priority Level', { option: await pickById(w, 'jp-urgency', /^High$/, { within: sheet() }) })
    })

    await w.step(6, 'Number of Positions: replace the 1 that is already there', async () => {
      const box = sheet().getByLabel(/Number of Positions/)
      w.notes.push('Number of Positions starts as: ' + (await box.inputValue()))
      await box.fill('2')
      w.log('fill', 'Number of Positions', { value: '2' })
      await shotSheet(w, 'form', 830)
    })

    await w.step(7, 'look at Publication status', async () => {
      const t = await sheet().locator('#jp-status').innerText()
      w.notes.push('Publication status shows: ' + t.trim())
      await sheet().locator('#jp-status').scrollIntoViewIfNeeded()
      const b = await sheet().locator('#jp-status').boundingBox()
      await w.shot('status', null, { clip: { x: Math.max(0, b.x - 24), y: Math.max(0, b.y - 36), width: Math.min(560, 1180 - b.x + 24), height: b.height + 48 } })
      // open the list to see its options (the guide names Inactive), then put Active back
      await sheet().locator('#jp-status').click()
      await page.getByRole('option', { name: 'Inactive' }).waitFor({ state: 'visible', timeout: 30000 })
      await w.snap()
      w.notes.push('Publication status options: ' + (await page.getByRole('option').allInnerTexts()).join(' | '))
      await page.getByRole('option', { name: 'Active', exact: true }).click()
    })

    await w.step(8, 'select Create Job Posting', async () => {
      await w.click('Create Job Posting', { within: sheet() })
      await sheet().waitFor({ state: 'hidden', timeout: 60000 }).catch(() => {})
      await w.settleNow()
      const msg = await page.evaluate(() => document.body.innerText.replace(/\s+/g, ' ').slice(0, 400))
      w.notes.push('after save: ' + msg)
    })

    await w.step(9, 'open the Requisitions tab (after a reload, so what is shown is what was saved)', async () => {
      await page.reload({ waitUntil: 'domcontentloaded', timeout: 420000 })
      await page.getByRole('button', { name: /Create New/ }).waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      await w.click('Requisitions')
      await page.getByRole('row', { name: new RegExp(ROLE, 'i') }).first().waitFor({ state: 'visible', timeout: 90000 })
      const row = await newestRow(w)
      w.notes.push('Requisitions row after reload: ' + (await row.innerText()).replace(/\s+/g, ' '))
      await shotNewestOnly(w, 'requisitions')
    })

    await w.step(10, 'open the Job Openings tab', async () => {
      await w.click('Job Openings')
      await page.getByRole('row', { name: new RegExp(ROLE, 'i') }).first().waitFor({ state: 'visible', timeout: 90000 })
      const row = await newestRow(w)
      w.notes.push('Job Openings row after reload: ' + (await row.innerText()).replace(/\s+/g, ' '))
      await shotNewestOnly(w, 'job-openings')
      // what a person sees under View details (is Work Mode kept?)
      await row.getByRole('button').last().click()
      await page.getByRole('menuitem', { name: 'View details' }).click()
      await sheet().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      w.notes.push('View details text: ' + (await sheet().innerText()).replace(/\s+/g, ' ').slice(0, 700))
      await w.press('Escape')
    })
  },
}
