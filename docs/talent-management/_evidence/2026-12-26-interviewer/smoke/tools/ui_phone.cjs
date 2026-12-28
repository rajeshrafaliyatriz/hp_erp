/* Phone width (390 x 844): the guest page (form, brief) and the employee's My Interviews. Looks for a sideways scroll and for controls that are too small to press. */
const L = require('./ui_lib.cjs')

const overflow = (page) => page.evaluate(() => ({ scrollWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth, wide: Array.from(document.querySelectorAll('body *')).filter((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.right > window.innerWidth + 1 }).slice(0, 4).map((el) => el.tagName.toLowerCase() + '.' + String(el.className).slice(0, 40)) }))
const smallTargets = (page) => page.evaluate(() => Array.from(document.querySelectorAll('button, a[href], input, select, textarea')).filter((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 && (r.height < 32 || r.width < 32) && getComputedStyle(el).visibility !== 'hidden' }).slice(0, 8).map((el) => `${el.tagName.toLowerCase()}:${(el.getAttribute('aria-label') || el.innerText || el.type || '').trim().slice(0, 24)} ${Math.round(el.getBoundingClientRect().width)}x${Math.round(el.getBoundingClientRect().height)}`))

;(async () => {
  const st = L.state()
  {
    const { browser, page, inflight, log } = await L.open('guest', { width: 390, height: 844 })
    try {
      await page.goto(`${L.ORIGIN}/interview?id=${encodeURIComponent(st.guest2_id)}`, { waitUntil: 'domcontentloaded', timeout: 120000 })
      await L.sleep(3000)
      console.log('guest form overflow:', JSON.stringify(await overflow(page)))
      await L.shot(page, 'phone-guest-form')
      await page.getByLabel(/passcode/i).first().fill(st.guest2_pass)
      await page.getByRole('button', { name: 'Open', exact: true }).click()
      await L.settle(page, inflight, 90000)
      await L.sleep(1200)
      console.log('guest brief overflow:', JSON.stringify(await overflow(page)))
      console.log('guest brief small controls:', JSON.stringify(await smallTargets(page)))
      await L.shot(page, 'phone-guest-brief')
    } finally { L.report('phone guest', log); await browser.close() }
  }
  {
    const { browser, page, inflight, log } = await L.open('employee', { width: 390, height: 844 })
    try {
      await page.goto(L.ORIGIN + '/module/talent-management/my-interviews', { waitUntil: 'domcontentloaded', timeout: 120000 })
      await L.settle(page, inflight, 120000)
      await L.sleep(1000)
      console.log('employee list overflow:', JSON.stringify(await overflow(page)))
      console.log('employee list small controls:', JSON.stringify(await smallTargets(page)))
      await L.shot(page, 'phone-employee-list')
    } finally { L.report('phone employee', log); await browser.close() }
  }
})()
