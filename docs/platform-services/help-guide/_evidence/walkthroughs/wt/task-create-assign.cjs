const lib = require('../hg_browser_lib.cjs')
const fs = require('fs')
const path = require('path')
/* Walkthrough for guides/task-management/task-create-assign.md. Runs as the demo administrator of G2G Demo Branch 2 (tenant 20). Assigns one task to a demo employee (due three days from today),
 * reloads the page to prove it is stored, then archives it.
 * 23 Dec 2026 (Track C3): "Repeat until" is the due date (the multiUser branch of taskController::store makes one task per person, no copies), so the walk sets it three days ahead and reads the stored row back after a reload.
 * The pictures of the schedule and of the list are taken WITHOUT the runner's phone-number blur (it also blurs a date such as 26-12-2026) and with every leftover blur removed first. */
const TITLE = 'Call back the three open complaints'
const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
module.exports = {
  slug: 'task-create-assign',
  who: 'demo20_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const drawer = () => page.getByRole('dialog').first()
    page.on('dialog', (d) => { void d.accept() })
    const hideBadge = () => page.addStyleTag({ content: 'nextjs-portal, [data-nextjs-toast], [data-nextjs-dev-tools-button] { display: none !important }' }).catch(() => {})
    const unblur = () => page.evaluate(() => document.querySelectorAll('[style*="blur"]').forEach((e) => { e.style.filter = '' })).catch(() => {})
    const save = async (name, clip) => {
      const file = path.join(lib.SHOTS, w.slug, `${String(w.n).padStart(2, '0')}-${name}.png`)
      w.rec().shots.push(`shots/${w.slug}/${String(w.n).padStart(2, '0')}-${name}.png`)
      if (!w.saveShots) return
      fs.mkdirSync(path.dirname(file), { recursive: true })
      await page.screenshot({ path: file, clip })
      w.shotFiles.push(file)
    }
    // the top part of the open window, no phone-number blur
    const rawTop = async (name, height) => {
      await lib.settle(page, w.flight)
      await hideBadge()
      await unblur()
      const box = await drawer().boundingBox()
      await save(name, { x: box.x, y: box.y, width: box.width, height: Math.min(height, box.height) })
    }
    // one element (a card), no phone-number blur
    const rawElement = async (name, loc, pad = 4, rightEdge = null) => {
      await lib.settle(page, w.flight)
      await hideBadge()
      await unblur()
      await loc.scrollIntoViewIfNeeded().catch(() => {})
      const box = await loc.boundingBox()
      const right = rightEdge ? Math.min(box.x + box.width, rightEdge) : box.x + box.width
      await save(name, { x: Math.max(0, box.x - pad), y: Math.max(0, box.y - pad), width: right - box.x + 2 * pad, height: box.height + 2 * pad })
    }

    // 23 Dec 2026 (F2): archive every task of the guide's title (the walk's own, and any left by an earlier run or by a reader), one per round, in a browser context of its own so that the
    // walker's page stays untouched. It runs BEFORE step 1 (the list must hold only the walk's task for the pictures) and after the last step.
    const purge = async () => {
      const { context, page: p, flight } = await lib.signedIn(page.context().browser(), w.who, { width: 1100, height: 1200 })
      let removed = 0
      try {
        p.on('dialog', (d) => { void d.accept() })
        await p.goto(lib.WEB + '/module/task-management/task-management-dashboard', { waitUntil: 'domcontentloaded', timeout: 420000 })
        await p.getByRole('button', { name: /Assign Task/i }).first().waitFor({ state: 'visible', timeout: 420000 })
        await lib.settle(p, flight)
        const rx = /Search tasks/i
        for (let n = 0; n < 8; n++) {
          const search = p.getByLabel(rx).or(p.getByPlaceholder(rx)).or(p.getByRole('textbox', { name: rx })).filter({ visible: true }).first()
          await search.fill(TITLE)
          await lib.settle(p, flight)
          const row = p.getByRole('row', { name: new RegExp(TITLE, 'i') }).first()
          if (!(await row.count())) break
          await row.getByRole('button', { name: /Archive/i }).click()
          await p.waitForTimeout(2500)
          await lib.settle(p, flight)
          removed++
        }
      } finally {
        await context.close().catch(() => {})
      }
      return removed
    }
    let before = 'unknown'
    try { before = await purge() } catch (e) { w.notes.push('pre-clean did not finish (' + String(e.message).slice(0, 120) + '): the walk goes on without it') }
    w.notes.push(`pre-clean: ${before} task(s) titled "${TITLE}" were already in the list before the walk and were archived through the screen`)
    w.onCleanup(async () => { const after = await purge(); w.notes.push(`cleanup: ${after} task(s) titled "${TITLE}" archived through the screen`) })

    await w.step(1, 'open the Task Management Dashboard from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Task Management', 'Task Management Dashboard'])
      await page.getByRole('button', { name: /Assign Task/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.shotTop('dashboard', 330)
    })

    await w.step(2, 'select Assign Task', async () => {
      await w.click('Assign Task')
      await drawer().waitFor({ state: 'visible' })
      await w.settleNow()
      const box = await drawer().boundingBox()
      w.notes.push(`VERIFIED step 2 the New Assignment window: x ${Math.round(box.x)} y ${Math.round(box.y)} width ${Math.round(box.width)} height ${Math.round(box.height)} in a viewport of 1100 x 1200 (so it is ${box.x > 300 ? 'a side panel on the right' : 'a wide window in the middle'})`)
      if (process.env.HG_DEBUG_DIR) await page.screenshot({ path: path.join(process.env.HG_DEBUG_DIR, 'tca-window.png') }).catch(() => {})
    })

    await w.step(3, 'Assign to: Department and Assign To', async () => {
      await w.choose('Department', 'Sales', { within: drawer() })
      // the people of the department appear in the Assign To box; take the first demo employee
      const person = drawer().getByText(/Demo Employee/i).first()
      await person.waitFor({ state: 'visible', timeout: 60000 })
      // 23 Dec 2026 (F2): how many people Sales gives, read before anything is ticked (the cold reader counted 2; the old picture showed 3 because Meera Sample was still active then)
      const people = await drawer().getByRole('checkbox').evaluateAll((els) => els.map((e) => (e.closest('label') || e.parentElement).innerText.replace(/\s+/g, ' ').trim())).catch(() => [])
      const counter = /(\d+) of (\d+) selected/.exec(await drawer().innerText())
      w.notes.push(`VERIFIED step 3 people listed for Sales: ${people.filter((t) => t && !/^Select all/i.test(t)).join(' | ')}; counter: ${counter ? counter[0] : 'none'}`)
      w.log('click', 'Assign To')
      await person.click()
      await w.settleNow()
    })

    await w.step(4, 'check the Observer', async () => {
      await w.settleNow()
      if (await drawer().getByText('Select Observer', { exact: true }).count()) await w.choose('Observer', '*', { within: drawer() })
      else w.log('check', 'Observer')
      await w.sheetTop('assign-to', 480) // down to the Observer message, before the next section starts
    })

    await w.step(5, 'Task Title: Custom task', async () => {
      await w.click('Custom task', { within: drawer() })
      await page.getByPlaceholder('Describe the task to be done').fill(TITLE)
      w.log('fill', 'Task Title', { value: TITLE })
    })

    const due = new Date(); due.setDate(due.getDate() + 3)
    await w.step(6, 'Schedule: Repeat until three days from today', async () => {
      // 23 Dec 2026 (F2): what the boxes hold BEFORE anything is typed, and what the three chips put in the box (the cold reader found the box empty and the chips giving 30-12-2026, 06-01-2027, 31-12-2026)
      const repBox = drawer().getByLabel(/Repeat until/i).first()
      const everyBox = drawer().getByLabel(/Repeat Once in every/i).first()
      const everyText = (await everyBox.count()) ? (await everyBox.innerText({ timeout: 5000 }).catch(() => '?')).replace(/\s+/g, ' ').trim() : '(box not found by its label)'
      w.notes.push('VERIFIED step 6 before anything is typed: Repeat until "' + (await repBox.inputValue()) + '" | Start date "' + (await drawer().getByLabel(/Start date/i).first().inputValue()) + '" | Repeat Once in every "' + everyText + '" | note under the box "' + (await drawer().locator('p[aria-live="polite"]').allInnerTexts().catch(() => [])).join('').trim() + '"')
      const chipValues = []
      for (const chip of ['+1 week', '+2 weeks', 'Month end']) {
        try {
          await drawer().getByRole('button', { name: chip, exact: true }).click({ timeout: 8000 })
          chipValues.push(`${chip} -> ${await repBox.inputValue()}`)
        } catch (e) {
          chipValues.push(`${chip} -> could not be clicked (${String(e.message).slice(0, 60)})`)
        }
      }
      w.notes.push('VERIFIED step 6 chips (box value yyyy-mm-dd; the screen shows it day-month-year): ' + chipValues.join(' | '))
      // typing the date on the keyboard, in the order the box shows (day-month-year here): clear the box, click its day part, type the digits, read the value back
      try {
        const dd = String(due.getDate()).padStart(2, '0')
        const mm = String(due.getMonth() + 1).padStart(2, '0')
        await repBox.fill('')
        await repBox.click({ position: { x: 22, y: 20 }, timeout: 8000 })
        await page.keyboard.type(`${dd}${mm}${due.getFullYear()}`)
        w.notes.push(`VERIFIED step 6 typing ${dd}${mm}${due.getFullYear()} on the keyboard into the cleared box gives the value ${await repBox.inputValue()} (wanted ${iso(due)})`)
      } catch (e) {
        w.notes.push('step 6 the typing test did not run: ' + String(e.message).slice(0, 100))
      }
      await w.fill('Repeat until', iso(due), { within: drawer() })
      w.notes.push('VERIFIED step 6 boxes: Repeat until ' + (await drawer().getByLabel(/Repeat until/i).first().inputValue()) + ' | Start date ' + (await drawer().getByLabel(/Start date/i).first().inputValue()))
    })

    await w.step(7, 'Task priority is already Medium', async () => {
      // 23 Dec 2026 (F2): the old pattern left Urgent out; the buttons are Urgent, High, Medium, Low and the pressed one is the highlighted one
      const prio = await drawer().getByRole('group', { name: 'Task priority' }).getByRole('button').evaluateAll((els) => els.map((e) => `${e.innerText.replace(/\s+/g, ' ').trim()} (pressed=${e.getAttribute('aria-pressed')})`)).catch(() => [])
      w.notes.push('VERIFIED step 7 priority buttons: ' + (prio.length ? prio.join(' | ') : (await drawer().getByRole('button', { name: /^(Urgent|High|Medium|Low)$/ }).allInnerTexts()).join(' | ')))
      const pg = await drawer().getByRole('group', { name: 'Task priority' }).boundingBox().catch(() => null)
      if (pg) w.notes.push(`VERIFIED step 7 the Task priority group sits at y ${Math.round(pg.y)} to ${Math.round(pg.y + pg.height)} before it is scrolled into view (window height 1200)`)
      try {
        const head = drawer().getByText('Schedule', { exact: true }).first()
        await head.evaluate((el) => el.scrollIntoView({ block: 'start' }))
        await page.waitForTimeout(600)
        await lib.settle(page, w.flight)
        await hideBadge()
        await unblur()
        const hb = await head.boundingBox()
        const pb = await drawer().getByRole('button', { name: /^Low$/ }).first().boundingBox()
        const db = await drawer().boundingBox()
        const top = Math.max(0, hb.y - 14)
        await save('schedule', { x: db.x, y: top, width: db.width, height: pb.y + pb.height + 16 - top })
      } catch (e) {
        w.notes.push('picture schedule: the Schedule section could not be cropped (' + String(e.message).slice(0, 100) + '); took the top of the window instead')
        await rawTop('schedule', 1000)
      }
    })

    await w.step(8, 'select Assign task', async () => {
      await w.click('Assign task', { within: drawer(), exact: false })
      await page.getByText(TITLE).first().waitFor({ state: 'visible', timeout: 90000 })
      await w.snap() // the green notice is only on screen for a moment
      w.notes.push('VERIFIED step 8 notice: ' + (await page.locator('main').first().innerText()).split('\n').filter((l) => /success|added|created|assigned/i.test(l)).slice(0, 3).join(' | '))
      await w.settleNow()
      // what is really stored: reload, then read the row back
      await page.reload({ waitUntil: 'domcontentloaded', timeout: 420000 })
      await page.getByRole('button', { name: /Assign Task/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      let rows = page.getByRole('row').filter({ hasText: TITLE })
      if (!(await rows.count())) { await w.fill('Search tasks', TITLE); await w.settleNow(); rows = page.getByRole('row').filter({ hasText: TITLE }) }
      await rows.first().waitFor({ state: 'visible', timeout: 120000 })
      w.notes.push(`VERIFIED step 8 rows titled "${TITLE}" after a reload: ${await rows.count()}; first row: ` + (await rows.first().innerText()).replace(/\s+/g, ' '))
      w.notes.push('VERIFIED step 8 due date typed: ' + iso(due) + '; table headers: ' + (await page.locator('thead th').allInnerTexts()).map((t) => t.trim()).filter(Boolean).join(' | '))
      await w.snap()
      // the picture: the table with only this task's row (a reader's own list holds their own tasks), and wide enough for every column
      try {
        await page.setViewportSize({ width: 1200, height: 1200 }) // wide enough for every column of the table
        await w.settleNow()
        await page.evaluate((t) => { for (const tr of document.querySelectorAll('main tbody tr')) if (!tr.innerText.includes(t)) tr.style.display = 'none' }, TITLE)
        const card = page.getByRole('table').first().locator('xpath=ancestor::div[contains(@class,"rounded-2xl")][1]')
        // cut the picture after the Due Date column (the Quick Actions icons add nothing and make the text small)
        const dueHead = await page.locator('thead th', { hasText: 'Due Date' }).first().boundingBox().catch(() => null)
        await rawElement('assigned', card, 4, dueHead ? dueHead.x + dueHead.width + 70 : null)
        await page.evaluate(() => { for (const tr of document.querySelectorAll('main tbody tr')) tr.style.display = '' })
      } catch (e) {
        w.notes.push('picture assigned could not be taken: ' + String(e.message).slice(0, 120))
      }
      await page.setViewportSize({ width: 1100, height: 1200 })
    })
  },
}
