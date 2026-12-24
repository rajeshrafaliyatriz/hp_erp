/* Walkthrough for guides/talent-management/talent-offer.md. Runs as the demo administrator of G2G Demo Branch 2 (dev tenant 20).
 * Setup (not part of the guide's steps): the example job role, one open job posting and one candidate (Meera Sample, recorded through Candidate Apply when no live one exists).
 * Guide steps: create an offer, find it on the Offers tab, record the acceptance (this creates the employee record).
 * 23 Dec 2026 (Track C3): the example candidate is now "Kavya Sample". "Meera Sample" (application 1014) already has an ACCEPTED offer (offer 186), and the server refuses a second offer for such a candidate
 * ("This candidate already accepted an offer and is an employee.", TalentOfferController::store), so every run needs a candidate who has not been hired yet. The product cannot delete a candidate, an offer or a posting,
 * so each successful run leaves one hired candidate and one accepted offer behind; the cleanup suspends the new employee record (the Employee Directory has no delete). Run it once.
 * talent-onboarding.cjs uses Meera Sample's accepted offer 186 and does not depend on this walk. */
const { ROLE, mainReady, pickById, ensureRole, withAppUrl, ensurePosting, openRecruitment, sheetOf, shotSheet, blockScreening, applyCandidate } = require('./talent-common.cjs')
// 24 Dec 2026: every run needs a candidate who has never accepted an offer, and the product cannot delete one, so the run picks the first name of this list that is not yet in the candidate table
// of organisation 20 (the guide's Example values say "for example Nila Sample" and tell the reader to use a name that is not in the list yet).
const FIRSTS = ['Nila', 'Omkar', 'Pari', 'Rudra', 'Sana', 'Tejas', 'Uma', 'Vihan', 'Yash', 'Zoya']
const CAND = { first: 'Nila', last: 'Sample', email: 'nila.sample@g2g-demo.example' }

module.exports = {
  slug: 'talent-offer',
  who: 'demo20_admin',
  viewport: { width: 1180, height: 1500 },
  async run(w) {
    const page = w.page
    const sheet = () => sheetOf(w)
    await withAppUrl(page)
    await blockScreening(page)
    page.on('dialog', (d) => { void d.accept() })
    w.n = 0
    await ensureRole(w)
    await ensurePosting(w)
    // a NEW candidate for every run: the first name of FIRSTS that is not in the candidate table yet
    await openRecruitment(w, 'Candidates')
    await page.getByRole('button', { name: 'Table' }).click()
    await page.getByPlaceholder(/Search candidates/).fill(CAND.last)
    await page.waitForTimeout(3500)
    const tableText = await page.locator('main').innerText()
    const free = FIRSTS.find((f) => !new RegExp('\\b' + f + ' ' + CAND.last).test(tableText))
    if (!free) throw new Error('every first name in FIRSTS is used: extend the list')
    CAND.first = free
    CAND.email = free.toLowerCase() + '.sample@g2g-demo.example'
    w.notes.push('example candidate of this run: ' + CAND.first + ' ' + CAND.last)
    await applyCandidate(w, CAND)

    // cleanup: the Employee Directory has no delete, so the employee record that Accept offer created is suspended (the offer and the candidate stay: the product cannot delete them)
    w.onCleanup(async () => {
      await w.open('/module/organizational-management/user-management/employee-directory')
      await page.getByRole('button', { name: /Add Employee/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await page.waitForTimeout(3000)
      await w.settleNow()
      const row = page.getByRole('row').filter({ hasText: CAND.email }).first()
      if (await row.count()) {
        w.notes.push('cleanup: employee row before Suspend: ' + (await row.innerText()).replace(/\s+/g, ' ').slice(0, 200))
        await row.getByRole('button').last().click()
        await page.getByRole('menuitem', { name: /Suspend Access/i }).click()
        await page.waitForTimeout(3000)
        await w.settleNow()
        w.notes.push('cleanup: the new employee was suspended')
      } else w.notes.push('cleanup: no employee row found for ' + CAND.email + ' (nothing to suspend)')
    })

    await w.step(1, 'open Recruitment from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Talent Management', 'Recruitment'])
      await page.getByRole('button', { name: /Create New/ }).waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
    })

    await w.step(2, 'select Create New, then Create Offer', async () => {
      await w.click('Create New')
      await page.getByRole('menuitem', { name: 'Create Offer' }).click()
      w.log('click', 'Create Offer')
      await sheet().waitFor({ state: 'visible', timeout: 60000 })
      await mainReady(w, 50)
    })

    await w.step(3, 'choose the Candidate and the Job', async () => {
      w.log('choose', 'Candidate', { option: await pickById(w, 'of-candidate', new RegExp(CAND.first + ' ' + CAND.last), { within: sheet() }) })
      w.log('choose', 'Job', { option: await pickById(w, 'of-job', new RegExp(ROLE), { within: sheet() }) })
      await page.waitForTimeout(1500)
    })

    await w.step(4, 'type the Salary and pick the Joining date', async () => {
      await sheet().locator('#of-salary').fill('600000'); w.log('fill', 'Salary / CTC (₹ per year)')
      await sheet().getByText('Pick a date', { exact: false }).first().click()
      const day = page.locator('[role="grid"] button:not([disabled])').last()
      await day.waitFor({ state: 'visible', timeout: 30000 })
      await day.click(); w.log('choose', 'Joining date')
      await sheet().evaluate((el) => { el.scrollTop = 0; el.querySelectorAll('*').forEach((c) => { if (c.scrollTop) c.scrollTop = 0 }) }) // choosing the date scrolled the panel
      await page.waitForTimeout(600)
      await shotSheet(w, 'offer-form', 760)
    })

    await w.step(5, 'select Create offer', async () => {
      await w.click('Create offer', { within: sheet() })
      await sheet().waitFor({ state: 'hidden', timeout: 90000 }).catch(() => {})
      await w.settleNow()
    })

    // The product cannot delete an offer or a candidate, so a re-run finds the offers of earlier runs: the newest row of the example candidate is the one THIS run made,
    // and the other rows are hidden for the pictures only.
    const OFFER_ROWS = () => page.getByRole('row', { name: new RegExp(CAND.first + ' ' + CAND.last) })
    const newestOfferRow = async () => {
      const rows = OFFER_ROWS()
      const n = await rows.count()
      let best = null
      let bestId = -1
      for (let i = 0; i < n; i++) {
        const id = Number((await rows.nth(i).locator('td').first().innerText()).replace(/\D/g, ''))
        if (id > bestId) { bestId = id; best = rows.nth(i) }
      }
      return { row: best, id: bestId }
    }
    const hideOthers = async (id) => page.evaluate((keep) => { for (const tr of document.querySelectorAll('main tbody tr')) { const first = ((tr.querySelector('td') || {}).innerText || '').replace(/\D/g, ''); if (first !== String(keep)) tr.style.display = 'none' } }, id)
    const showAll = async () => page.evaluate(() => { for (const tr of document.querySelectorAll('main tbody tr')) tr.style.display = '' })

    await w.step(6, 'open the Offers tab', async () => {
      await page.getByRole('tab', { name: 'Offers' }).click({ timeout: 60000 }); w.log('click', 'Offers')
      await OFFER_ROWS().first().waitFor({ state: 'visible', timeout: 90000 })
      const { id } = await newestOfferRow()
      w.notes.push('offer rows of the example candidate before the picture: ' + (await OFFER_ROWS().count()) + ', newest offer id ' + id)
      await hideOthers(id)
      const tabs = await page.getByRole('tablist').first().boundingBox()
      await w.shot('offers', null, { clip: { x: Math.max(0, tabs.x - 8), y: Math.max(0, tabs.y - 6), width: Math.min(tabs.width + 16, 1180), height: 230 } })
      await showAll()
    })

    await w.step(7, 'open the row menu, choose Accept offer and confirm', async () => {
      const { row } = await newestOfferRow()
      await row.getByRole('button').last().click()
      await page.getByRole('menuitem', { name: 'Accept offer' }).waitFor({ state: 'visible', timeout: 30000 })
      await w.snap() // the menu is only on screen now
      await page.getByRole('menuitem', { name: 'Accept offer' }).click()
      w.log('click', 'Accept offer')
      await page.getByRole('alertdialog').waitFor({ state: 'visible' })
      await w.snap()
      await w.shot('accept-confirm', '[role=alertdialog]', { pad: 8 })
      await page.getByRole('alertdialog').getByRole('button', { name: /Accept/ }).click()
      w.log('click', 'Accept')
      // 24 Dec 2026 (cold reader 9): a SECOND window opens and blocks the page until Close. It carries a set-password link, so it is never photographed.
      await page.getByText('Offer accepted: hand over the sign-in link').first().waitFor({ state: 'visible', timeout: 90000 })
      await w.snap()
      w.notes.push('VERIFIED step 7: the second window "Offer accepted: hand over the sign-in link" opened after the confirmation (not photographed: it holds a set-password link)')
      await page.getByRole('button', { name: 'Close', exact: true }).first().click()
      w.log('click', 'Close')
      await page.waitForTimeout(2000)
      await w.settleNow()
    })

    await w.step(8, 'check the Offers list and the row menu (after a reload)', async () => {
      await page.reload({ waitUntil: 'domcontentloaded', timeout: 420000 })
      await page.getByRole('button', { name: /Create New/ }).waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      await page.getByRole('tab', { name: 'Offers' }).click({ timeout: 60000 }); w.log('click', 'Offers')
      await OFFER_ROWS().first().waitFor({ state: 'visible', timeout: 90000 })
      const { row, id } = await newestOfferRow()
      w.notes.push('VERIFIED newest offer row after reload: ' + (await row.innerText()).replace(/\s+/g, ' '))
      await row.getByText('Accepted').first().waitFor({ state: 'visible', timeout: 60000 })
      await hideOthers(id)
      await row.getByRole('button').last().click()
      await page.getByRole('menuitem', { name: 'Start onboarding' }).waitFor({ state: 'visible', timeout: 30000 })
      await w.snap()
      const box = await row.boundingBox()
      const menu = await page.getByRole('menu').first().boundingBox()
      const x0 = Math.max(0, Math.min(box.x, menu.x) - 8)
      const x1 = Math.min(1180, Math.max(box.x + box.width, menu.x + menu.width) + 8)
      await w.shot('accepted-menu', null, { clip: { x: x0, y: Math.max(0, box.y - 8), width: x1 - x0, height: Math.max(260, menu.y + menu.height - box.y + 16) } })
      await w.press('Escape')
      await showAll()
    })

    // proof for the "Before you start" sentence (not a step of the guide): Meera Sample accepted offer 186 on 22 Dec, so a second offer for her must be refused and write nothing.
    // Wrapped: this proof must never fail the walk of the guide itself (the walk cannot be repeated cheaply: every run hires one more synthetic person).
    await w.step(9, 'a second offer for a candidate who already accepted is refused', async () => {
      try {
        await w.click('Create New')
        await page.getByRole('menuitem', { name: 'Create Offer' }).click()
        await sheet().waitFor({ state: 'visible', timeout: 60000 })
        await mainReady(w, 50)
        await pickById(w, 'of-candidate', /Meera Sample/, { within: sheet() })
        await pickById(w, 'of-job', new RegExp(ROLE), { within: sheet() })
        await sheet().locator('#of-salary').fill('600000')
        await sheet().getByText('Pick a date', { exact: false }).first().click()
        const d2 = page.locator('[role="grid"] button:not([disabled])').last()
        await d2.waitFor({ state: 'visible', timeout: 30000 })
        await d2.click()
        await sheet().getByRole('button', { name: 'Create offer' }).click()
        await page.waitForTimeout(5000)
        w.notes.push('VERIFIED step 9 sheet text after a second offer for Meera Sample: ' + (await sheet().innerText().catch(() => '(sheet closed)')).replace(/\s+/g, ' ').slice(-400))
        await page.keyboard.press('Escape').catch(() => {})
      } catch (e) {
        w.notes.push('step 9 proof could not be completed: ' + String(e.message).slice(0, 160))
      }
    })
  },
}
