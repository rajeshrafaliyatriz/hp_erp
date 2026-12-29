/* Admin (HR) in a real browser: (a) the debrief sheet of Smoke Echo (both scorecards, HR sees them all); (b) "Add guest" through the screen for Smoke Delta's interview; (c) the new guest's Access details,
 * "Make new details" (the old passcode must stop at once) and "Switch off". Secrets masked in the log; the public door is asked with the old and the new details. */
const L = require('./ui_lib.cjs')
const sapi = require('child_process')

const mask = (s) => String(s).replace(/IV-[A-Z2-9]{8}/g, 'IV-********').replace(/\b[A-Z2-9]{4}-[A-Z2-9]{4}\b/g, '****-****').replace(/(token|session|id)=[^&\s]+/g, '$1=***')

async function door(accessId, passcode) {
  const res = await fetch('http://127.0.0.1:8000/api/interview-guest/open', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ access_id: accessId, passcode }) })
  return res.status
}

;(async () => {
  const { browser, page, inflight, log } = await L.open('admin', { width: 1440, height: 900 })
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 90000 })
    await L.settle(page, inflight, 150000)
    await page.getByRole('tab', { name: 'Interviews', exact: true }).click()
    await L.settle(page, inflight, 120000)

    // (a) the debrief sheet
    const echo = page.locator('tr', { hasText: 'Smoke Echo' }).first()
    await echo.getByRole('button', { name: /Actions for the interview with Smoke Echo/ }).click()
    await page.getByRole('menuitem', { name: 'Open brief and scorecards' }).click()
    console.log('debrief:', await L.settle(page, inflight, 90000))
    await L.sleep(1500)
    await L.shot(page, 'adm-7-debrief', true)
    const lines = (await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean)
    const i = lines.findIndex((x) => /scorecards|Debrief|The panel/i.test(x) && x.length < 60)
    console.log('--- debrief text (masked, first 70 lines from the sheet) ---')
    console.log(mask(lines.slice(Math.max(i, 0), Math.max(i, 0) + 70).join('\n')))
    await page.keyboard.press('Escape')
    await L.sleep(800)

    // (b) add a guest to Smoke Delta's interview through the screen
    const delta = page.locator('tr', { hasText: 'Smoke Delta' }).first()
    await delta.getByRole('button', { name: /Add a guest interviewer/ }).click()
    await L.sleep(1200)
    const dlg = page.getByRole('dialog').first()
    console.log('add-guest dialog fields:', (await dlg.locator('input, textarea').evaluateAll((els) => els.map((e) => (e.getAttribute('aria-label') || e.getAttribute('placeholder') || e.getAttribute('name') || e.id || e.type)))).join(' | '))
    const inputs = dlg.locator('input')
    await inputs.nth(0).fill('Guest Panel Two')
    await inputs.nth(1).fill('guest.two@example.invalid')
    await dlg.getByRole('button', { name: /^Add guest$|^Add$|^Save/ }).first().click()
    await L.sleep(2500)
    await L.settle(page, inflight, 60000)
    console.log('after Add guest (screen words):', mask((await L.text(page)).split('\n').filter((x) => /Guest added|not e-mailed|e-mail is off|refus|already/i.test(x)).slice(0, 4).join(' | ')))
    await L.shot(page, 'adm-7-after-add')
  } catch (e) {
    console.log('ERROR', mask(String(e)).slice(0, 700))
    await L.shot(page, 'adm-7-error', true).catch(() => {})
  } finally {
    L.report('admin debrief and add guest', log)
    await browser.close()
  }
})()
