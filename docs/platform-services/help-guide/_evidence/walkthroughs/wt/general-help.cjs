/* Walkthrough for guides/general/general-help.md (Track E3; rewritten by Track E4 on 23 Dec 2026). Runs as the demo administrator of G2G Demo Branch 1 (tenant 19).
 * Since 23 Dec the platform's own guides are seeded on dev (they live once in the master organisation and every organisation reads them), so the walk reads the REAL Help guide and needs no
 * practice upload. (E3's first version put two copies of built guides into the organisation, which showed every title twice in the pictures.)
 * It saves nothing except one "Was this useful?" answer, which the product keeps as a statistics row (help_guide_events) of the synthetic organisation.
 * Setup (not a step of the guide): two read-only looks as demo19_emp1, a second window of the same browser, so the guide can say what an employee sees. */
const { peekHelpGuide } = require('./e3-common.cjs')

/** What an employee sees at the two doors: the grid icon panel, and the bar behind the arrow beside the bell. Read-only, a second window of the same browser (no second lock). */
async function peekDoors(w, who) {
  const lib = require('../hg_browser_lib.cjs')
  const browser = w.page.context().browser()
  const { context, page, flight } = await lib.signedIn(browser, who, { width: 1440, height: 1100 })
  const out = []
  try {
    await lib.open(page, flight, '/dashboard')
    const grid = page.getByRole('button', { name: /Platform services and AI/i })
    const toggle = page.getByRole('button', { name: /Toggle platform services/i })
    out.push(`grid icon buttons: ${await grid.count()}, bell-arrow buttons: ${await toggle.count()}`)
    if (await grid.count()) {
      await grid.first().click()
      await page.getByText('Roles and permissions', { exact: true }).first().waitFor({ state: 'visible', timeout: 30000 }).catch(() => {})
      await page.waitForTimeout(800)
      out.push('grid panel: ' + (await page.locator('body').innerText()).replace(/\s+/g, ' ').match(/Platform services.{0,260}/)?.[0])
      await page.keyboard.press('Escape')
      await page.waitForTimeout(500)
    }
    if (await toggle.count()) {
      await toggle.first().click()
      const bar = page.getByRole('navigation', { name: 'Platform services' })
      await bar.getByRole('link').first().waitFor({ state: 'visible', timeout: 30000 }).catch(() => {})
      out.push('bar: ' + (await bar.innerText().catch(() => '(none)')).replace(/\s+/g, ' '))
      out.push('bar has a Help guide button: ' + (await bar.getByRole('button', { name: /^Help guide$/ }).count()))
    }
  } finally { await context.close() }
  return out.join(' | ')
}

module.exports = {
  slug: 'general-help',
  who: 'demo19_admin',
  viewport: { width: 1440, height: 1100 },
  async run(w) {
    const page = w.page
    const sheet = () => page.getByRole('dialog').first()

    // setup, not a step: what a person with the Employee profile sees
    try { w.notes.push(`VERIFIED as demo19_emp1, Help guide screen says: ${await peekHelpGuide(w, 'demo19_emp1')}`) } catch (e) { w.notes.push(`peek (list) as demo19_emp1 failed: ${String(e.message).slice(0, 160)}`) }
    try { w.notes.push(`VERIFIED as demo19_emp1, the two doors: ${await peekDoors(w, 'demo19_emp1')}`) } catch (e) { w.notes.push(`peek (doors) as demo19_emp1 failed: ${String(e.message).slice(0, 160)}`) }

    const openHelpGuide = async () => {
      w.log('click', 'Platform services and AI')
      await page.getByRole('button', { name: /Platform services and AI/i }).first().click()
      await page.getByText('Roles and permissions', { exact: true }).first().waitFor({ state: 'visible', timeout: 30000 })
      w.log('click', 'Help guide')
      const tile = page.getByRole('link', { name: /^Help guide$/ }).or(page.getByRole('button', { name: /^Help guide$/ })).or(page.getByRole('menuitem', { name: /^Help guide$/ }))
      await tile.last().click()
      await page.getByLabel('Search guides').first().waitFor({ state: 'visible', timeout: 150000 })
    }

    await w.step(1, 'open Help guide from the grid icon', async () => {
      await w.open('/dashboard')
      await openHelpGuide()
      await page.getByRole('button', { name: /Create and manage departments/ }).first().waitFor({ state: 'visible', timeout: 150000 })
      await page.getByText('Was this useful?').first().waitFor({ state: 'visible', timeout: 150000 }) // the first guide opens by itself on a wide screen
      await page.waitForTimeout(3000)
      await w.settleNow()
      w.notes.push('central screen, rail: ' + (await page.getByLabel('Modules and guide activity').innerText()).replace(/\s+/g, ' ').slice(0, 300))
      await w.shotMain('central')
    })

    await w.step(2, 'type a word in Search guides', async () => {
      await w.fill('Search guides', 'department')
      await page.waitForTimeout(1500)
      await w.settleNow()
      w.notes.push('search "department" rows: ' + (await page.getByRole('group', { name: /Search results/ }).innerText().catch(() => '(none)')).replace(/\s+/g, ' ').slice(0, 500))
      w.notes.push('search "department": rail counts: ' + (await page.getByLabel('Modules and guide activity').innerText()).replace(/\s+/g, ' ').slice(0, 200))
    })

    await w.step(3, 'clear the search and pick a module on the left', async () => {
      await w.fill('Search guides', '')
      await page.waitForTimeout(1500)
      await w.settleNow()
      const rail = page.getByLabel('Modules and guide activity')
      w.log('click', 'Organizational Management')
      await rail.getByRole('button', { name: /Organizational Management/ }).first().click()
      await w.settleNow()
      w.notes.push('rail text: ' + (await rail.innerText()).replace(/\s+/g, ' ').slice(0, 300))
      w.notes.push('list after picking the module: ' + (await page.getByRole('group', { name: /Organizational Management/ }).innerText().catch(() => '(none)')).replace(/\s+/g, ' ').slice(0, 600))
    })

    await w.step(4, 'select a guide in the list', async () => {
      await page.getByRole('button', { name: /Create and manage departments/ }).first().click()
      await page.getByText('Was this useful?').first().waitFor({ state: 'visible', timeout: 60000 })
      await page.getByRole('link', { name: /Open the PDF/ }).first().waitFor({ state: 'visible', timeout: 60000 }).catch(() => {})
      await page.waitForTimeout(2500)
      await w.settleNow()
      await w.shotMain('reader')
    })

    await w.step(5, 'answer Was this useful?', async () => {
      await w.snap() // the Yes and No buttons are replaced by "Thanks, noted." after the click, so the replay must see them first
      await w.click('Yes')
      await page.getByText('Thanks, noted.').first().waitFor({ state: 'visible', timeout: 30000 })
    })

    await w.step(6, 'select Open this screen', async () => {
      await w.click('Open this screen')
      await page.getByRole('button', { name: /Add Department/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
    })

    await w.step(7, 'open the bar with the arrow beside the bell and select Help guide', async () => {
      w.log('click', 'Toggle platform services')
      await page.getByRole('button', { name: /Toggle platform services/i }).first().click()
      const bar = page.getByRole('navigation', { name: 'Platform services' })
      const pills = bar.getByRole('button', { name: /^Help guide$/ })
      await pills.first().waitFor({ state: 'visible', timeout: 30000 })
      w.notes.push('bar items on a module screen: ' + (await bar.innerText()).replace(/\s+/g, ' '))
      await page.waitForTimeout(600)
      const box = await bar.boundingBox() // the bar sits above <main>: the picture runs from the top of the page to the bottom of the bar
      await w.shot('bar', null, { clip: { x: 0, y: 0, width: 1440, height: Math.round(box.y + box.height + 22) } })
      w.log('click', 'Help guide')
      await pills.first().click()
      await sheet().getByText(/Help for /).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      w.notes.push('sheet text: ' + (await sheet().innerText()).replace(/\s+/g, ' ').slice(0, 1800))
      w.notes.push('VERIFIED sheet headings and guide buttons: ' + JSON.stringify(await sheet().evaluate((root) => {
        const out = []
        for (const el of root.querySelectorAll('h2, h3, h4, [role=heading], button')) {
          const t = (el.getAttribute('aria-label') || el.innerText || '').replace(/\s+/g, ' ').trim()
          if (t) out.push((el.tagName === 'BUTTON' ? 'btn: ' : 'hdr: ') + t.slice(0, 60))
        }
        return out
      })))
      await w.sheetTop('sheet', 640)
    })

    await w.step(8, 'read a guide in the panel, See all help, Esc', async () => {
      await sheet().getByRole('button', { name: /Create and manage departments/ }).first().click()
      await sheet().getByText('Was this useful?').first().waitFor({ state: 'visible', timeout: 60000 })
      await page.waitForTimeout(2000)
      // 23 Dec (Track F3): the control that returns to the list is called "All help for <module>", not "Back"; See all help is a button of the LIST, not of the reading view
      const backs = (await sheet().getByRole('button', { name: /All help for/ }).allInnerTexts()).map((t) => t.replace(/\s+/g, ' ').trim())
      w.notes.push('VERIFIED back control(s) of the sheet while a guide is open: ' + JSON.stringify(backs) + ' | See all help is on screen while reading: ' + (await sheet().getByText('See all help').count()))
      await w.snap()
      if (backs.length) {
        await w.click(backs[0], { within: sheet() })
        await sheet().getByText('See all help').first().waitFor({ state: 'visible', timeout: 60000 })
        await page.waitForTimeout(1000)
        await w.snap()
        w.notes.push('VERIFIED after the back control: the list is back, See all help on screen: ' + (await sheet().getByText('See all help').count()))
      }
      await w.press('Escape')
      await sheet().waitFor({ state: 'hidden', timeout: 15000 }).catch(() => {})
    })
  },
}
