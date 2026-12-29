/* Admin (HR) in a real browser: the Candidates tab, one candidate's Report (the drawer: tests, verdict, print). Exploration run. */
const L = require('./ui_lib.cjs')

const dump = async (page, from, n) => {
  const lines = (await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean)
  const i = from ? lines.findIndex((x) => x === from) : 0
  console.log(lines.slice(Math.max(i, 0), Math.max(i, 0) + n).join('\n'))
}

;(async () => {
  const { browser, page, inflight, log } = await L.open('admin', { width: 1440, height: 900 })
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 90000 })
    await L.settle(page, inflight, 150000)
    await page.getByRole('tab', { name: 'Candidates', exact: true }).click()
    console.log('candidates tab:', await L.settle(page, inflight, 120000))
    // find Smoke Alpha
    const search = page.getByPlaceholder('Search candidates...')
    await search.fill('Smoke Alpha')
    await L.sleep(1500)
    await L.settle(page, inflight, 60000)
    await L.shot(page, 'adm-3-candidates-search')
    await page.getByRole('tab', { name: 'Table' }).click().catch(async () => { await page.getByText('Table', { exact: true }).first().click() })
    await L.sleep(1200)
    await L.settle(page, inflight, 60000)
    const txt = await L.text(page)
    console.log('Smoke Alpha visible:', /Smoke Alpha/.test(txt))
    // the row menu (three dots) of the row that holds Smoke Alpha
    const row = page.locator('tr', { hasText: 'Smoke Alpha' }).first()
    const menuBtn = row.getByRole('button').last()
    await menuBtn.click()
    await L.sleep(800)
    const items = await page.getByRole('menuitem').allInnerTexts()
    console.log('row menu items:', items.map((x) => x.trim()).join(' | '))
    await page.getByRole('menuitem', { name: 'Report' }).click()
    console.log('report:', await L.settle(page, inflight, 120000))
    await L.sleep(1500)
    await L.shot(page, 'adm-3-report', true)
    console.log('--- text of the report (drawer) ---')
    const lines = (await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean)
    const i = lines.findIndex((x) => /Smoke Alpha/.test(x))
    console.log(lines.slice(Math.max(i - 2, 0), Math.max(i - 2, 0) + 120).join('\n'))
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 500))
    await L.shot(page, 'adm-3-error', true).catch(() => {})
  } finally {
    L.report('admin report', log)
    await browser.close()
  }
})()
