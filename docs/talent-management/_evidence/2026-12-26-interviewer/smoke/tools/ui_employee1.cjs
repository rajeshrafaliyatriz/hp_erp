/* Employee (user 63) in a real browser: Talent > My Interviews, the list, one brief. Exploration run: prints what is on screen. */
const L = require('./ui_lib.cjs')

;(async () => {
  const { browser, page, inflight, log } = await L.open('employee')
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/my-interviews', { waitUntil: 'domcontentloaded', timeout: 90000 })
    const s = await L.settle(page, inflight, 120000)
    console.log('list settled:', s)
    console.log('url now:', new URL(page.url()).pathname)
    await L.shot(page, 'emp-1-list')
    const t = await L.text(page)
    console.log('--- text of the page (first 60 lines) ---')
    console.log(t.split('\n').map((x) => x.trim()).filter(Boolean).slice(0, 60).join('\n'))
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 300))
    await L.shot(page, 'emp-1-error').catch(() => {})
  } finally {
    L.report('employee list', log)
    await browser.close()
  }
})()
