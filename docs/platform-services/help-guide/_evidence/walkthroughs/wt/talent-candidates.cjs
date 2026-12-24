/* Walkthrough for guides/talent-management/talent-candidates.md. Runs as the demo administrator of G2G Demo Branch 2 (dev tenant 20).
 * Setup (not part of the guide's steps): the example job role and one open job posting (both reused when they already exist).
 * Guide steps 1 to 10: record a candidate (Candidate Apply), shortlist, check after a reload, look at the Interview panels screen.
 * Extra walk step 11 (not in the guide): save a panel WITHOUT members and try to schedule an interview with it, to see what the Schedule Interview form really says.
 * Cleanup: the candidate is rejected (the product has no delete for a candidate) and the panel is deleted. 22 Dec 2026 (Track D2). */
const fs = require('fs')
const { ROLE, mainReady, pickById, ensureRole, withAppUrl, ensurePosting, purgePanelsByName, openRecruitment, sheetOf, shotSheet, blockScreening, CV } = require('./talent-common.cjs')

const CAND2 = { first: 'Rohan', last: 'Sample', email: 'rohan.sample@g2g-demo.example', mobile: '9800000002' }
const WALK_PANEL = 'Walk Panel (no members)'

module.exports = {
  slug: 'talent-candidates',
  who: 'demo20_admin',
  viewport: { width: 1180, height: 1500 },
  async run(w) {
    const page = w.page
    const sheet = () => sheetOf(w)
    const cv = CV.replace('meera-sample-cv.pdf', 'rohan-sample-cv.pdf')
    fs.writeFileSync(cv, '%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n')

    await withAppUrl(page)
    await blockScreening(page)
    page.on('dialog', (d) => { void d.accept() })
    w.n = 0
    await ensureRole(w)
    await ensurePosting(w)

    // Delete job does not work on the dev database (500), so the posting stays as the shared fixture; the candidate is rejected and the panel deleted instead.
    w.onCleanup(async () => {
      await openRecruitment(w, 'Candidates')
      await page.getByRole('button', { name: 'Table' }).click()
      await page.getByPlaceholder(/Search candidates/).fill(CAND2.last)
      for (let n = 0; n < 4; n++) {
        const row = page.getByRole('row', { name: new RegExp(CAND2.first + ' ' + CAND2.last) }).filter({ hasNotText: 'Rejected' }).first()
        if (!(await row.count())) break
        await row.getByRole('button').last().click()
        await page.getByRole('menuitem', { name: 'Reject' }).click()
        await page.getByRole('alertdialog').getByRole('button', { name: 'Reject candidate' }).click()
        await page.waitForTimeout(3500)
        await w.settleNow()
      }
      await purgePanelsByName(w, WALK_PANEL)
    })

    await w.step(1, 'open Recruitment from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Talent Management', 'Recruitment'])
      await page.getByRole('button', { name: /Create New/ }).waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
    })

    await w.step(2, 'open the Candidates tab', async () => {
      await w.click('Candidates')
      await w.settleNow()
      // from the tab strip down (the counters above it include left-over rejected rows of earlier runs, which the product cannot delete)
      const tabs = await page.getByRole('tablist').first().boundingBox()
      await w.shot('candidates', null, { clip: { x: Math.max(0, tabs.x - 8), y: Math.max(0, tabs.y - 6), width: Math.min(tabs.width + 16, 1180), height: 340 } })
    })

    await w.step(3, 'select Create New, then Candidate Apply', async () => {
      await w.click('Create New')
      await page.getByRole('menuitem', { name: 'Candidate Apply' }).click()
      w.log('click', 'Candidate Apply')
      await sheet().waitFor({ state: 'visible', timeout: 60000 })
      await mainReady(w, 50)
      w.notes.push('Candidate Apply starts with: ' + JSON.stringify(await sheet().locator('input:not([type=file]),textarea').evaluateAll((els) => els.map((e) => [e.id, e.value]))))
    })

    await w.step(4, 'choose the Job Opening, type the names, e-mail and mobile', async () => {
      w.log('choose', 'Job Opening', { option: await pickById(w, 'ca-job_id', new RegExp(ROLE), { within: sheet() }) })
      await sheet().locator('#ca-first_name').fill(CAND2.first); w.log('fill', 'First Name')
      await sheet().locator('#ca-last_name').fill(CAND2.last); w.log('fill', 'Last Name')
      await sheet().locator('#ca-email').fill(CAND2.email); w.log('fill', 'Email')
      await sheet().locator('#ca-mobile').fill(CAND2.mobile); w.log('fill', 'Mobile')
    })

    await w.step(5, 'fill the rest and attach the Resume', async () => {
      await sheet().locator('#ca-current_location').fill('Ahmedabad'); w.log('fill', 'Preferred Location')
      w.log('choose', 'Employment Type', { option: await pickById(w, 'ca-employment_type', /Full.?Time/i, { within: sheet() }) })
      w.log('choose', 'Experience', { option: await pickById(w, 'ca-experience', /Entry Level/, { within: sheet() }) })
      w.log('choose', 'Education', { option: await pickById(w, 'ca-education', /Bachelor/, { within: sheet() }) })
      await sheet().locator('#ca-expected_salary').fill('600000'); w.log('fill', 'Expected salary')
      await sheet().locator('#ca-skills').fill('Customer service, Ticketing'); w.log('fill', 'Skills')
      await sheet().locator('#ca-resume').setInputFiles(cv); w.log('fill', 'Resume')
      await shotSheet(w, 'form', 1300)
    })

    await w.step(6, 'select Submit', async () => {
      await w.click('Submit', { within: sheet() })
      await sheet().waitFor({ state: 'hidden', timeout: 90000 }).catch(() => {})
      await w.settleNow()
      await page.getByText(`${CAND2.first} ${CAND2.last}`).first().waitFor({ state: 'visible', timeout: 90000 })
      w.notes.push('Applied column after Submit: ' + (await page.getByText('Applied').first().locator('xpath=ancestor::div[2]').innerText().catch(() => '?')).replace(/\s+/g, ' ').slice(0, 200))
    })

    await w.step(7, 'select Table and open the candidate\'s row menu', async () => {
      await w.click('Table')
      await page.getByPlaceholder(/Search candidates/).fill(CAND2.last)
      const row = page.getByRole('row', { name: new RegExp(CAND2.first + ' ' + CAND2.last) }).filter({ hasNotText: 'Rejected' }).first()
      await row.waitFor({ state: 'visible', timeout: 90000 })
      // left-over Rejected rows of earlier walk runs cannot be deleted in the product: hide them for the picture only
      await page.evaluate(() => { for (const tr of document.querySelectorAll('main tbody tr')) if (/Rejected/.test(tr.innerText)) tr.style.display = 'none' })
      await row.getByRole('button').last().click()
      await page.getByRole('menuitem', { name: 'Shortlist' }).waitFor({ state: 'visible', timeout: 30000 })
      const box = await row.boundingBox()
      const mbox = await page.getByRole('menu').first().boundingBox()
      const x0 = Math.max(0, Math.min(box.x, mbox.x) - 8)
      const x1 = Math.min(1180, Math.max(box.x + box.width, mbox.x + mbox.width) + 8)
      await w.shot('row-menu', null, { clip: { x: x0, y: Math.max(0, box.y - 8), width: x1 - x0, height: Math.max(320, mbox.y + mbox.height - box.y + 16) } })
    })

    await w.step(8, 'choose Shortlist and confirm', async () => {
      await page.getByRole('menuitem', { name: 'Shortlist' }).click()
      w.log('click', 'Shortlist')
      await page.getByRole('alertdialog').waitFor({ state: 'visible' })
      await page.getByRole('alertdialog').getByRole('button', { name: /Shortlist/ }).click()
      w.log('click', 'Shortlist')
      await page.waitForTimeout(3500)
      await w.settleNow()
    })

    await w.step(9, 'reload, open Candidates and Table: the row reads Screened', async () => {
      await page.reload({ waitUntil: 'domcontentloaded', timeout: 420000 })
      await page.getByRole('button', { name: /Create New/ }).waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      await w.click('Candidates')
      await w.click('Table')
      await page.getByPlaceholder(/Search candidates/).fill(CAND2.last)
      const row = page.getByRole('row', { name: new RegExp(CAND2.first + ' ' + CAND2.last) }).filter({ hasNotText: 'Rejected' }).first()
      await row.waitFor({ state: 'visible', timeout: 90000 })
      w.notes.push('VERIFIED row after reload: ' + (await row.innerText()).replace(/\s+/g, ' '))
      await row.getByText('Screened').first().waitFor({ state: 'visible', timeout: 30000 })
      w.log('see', 'Screened')
    })

    await w.step(10, 'More Actions, Interview panels: no interviewers', async () => {
      await w.click('More Actions')
      await page.getByRole('menuitem', { name: 'Interview panels' }).click()
      w.log('click', 'Interview panels')
      await sheet().waitFor({ state: 'visible', timeout: 60000 })
      await sheet().getByText('Panel members', { exact: true }).waitFor({ state: 'visible', timeout: 60000 })
      await page.waitForTimeout(6000) // the three lists load together; give the 404 time to land
      await w.settleNow()
      w.notes.push('Interview panels sheet text: ' + (await sheet().innerText()).replace(/\s+/g, ' ').slice(0, 600))
      await sheet().getByText('No interviewers available.').first().waitFor({ state: 'visible', timeout: 30000 })
      await sheet().getByText('No feedback found').first().waitFor({ state: 'visible', timeout: 30000 })
      await shotSheet(w, 'panels', 760)
    })

    // Extra, not in the guide: a panel with no member, then Schedule Interview with it.
    await w.step(11, 'extra: save a panel without members and try to schedule an interview with it', async () => {
      await sheet().locator('#ip-name').fill(WALK_PANEL)
      await sheet().getByRole('button', { name: 'Create panel' }).click()
      await page.waitForTimeout(3500)
      await w.settleNow()
      w.notes.push('after Create panel (no members), sheet text: ' + (await sheet().innerText()).replace(/\s+/g, ' ').slice(0, 500))
      await sheet().getByRole('button', { name: 'Close' }).first().click().catch(() => {})
      await page.waitForTimeout(1500)
      await w.click('Create New')
      await page.getByRole('menuitem', { name: 'Schedule Interview' }).click()
      await sheet().waitFor({ state: 'visible', timeout: 60000 })
      await mainReady(w, 50)
      await pickById(w, 'iv-job', new RegExp(ROLE), { within: sheet() })
      await pickById(w, 'iv-candidate', new RegExp(CAND2.last), { within: sheet() })
      await sheet().getByText('Pick a date', { exact: false }).first().click()
      const day = page.locator('[role="grid"] button:not([disabled])').last()
      await day.waitFor({ state: 'visible', timeout: 30000 })
      await day.click()
      await sheet().locator('#iv-time').fill('10:30')
      await sheet().locator('#iv-duration').fill('45')
      await pickById(w, 'iv-panel', new RegExp('Walk Panel'), { within: sheet() })
      await sheet().locator('#iv-location').fill('Room 2')
      await sheet().getByRole('button', { name: 'Schedule interview' }).click()
      await page.waitForTimeout(3000)
      w.notes.push('VERIFIED Schedule interview with a panel that has no members says: ' + (await sheet().innerText()).replace(/\s+/g, ' ').slice(-300))
      await sheet().getByRole('button', { name: /Cancel|Close/ }).first().click().catch(() => {})
    })
  },
}
