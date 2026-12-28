/* HR (admin) in a real browser, wave 4: a candidate's report (time taken, hints) and the resume buttons that ask for the signed link first. LOCAL clone only. */
const L = require('C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke/ui_lib.cjs')

;(async () => {
  const { browser, context, page, inflight, log } = await L.open('admin', { width: 1440, height: 950 })
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 90000 })
    await L.settle(page, inflight, 150000)
    await page.getByRole('tab', { name: 'Candidates', exact: true }).click()
    await L.settle(page, inflight, 120000)
    await page.getByPlaceholder('Search candidates...').fill('Smoke Foxtrot')
    await L.sleep(1500)
    await L.settle(page, inflight, 60000)
    await page.getByRole('tab', { name: 'Table' }).click().catch(async () => { await page.getByText('Table', { exact: true }).first().click() })
    await L.sleep(1200)
    await L.settle(page, inflight, 60000)

    const row = page.locator('tr', { hasText: 'Smoke Foxtrot' }).first()
    await row.getByRole('button').last().click()
    await L.sleep(800)
    console.log('row menu:', (await page.getByRole('menuitem').allInnerTexts()).map((x) => x.trim()).join(' | '))

    // ---- the resume from the row menu: a new tab, after asking the server for a signed link
    const callsBefore = log.api.length
    const popupPromise = context.waitForEvent('page', { timeout: 20000 }).catch(() => null)
    await page.getByRole('menuitem', { name: 'Open resume' }).click()
    const popup = await popupPromise
    await L.sleep(2500)
    const asked = log.api.slice(callsBefore).filter((x) => /resume-link/.test(x))
    console.log('resume-link calls after the press:', asked.map((x) => x.replace(/^.*\/api\//, '')).join(' | ') || 'none')
    console.log('the new tab went to:', popup ? popup.url().split('?')[0].replace(/resume_[^/]+$/, 'resume_<name>') : '(no tab)')
    if (popup) await popup.close().catch(() => {})

    // ---- the report
    await row.getByRole('button').last().click()
    await L.sleep(800)
    await page.getByRole('menuitem', { name: 'Report' }).click()
    console.log('report:', await L.settle(page, inflight, 120000))
    await L.sleep(1500)
    await L.shot(page, 'w4-hr-6-report', true)
    const lines = (await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean)
    const i = lines.findIndex((x) => /Smoke Foxtrot/.test(x))
    console.log('=== REPORT (drawer) ===\n' + lines.slice(Math.max(i - 1, 0), Math.max(i - 1, 0) + 70).join('\n'))

    // ---- the buttons of the drawer
    const callsBefore2 = log.api.length
    const popup2Promise = context.waitForEvent('page', { timeout: 20000 }).catch(() => null)
    const view = page.getByRole('button', { name: 'View Resume' })
    console.log('View Resume buttons:', await view.count())
    if (await view.count()) {
      await view.first().click()
      const popup2 = await popup2Promise
      await L.sleep(2500)
      console.log('drawer "View Resume": resume-link calls:', log.api.slice(callsBefore2).filter((x) => /resume-link/.test(x)).map((x) => x.replace(/^.*\/api\//, '')).join(' | ') || 'none', '; tab:', popup2 ? 'opened' : 'none')
      if (popup2) await popup2.close().catch(() => {})
    }
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 700))
    await L.shot(page, 'w4-hr-error3', true).catch(() => {})
  } finally {
    L.report('hr report', log)
    await browser.close()
  }
})()
