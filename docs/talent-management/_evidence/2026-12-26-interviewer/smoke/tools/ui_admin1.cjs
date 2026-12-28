/* Admin (HR) in a real browser: Recruitment > Candidate assessments (the plan of tests, the results by test, who needs a decision). Exploration run: prints what is on screen. */
const L = require('./ui_lib.cjs')

;(async () => {
  const { browser, page, inflight, log } = await L.open('admin', { width: 1440, height: 900 })
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 90000 })
    console.log('recruitment:', await L.settle(page, inflight, 150000))
    const tabs = await page.getByRole('tab').allInnerTexts().catch(() => [])
    console.log('tabs:', tabs.map((x) => x.trim()).join(' | '))
    await page.getByRole('tab', { name: 'Candidate assessments' }).click()
    console.log('assessments tab:', await L.settle(page, inflight, 120000))
    await L.shot(page, 'adm-1-assessments', true)
    const t = await L.text(page)
    const lines = t.split('\n').map((x) => x.trim()).filter(Boolean)
    const i = lines.findIndex((x) => /Candidate assessments/.test(x) && x.length < 40)
    console.log('--- text of the tab (first 130 lines after the tab bar) ---')
    console.log(lines.slice(Math.max(i, 0), Math.max(i, 0) + 130).join('\n'))
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 500))
    await L.shot(page, 'adm-1-error', true).catch(() => {})
  } finally {
    L.report('admin assessments', log)
    await browser.close()
  }
})()
