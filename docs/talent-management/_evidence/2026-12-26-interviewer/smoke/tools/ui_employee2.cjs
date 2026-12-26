/* Employee in a real browser: open ONE brief (Smoke Echo: no test at all, interview ended this morning) and list what can be pressed. Exploration run. */
const L = require('./ui_lib.cjs')

;(async () => {
  const { browser, page, inflight, log } = await L.open('employee')
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/my-interviews', { waitUntil: 'domcontentloaded', timeout: 90000 })
    console.log('list:', await L.settle(page, inflight, 120000))
    await page.getByText('Smoke Echo', { exact: false }).first().click()
    console.log('brief:', await L.settle(page, inflight, 120000))
    console.log('url:', new URL(page.url()).pathname + new URL(page.url()).search.replace(/token=[^&]*/, 'token=***'))
    await L.shot(page, 'emp-2-brief-echo', true)
    const t = await L.text(page)
    const lines = t.split('\n').map((x) => x.trim()).filter(Boolean)
    const from = lines.findIndex((x) => x === 'My Interviews')
    console.log('--- brief text (after the breadcrumb) ---')
    console.log(lines.slice(from > -1 ? from : 0, (from > -1 ? from : 0) + 110).join('\n'))
    const controls = await page.evaluate(() => Array.from(document.querySelectorAll('main button, main input, main textarea, main select, main [role="radio"], main [role="tab"], main a')).map((el) => `${el.tagName.toLowerCase()}${el.getAttribute('role') ? '[' + el.getAttribute('role') + ']' : ''}:${(el.getAttribute('aria-label') || el.innerText || el.getAttribute('placeholder') || el.getAttribute('name') || '').trim().slice(0, 50)}`).filter((x) => !x.endsWith(':')).slice(0, 60))
    console.log('--- controls ---\n' + controls.join('\n'))
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 400))
    await L.shot(page, 'emp-2-error').catch(() => {})
  } finally {
    L.report('employee brief', log)
    await browser.close()
  }
})()
