/* HR (admin) in a real browser, wave 4: Give more time on a running test: first with NO reason (must not go through), then with one. LOCAL clone only. */
const L = require('C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke/ui_lib.cjs')

;(async () => {
  const { browser, page, inflight, log } = await L.open('admin', { width: 1500, height: 950 })
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 90000 })
    await L.settle(page, inflight, 150000)
    await page.getByRole('tab', { name: 'Candidate assessments' }).click()
    await L.settle(page, inflight, 120000)

    const more = page.getByRole('button', { name: /Give more time/ })
    console.log('Give more time buttons on the Results rows:', await more.count(), '(only the running, timed test has one)')
    await more.first().click()
    await L.sleep(1200)
    const dialog = page.getByRole('dialog')
    const send = dialog.getByRole('button', { name: 'Give more time' })

    // 1) no reason: the server must not be asked
    const before = log.api.length
    await send.click()
    await L.sleep(900)
    console.log('no-reason press, the dialog says:', (await dialog.innerText()).split('\n').filter((x) => /reason|required/i.test(x)).join(' | '))
    console.log('calls made by that press:', log.api.slice(before).filter((x) => /extend/.test(x)).length)

    // 2) minutes and a reason
    await dialog.locator('input[type="number"]').fill('10')
    await dialog.locator('textarea').fill('Power cut at the centre')
    await L.sleep(300)
    await send.click()
    console.log('after the real press:', await L.settle(page, inflight, 60000))
    console.log('extend calls:', log.api.filter((x) => /extend/.test(x)).join(' | '))
    const notes = (await L.text(page)).split('\n').map((x) => x.trim()).filter((x) => /more minutes|now ends|ends at/i.test(x))
    console.log('note on the screen:', notes.join(' || '))
    await L.shot(page, 'w4-hr-3-after-give-more-time', true)
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 600))
    await L.shot(page, 'w4-hr-error', true).catch(() => {})
  } finally {
    L.report('hr give more time', log)
    await browser.close()
  }
})()
