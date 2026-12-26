/* Admin (HR) in a real browser: Recruitment > Interviews (participants, guest notes, Add guest, Access details, Remind) and the debrief sheet. Exploration run; secrets are masked in the output. */
const L = require('./ui_lib.cjs')

const mask = (s) => String(s).replace(/IV-[A-Z2-9]{8}/g, 'IV-********').replace(/\b[A-Z2-9]{4}-[A-Z2-9]{4}\b/g, '****-****').replace(/(token|session)=[^&\s]+/g, '$1=***')

;(async () => {
  const { browser, page, inflight, log } = await L.open('admin', { width: 1440, height: 900 })
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 90000 })
    await L.settle(page, inflight, 150000)
    await page.getByRole('tab', { name: 'Interviews', exact: true }).click()
    console.log('interviews tab:', await L.settle(page, inflight, 120000))
    await L.shot(page, 'adm-4-interviews', true)
    const lines = (await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean)
    const i = lines.findIndex((x) => /Smoke Echo/.test(x))
    console.log('--- text around Smoke Echo ---')
    console.log(mask(lines.slice(Math.max(i - 6, 0), Math.max(i - 6, 0) + 60).join('\n')))
    const buttons = await page.evaluate(() => Array.from(document.querySelectorAll('main button, main [role="menuitem"]')).map((el) => (el.getAttribute('aria-label') || el.innerText || '').trim().replace(/\s+/g, ' ').slice(0, 50)).filter(Boolean))
    console.log('buttons:', [...new Set(buttons)].slice(0, 50).join(' | '))
  } catch (e) {
    console.log('ERROR', mask(String(e)).slice(0, 500))
    await L.shot(page, 'adm-4-error', true).catch(() => {})
  } finally {
    L.report('admin interviews', log)
    await browser.close()
  }
})()
