/* The guest in a real browser: open, reload twice (a tab that holds a session), and count page errors (a hydration mismatch shows up as one). Secrets masked. */
const L = require('./ui_lib.cjs')
;(async () => {
  const st = L.state()
  const { browser, page, inflight, log } = await L.open('guest', { width: 1100, height: 900 })
  try {
    await page.goto(`${L.ORIGIN}/interview?id=${encodeURIComponent(st.guest2_id)}`, { waitUntil: 'domcontentloaded', timeout: 120000 })
    await L.sleep(3000)
    await page.getByLabel(/passcode/i).first().fill(st.guest2_pass)
    await page.getByRole('button', { name: 'Open', exact: true }).click()
    console.log('opened:', await L.settle(page, inflight, 90000))
    for (let i = 1; i <= 2; i++) {
      await page.reload({ waitUntil: 'domcontentloaded' })
      await L.sleep(3500)
      console.log(`reload ${i}:`, await L.settle(page, inflight, 60000), '| brief open without asking the passcode:', /Your scorecard/.test(await L.text(page)) && !/Type the Interview ID and the passcode/.test(await L.text(page)), '| page errors so far:', log.pageErrors.length)
    }
  } catch (e) { console.log('ERROR', String(e).slice(0, 400)) } finally {
    L.report('guest reload', log)
    await browser.close()
  }
})()
