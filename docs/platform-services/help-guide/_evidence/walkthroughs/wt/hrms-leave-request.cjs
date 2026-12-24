/* Walkthrough for guides/hrms/hrms-leave-request.md. Runs as the demo administrator of G2G Demo Branch 1 (tenant 19; HRIT Management switched on there on 22 Dec, leave type "Casual Leave" made through Leave Configuration).
 * Opens Leave Configuration > Roles & Access, applies for one day of leave on behalf of Demo Employee 01 (branch1), opens the request and approves it. The screens give an approver no way to undo an approved
 * request of somebody else's, so one approved request stays behind (listed in tracks/C-content.md).
 *
 * 23 Dec 2026 (Track C3), what the first real run taught:
 *  - The two date boxes are buttons whose accessible name is their LABEL ("Start Date", "End Date"), not their placeholder, so the shared pickDate helper clicked the wrong box (the failure of 22 Dec). Here they are found by id (#fromDate, #toDate).
 *  - The first real run (10:57) created request 276 (Demo Employee 01, 30 Dec, pending) but the list stayed at "0 Requests": in an organisation where nobody has opened Leave Configuration > Roles & Access yet there is no
 *    hrms_leave_role_permissions row, so the administrator's authority is "Self scope, may not approve" (ResolvesLeaveAuthority::NO_ROW) and GET /api/leave/roles creates the standard table the first time it is opened.
 *    So the guide now starts with that tab (steps 1 and 2), and this walk rejects the leftover pending request 276 (setup, in step 3, best effort) and uses another day (offset 8) so the two cannot collide.
 *  - The day is the first working day from `offset` days ahead (a weekly off is not counted by the server). A re-run on the same day needs another HG_LEAVE_OFFSET (the product refuses overlapping leave). */
const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
module.exports = {
  slug: 'hrms-leave-request',
  who: 'demo19_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const drawer = () => page.getByRole('dialog').first()
    const NAME = 'Demo Employee 01 (branch1)'
    const offset = Number(process.env.HG_LEAVE_OFFSET || 8)
    const day = new Date(); day.setDate(day.getDate() + offset)
    while ([0, 6].includes(day.getDay())) day.setDate(day.getDate() + 1)
    const DAY = iso(day)
    const rowOf = (statusRx) => page.getByRole('row').filter({ hasText: NAME }).filter({ hasText: statusRx })
    const eyeOf = (row) => row.getByRole('button', { name: /details/i })
    const text = async (loc, n = 700) => { try { return (await loc.innerText()).replace(/\s+/g, ' ').slice(0, n) } catch (e) { return '(unreadable)' } }

    const pickById = async (id) => {
      w.log('pickDate', id, { value: DAY })
      await drawer().locator('#' + id).click()
      await page.locator('[data-day]').first().waitFor({ state: 'visible', timeout: 20000 }) // the calendar has opened
      const cell = page.locator(`[data-day="${DAY}"] button, button[data-day="${DAY}"]`).first()
      for (let i = 0; i < 6 && !(await cell.isVisible().catch(() => false)); i++) await page.getByRole('button', { name: /next month/i }).first().click()
      await cell.click()
      await w.settleNow()
    }
    // a picture of the list from the notice down, with only the rows that match (a reader's own list holds their own requests): never fails the walk
    const listPicture = async (name, rowRx) => {
      try {
        await page.evaluate((src) => {
          const rx = new RegExp(src, 'i')
          for (const tr of document.querySelectorAll('main tbody tr')) if (!rx.test(tr.innerText)) tr.style.display = 'none'
        }, rowRx.source)
        const main = await page.locator('main').first().boundingBox()
        const alertBox = await page.locator('[role=alert]').first().boundingBox().catch(() => null)
        const lastRow = page.locator('main tbody tr:visible').last()
        const lb = await lastRow.boundingBox()
        const top = alertBox ? alertBox.y - 8 : main.y + 100
        await w.shot(name, null, { clip: { x: main.x, y: Math.max(0, top), width: main.width, height: lb.y + lb.height + 12 - Math.max(0, top) } })
      } catch (e) { w.notes.push(`picture ${name} failed: ` + String(e.message).slice(0, 100)) }
      finally { await page.evaluate(() => { for (const tr of document.querySelectorAll('main tbody tr')) tr.style.display = '' }).catch(() => {}) }
    }

    await w.step(1, 'open Leave Configuration and its Roles & Access tab', async () => {
      await w.open('/dashboard')
      await w.sidebar(['HRIT Management', 'Leave management'])
      await w.snap()
      await w.sidebar(['Leave management', 'Leave Configuration'])
      await page.getByText('Leave Types', { exact: true }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.click('Roles & Access')
      await page.getByText('Scope of Access', { exact: false }).first().waitFor({ state: 'visible', timeout: 120000 })
      await w.settleNow()
    })
    await w.step(2, 'look at the row of the signed-in role', async () => {
      const rows = await page.getByRole('row').allInnerTexts()
      w.notes.push('VERIFIED step 2 Roles & Access rows: ' + rows.map((t) => t.replace(/\s+/g, ' ').trim()).join(' || ').slice(0, 1400))
      w.log('see', 'Roles & Access')
      try {
        const card = w.card('Roles & Access')
        const cb = await card.boundingBox()
        await w.shot('roles', null, { clip: { x: cb.x, y: cb.y, width: Math.min(cb.width, 820), height: cb.height } })
      } catch (e) { w.notes.push('picture roles failed: ' + String(e.message).slice(0, 100)); try { await w.shotTop('roles', 560) } catch (e2) { /* no picture */ } }
    })
    await w.step(3, 'open Leave Requests from the sidebar', async () => {
      // the page change folded the sidebar back to icons (the 23 Dec 11:38 run waited 60 s for a "Leave management" that was not there): open the module again, as the guide says
      await w.sidebar(['HRIT Management', 'Leave management'])
      await w.snap()
      await w.sidebar(['Leave management', 'Leave Requests'])
      await page.getByRole('button', { name: /Apply Leave/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      w.notes.push('VERIFIED step 3 Leave Requests header: ' + (await text(page.locator('main').first(), 320)))
      // setup, not a step of the guide: the first attempt of 23 Dec left request 276 (Demo Employee 01, 30 Dec) pending; reject it so that the list holds no open request before the guide starts
      try {
        const old = rowOf(/Pending/i)
        const n = await old.count()
        w.notes.push('setup: pending requests of ' + NAME + ' before the walk: ' + n)
        for (let i = 0; i < Math.min(n, 3); i++) {
          await eyeOf(rowOf(/Pending/i).first()).click()
          await drawer().waitFor({ state: 'visible', timeout: 60000 })
          await w.settleNow()
          await drawer().getByRole('button', { name: /^Reject$/ }).click()
          await drawer().waitFor({ state: 'hidden', timeout: 60000 }).catch(() => {})
          await w.settleNow()
          w.notes.push('setup: rejected one leftover pending request')
        }
      } catch (e) { w.notes.push('setup: could not reject the leftover request: ' + String(e.message).slice(0, 120)) }
      await w.shotTop('list', 330)
    })
    await w.step(4, 'select Apply Leave', async () => {
      await w.click('Apply Leave')
      await drawer().waitFor({ state: 'visible', timeout: 240000 })
      await w.settleNow()
    })
    await w.step(5, 'choose the Employee', async () => {
      await w.choose('Employee', NAME, { within: drawer() })
    })
    await w.step(6, 'choose the Leave Type', async () => {
      await w.choose('Leave Type', 'Casual Leave', { within: drawer() })
    })
    await w.step(7, 'pick Start Date and End Date', async () => {
      await pickById('fromDate')
      await pickById('toDate')
      const boxes = await drawer().locator('#fromDate, #toDate').evaluateAll((els) => els.map((e) => e.id + '=' + e.innerText.trim()))
      w.notes.push('VERIFIED step 7 date boxes: ' + boxes.join(' | ') + ' (typed day ' + DAY + '); Duration box: ' + (await drawer().locator('#duration').inputValue().catch(() => '?')))
    })
    await w.step(8, 'type the Reason', async () => {
      await w.fill('Reason', 'Family function', { within: drawer() })
      await w.sheetTop('apply', 560)
    })
    await w.step(9, 'select Submit Request', async () => {
      await w.click('Submit Request', { within: drawer() })
      await rowOf(/Pending/i).first().waitFor({ state: 'visible', timeout: 90000 })
      await w.snap() // the notice above the list stays until it is dismissed, but take the snapshot while it is certainly there
      await w.settleNow()
      w.notes.push('VERIFIED step 9 page text after submit: ' + (await page.locator('main').first().innerText()).split('\n').filter((l) => /request|leave|submitted|applied|success/i.test(l)).slice(0, 8).join(' | ').slice(0, 400))
      w.notes.push('VERIFIED step 9 row: ' + (await text(rowOf(/Pending/i).first(), 400)))
      await listPicture('submitted', /Pending/)
    })
    await w.step(10, 'open the request', async () => {
      await page.setViewportSize({ width: 1100, height: 1000 }) // a shorter panel, so the picture shows the buttons at its foot
      await eyeOf(rowOf(/Pending/i).first()).click()
      await drawer().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      w.notes.push('VERIFIED step 10 drawer buttons: ' + (await drawer().getByRole('button').allInnerTexts()).map((t) => t.trim()).filter(Boolean).join(' | '))
      w.notes.push('VERIFIED step 10 drawer text: ' + (await text(drawer(), 900)))
      await w.shotDialog('details')
    })
    await w.step(11, 'select Approve', async () => {
      await w.click('Approve', { within: drawer() })
      await rowOf(/Approved/i).first().waitFor({ state: 'visible', timeout: 90000 })
      await w.snap() // the notice
      await w.settleNow()
      w.notes.push('VERIFIED step 11 row after approve: ' + (await text(rowOf(/Approved/i).first(), 400)))
      w.notes.push('VERIFIED step 11 notice text: ' + (await page.locator('main').first().innerText()).split('\n').filter((l) => /updated|approved|success/i.test(l)).slice(0, 4).join(' | ').slice(0, 300))
      await listPicture('approved', /Approved/)
      // what is really stored: reload and read the row again
      await page.reload({ waitUntil: 'domcontentloaded', timeout: 420000 })
      await page.getByRole('button', { name: /Apply Leave/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await rowOf(/Approved/i).first().waitFor({ state: 'visible', timeout: 120000 })
      await w.settleNow()
      w.notes.push('VERIFIED step 11 row AFTER A RELOAD: ' + (await text(rowOf(/Approved/i).first(), 400)))
      w.notes.push('VERIFIED step 11 header line after a reload: ' + (await page.locator('main h1 + p').first().innerText().catch(() => '?')))
    })
    // proof for the Expected result (not a step of the guide): the balance in the panel after the approval. Wrapped: it must not fail the walk.
    await w.step(12, 'reopen the panel after the approval and read the balance', async () => {
      try {
        await eyeOf(rowOf(/Approved/i).first()).click()
        await drawer().waitFor({ state: 'visible', timeout: 60000 })
        await w.settleNow()
        w.notes.push('VERIFIED step 12 panel after approval: ' + (await text(drawer(), 1100)))
        w.notes.push('VERIFIED step 12 footer buttons after approval: ' + (await drawer().getByRole('button').allInnerTexts()).map((t) => t.trim()).filter(Boolean).join(' | '))
        await w.press('Escape')
      } catch (e) { w.notes.push('step 12 proof failed: ' + String(e.message).slice(0, 120)) }
    })
  },
}
