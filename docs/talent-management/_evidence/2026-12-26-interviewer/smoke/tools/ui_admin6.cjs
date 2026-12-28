/* Admin (HR) in a real browser: "Remind" a guest whose scorecard is still to come (the mail gate is CLOSED, so nothing can be sent: the screen must say so in plain words). Secrets masked. */
const L = require('./ui_lib.cjs')

const mask = (s) => String(s).replace(/IV-[A-Z2-9]{8}/g, 'IV-********').replace(/\b[A-Z2-9]{4}-[A-Z2-9]{4}\b/g, '****-****').replace(/(token|session|id)=[^&\s]+/g, '$1=***')

;(async () => {
  const { browser, page, inflight, log } = await L.open('admin', { width: 1440, height: 900 })
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 90000 })
    await L.settle(page, inflight, 150000)
    await page.getByRole('tab', { name: 'Interviews', exact: true }).click()
    await L.settle(page, inflight, 120000)
    const row = page.locator('tr', { hasText: 'Smoke Echo' }).first()
    await row.getByRole('button', { name: /Remind Guest Browser/ }).click()
    await L.sleep(2500)
    await L.settle(page, inflight, 60000)
    const lines = (await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean)
    console.log('messages on the screen after Remind:', mask(lines.filter((x) => /remind|e-mail|email|sent|copy|switched on|too soon|hours/i.test(x)).slice(0, 8).join(' | ')))
    await L.shot(page, 'adm-6-remind')
    console.log('remind calls:', log.api.filter((x) => /remind/.test(x)).join(' | '))
  } catch (e) {
    console.log('ERROR', mask(String(e)).slice(0, 600))
    await L.shot(page, 'adm-6-error', true).catch(() => {})
  } finally {
    L.report('admin remind', log)
    await browser.close()
  }
})()
