/* Master Setup > Interview rules in a real browser (wave 4, S8a): change the edit window to 48 hours and the guest days to 5, choose "Always" once to read the warning, go back, Save. LOCAL clone only. */
const L = require('C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke/ui_lib.cjs')

;(async () => {
  const { browser, page, inflight, log } = await L.open('admin', { width: 1440, height: 1000 })
  try {
    await page.goto(L.ORIGIN + '/platform-services/master-setup', { waitUntil: 'domcontentloaded', timeout: 120000 })
    await L.settle(page, inflight, 150000)
    await page.getByRole('button', { name: /Interview rules/ }).first().click()
    await L.settle(page, inflight, 120000)
    await L.sleep(1200)

    // the warning of "Always"
    await page.locator('input[type="radio"][value="always"]').check()
    await L.sleep(500)
    console.log('warning on "Always":', (await L.text(page)).split('\n').map((x) => x.trim()).filter((x) => /copy each other|stop being independent|ratings stop/i.test(x)).join(' || ') || '(not found)')
    await L.shot(page, 'w4-ms-3-always-warning')
    await page.locator('input[type="radio"][value="after_own"]').check()

    await page.locator('input[name="edit_window_hours"]').fill('48')
    await page.locator('input[name="guest_access_days"]').fill('5')
    await L.sleep(1800)
    console.log('preview after the edit:', (await L.text(page)).split('\n').map((x) => x.trim()).filter((x) => /can be changed|outside guest can open this/i.test(x)).join(' || '))
    await L.shot(page, 'w4-ms-4-edited', true)

    const before = log.api.length
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    console.log('saved:', await L.settle(page, inflight, 90000))
    console.log('save calls:', log.api.slice(before).filter((x) => /POST|PUT/.test(x) && /master/.test(x)).map((x) => x.replace(/^.*\/api\//, '')).join(' | '))
    await L.sleep(1200)
    const txt = (await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean)
    console.log('after the save:', txt.filter((x) => /saved|Saved|Applies|Set up|set up|Not set up|Live/.test(x)).slice(0, 8).join(' || '))
    await L.shot(page, 'w4-ms-5-saved', true)
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 700))
    await L.shot(page, 'w4-ms-error3', true).catch(() => {})
  } finally {
    L.report('master setup save', log)
    await browser.close()
  }
})()
