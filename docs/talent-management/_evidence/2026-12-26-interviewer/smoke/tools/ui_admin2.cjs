/* Admin (HR) in a real browser: Candidate assessments > Exam templates (the plan card of a role: Test 1, Test 2), a test's details and its paper. Exploration run. */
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
    await page.getByRole('tab', { name: 'Candidate assessments' }).click()
    await L.settle(page, inflight, 120000)
    await page.getByText('Exam templates', { exact: false }).first().click()
    console.log('templates view:', await L.settle(page, inflight, 120000))
    await L.shot(page, 'adm-2-templates', true)
    console.log('--- text (from the pills) ---')
    await dump(page, 'Results', 80)
    const controls = await page.evaluate(() => Array.from(document.querySelectorAll('main button, main [role="menuitem"]')).map((el) => (el.getAttribute('aria-label') || el.innerText || '').trim().replace(/\s+/g, ' ').slice(0, 60)).filter(Boolean).slice(0, 60))
    console.log('--- buttons ---\n' + [...new Set(controls)].join(' | '))
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 500))
    await L.shot(page, 'adm-2-error', true).catch(() => {})
  } finally {
    L.report('admin templates', log)
    await browser.close()
  }
})()
