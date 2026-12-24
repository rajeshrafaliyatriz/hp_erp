/* Walkthrough for guides/task-management/task-my-tasks.md. Runs as the demo administrator of G2G Demo Branch 2 (tenant 20; Task Management is switched on there).
 * Adds one own task with the quick-add bar, reloads to check it was kept, opens it, changes its status with a remark, then deletes it again from the list (select it, Delete).
 * 23 Dec 2026 (Track F2): the walk also WRITES DOWN (walk_notes, lines starting VERIFIED) what the cold reader reported: the rail before the first click, the Add button before and after typing, the notice's colour, the tab selected after the reload. */
const path = require('path')
const lib = require('../hg_browser_lib.cjs')
const TITLE = 'Call the vendor about the invoice'
module.exports = {
  slug: 'task-my-tasks',
  who: 'demo20_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    page.on('dialog', (d) => { void d.accept() }) // the Delete confirmation is the browser's own confirm()
    const panel = () => page.getByRole('dialog').first()

    const lib_web = () => process.env.HG_WEB || 'http://localhost:3000'
    // 23 Dec 2026 (F2): delete every task of the guide's title (the walk's own, and any left by an earlier run or by a reader), one per round, in a browser context of its own so that the
    // walker's page, and the sidebar state this app remembers across page loads, stay untouched. It runs BEFORE step 1 (the list must hold only the walk's task for the pictures) and after the last step.
    const purge = async () => {
      const { context, page: p, flight } = await lib.signedIn(page.context().browser(), w.who, { width: 1100, height: 1200 })
      let removed = 0
      try {
        p.on('dialog', (d) => { void d.accept() }) // the Delete confirmation is the browser's own confirm()
        for (let n = 0; n < 8; n++) {
          await p.goto(lib_web() + '/module/task-management/my-tasks', { waitUntil: 'domcontentloaded', timeout: 420000 }).catch(() => {})
          await p.getByPlaceholder(/Add a task for today/).waitFor({ state: 'visible', timeout: 240000 }).catch(() => {})
          await lib.settle(p, flight)
          await p.getByRole('button', { name: /^All Tasks$/ }).click().catch(() => {})
          await lib.settle(p, flight)
          const box = p.getByRole('checkbox', { name: new RegExp(`Select ${TITLE}`, 'i') }).first()
          if (!(await box.count())) break
          await box.check()
          await p.getByRole('button', { name: /^Delete$/ }).first().click()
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
    w.notes.push(`pre-clean: ${before} task(s) titled "${TITLE}" were already in the list before the walk and were deleted through the screen`)
    w.onCleanup(async () => { const after = await purge(); w.notes.push(`cleanup: ${after} task(s) titled "${TITLE}" deleted through the screen`) })

    await w.step(1, 'open My Tasks from the sidebar', async () => {
      await w.open('/dashboard')
      // 23 Dec 2026 (F2): write down what the rail holds before the first click, so the guide's words for the icon match the screen
      const rail = await page.locator('[aria-label="Primary Navigation"]').first().evaluate((nav) => Array.from(nav.querySelectorAll('a, button')).filter((e) => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 }).map((e, i) => `${i + 1}: ${(e.getAttribute('aria-label') || e.innerText || e.getAttribute('title') || '').replace(/\s+/g, ' ').trim().slice(0, 60)}`)).catch(() => [])
      w.notes.push('VERIFIED step 1 sidebar rail before the first click (position: name): ' + rail.join(' | '))
      await w.sidebar(['Task Management', 'My Tasks'])
      await page.getByPlaceholder(/Add a task for today/).waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.shotTop('first-view', 760)
    })

    // 23 Dec 2026 (F2): the Add button's look, read from the screen (the cold reader called it "grey"; it is a faded blue)
    const addLook = () => page.getByRole('button', { name: 'Add', exact: true }).first().evaluate((e) => { const c = getComputedStyle(e); return `disabled=${e.disabled} opacity=${c.opacity} background=${c.backgroundColor}` })
    await w.step(2, 'type the task in the bar', async () => {
      w.notes.push('VERIFIED step 2 Add button before anything is typed: ' + (await addLook().catch((e) => 'unreadable ' + e.message)))
      await w.fill('Add a task for today… press Enter', TITLE)
      w.notes.push('VERIFIED step 2 Add button after typing: ' + (await addLook().catch((e) => 'unreadable ' + e.message)))
      await w.shotTop('bar', 380)
    })

    await w.step(3, 'select Add', async () => {
      await w.click('Add', { exact: true })
      await w.waitText('Task added.')
      // the notice is on screen only for a moment: read its colour and take an evidence picture (outside the repo) at once
      const noticeLook = await page.getByText('Task added.', { exact: false }).first().evaluate((e) => {
        let n = e
        for (let i = 0; i < 5 && n; i++, n = n.parentElement) {
          const bg = getComputedStyle(n).backgroundColor
          if (bg && bg !== 'rgba(0, 0, 0, 0)' && bg !== 'transparent') return `text="${(e.innerText || '').trim()}" background=${bg} text-colour=${getComputedStyle(e).color} role=${n.getAttribute('role') || e.getAttribute('role') || ''}`
        }
        return `text="${(e.innerText || '').trim()}" no background found on the element or its parents`
      }).catch((e) => 'unreadable ' + e.message)
      w.notes.push('VERIFIED step 3 notice: ' + noticeLook)
      if (process.env.HG_DEBUG_DIR) await page.screenshot({ path: path.join(process.env.HG_DEBUG_DIR, 'mt-notice.png') }).catch(() => {})
      await w.settleNow()
    })

    await w.step(4, 'reload and find the task under All Tasks', async () => {
      await page.reload({ waitUntil: 'domcontentloaded' })
      await page.getByPlaceholder(/Add a task for today/).waitFor({ state: 'visible', timeout: 120000 })
      await w.settleNow()
      // 23 Dec 2026 (F2): which tab is selected right after the reload, BEFORE the walk clicks anything
      const tabsNow = await page.evaluate(() => {
        const tabs = Array.from(document.querySelectorAll('[role=tab]'))
        if (tabs.length) return tabs.map((t) => `${(t.innerText || '').replace(/\s+/g, ' ').trim()}: aria-selected=${t.getAttribute('aria-selected')} data-state=${t.getAttribute('data-state')}`)
        const all = Array.from(document.querySelectorAll('button, a, div, span')).find((e) => (e.innerText || '').trim() === 'All Tasks')
        return all ? [`All Tasks (not a role=tab element): aria-selected=${all.getAttribute('aria-selected')} aria-pressed=${all.getAttribute('aria-pressed')} data-state=${all.getAttribute('data-state')} colour=${getComputedStyle(all).color} class=${String(all.className).slice(0, 100)}`] : ['(no tab found)']
      })
      w.notes.push('VERIFIED step 4 tabs right after the reload, before any click: ' + tabsNow.join(' | '))
      await w.click('All Tasks', { exact: true })
      await page.getByText(TITLE).first().waitFor({ state: 'visible', timeout: 60000 })
      const row = page.getByRole('row').filter({ hasText: TITLE }).first()
      w.notes.push('VERIFIED after reload the All Tasks row reads: ' + (await row.innerText()).replace(/\s+/g, ' ').trim())
      await w.shotTop('list', 760)
    })

    await w.step(5, 'open the task', async () => {
      await page.getByRole('row').filter({ hasText: TITLE }).first().getByText(TITLE).click()
      await panel().waitFor({ state: 'visible', timeout: 120000 })
      await w.settleNow()
      w.notes.push('VERIFIED step 5 panel buttons: ' + (await panel().getByRole('button').allInnerTexts()).map((t) => t.replace(/\s+/g, ' ').trim()).filter(Boolean).slice(0, 20).join(' | '))
      await w.sheetTop('panel', 700)
    })

    await w.step(6, 'change the status to In Progress with a remark', async () => {
      await panel().getByRole('button', { name: /Change status/i }).first().click()
      const group = page.getByRole('radiogroup', { name: /New status/i })
      await group.waitFor({ state: 'visible', timeout: 30000 })
      w.notes.push('VERIFIED step 6 status choices: ' + (await group.getByRole('radio').allInnerTexts()).map((t) => t.trim()).join(' | '))
      await group.getByRole('radio', { name: /IN.?PROGRESS/i }).click()
      await page.getByLabel(/Remarks/i).fill('Started the call list')
      await w.snap() // the choices and the remark box are on screen only while the small window is open
      await w.shot('status-menu', page.locator('[data-radix-popper-content-wrapper]').first(), { pad: 8 })
      await w.click('Confirm')
      await w.settleNow()
    })

    await w.step(7, 'close the panel and look at the In Progress card', async () => {
      await page.keyboard.press('Escape')
      await w.settleNow()
      await w.shotTop('cards', 760)
      w.notes.push('VERIFIED step 7 In Progress card: ' + ((await page.getByRole('button', { name: /^In Progress/ }).first().innerText()).replace(/\s+/g, ' ')))
    })
  },
}
