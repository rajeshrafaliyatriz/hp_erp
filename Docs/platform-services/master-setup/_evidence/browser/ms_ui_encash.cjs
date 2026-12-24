/* Leave encashment THROUGH THE REAL SCREEN (Master Setup proof, 22 Dec 2026).
 *   MS_WEB=http://localhost:3080 node ms_ui_encash.cjs view    <who e.g. c_priya>
 *   MS_WEB=...                 node ms_ui_encash.cjs request <who> "<leave type>" <days> ["reason"]
 *   MS_WEB=...                 node ms_ui_encash.cjs decide  <who e.g. c_admin> <approve|reject> "<employee name>"
 * Opens /module/hrit-solutions/leave-management/leave-encashment as that person, does what a person does, prints what the screen says and the leave API calls it made, takes screenshots.
 * Never prints a token or a URL query. */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')

const [mode = 'view', who = 'c_priya', a = 'Casual Leave', b = '5', c = ''] = process.argv.slice(2)
const OUT = path.join(__dirname, 'shots')
const WIDTH = Number(process.env.MS_WIDTH || 1440)
const URL = '/module/hrit-solutions/leave-management/leave-encashment'
const lines = async (page, from = 0, to = 60) => (await text(page, 8000)).split(String.fromCharCode(10)).slice(from, to).join(' | ')

;(async () => {
  const { browser, page, log } = await open(who, WIDTH, WIDTH < 600 ? 844 : 900)
  let step = 'open the page'
  try {
    await page.goto(WEB + URL, { waitUntil: 'domcontentloaded', timeout: 180000 })
    if (!(await waitText(page, 'Leave encashment', 150000))) throw new Error('the page never showed its title; screen: ' + (await lines(page, 0, 25)))
    await settle(page)
    // the page shows a skeleton until the leave API has answered; wait for one of its real states
    await page.waitForFunction(() => /Cash in leave|Nothing to cash in yet|could not be loaded/.test(document.body.innerText), null, { timeout: 120000 }).catch(() => {})
    await page.waitForTimeout(1200)
    const body = await text(page, 8000)
    console.log(`[${who}] PAGE: ` + body.split(String.fromCharCode(10)).slice(0, 80).join(' | ').slice(body.indexOf('Leave encashment') > 0 ? 0 : 0, 1700))
    await page.screenshot({ path: path.join(OUT, `ui-encash-${mode}-${who}-1-open-${WIDTH}.png`) })

    if (mode === 'request') {
      step = 'choose the leave type'
      const typeBox = page.getByLabel('Leave type')
      if ((await typeBox.evaluate((e) => e.tagName)) === 'SELECT') {
        const value = await typeBox.evaluate((el, name) => Array.from(el.options).find((o) => o.text.startsWith(name))?.value, a)
        if (value === undefined) throw new Error('no leave type starting with ' + a)
        await typeBox.selectOption({ value })
      } else {
        await typeBox.click()
        await page.getByRole('option', { name: new RegExp('^' + a) }).first().click()
      }
      await page.waitForTimeout(400)
      step = 'type the days'
      await page.getByLabel('Days to cash in').fill(b)
      if (c) await page.getByLabel('Reason (optional)').fill(c)
      await page.waitForTimeout(600)
      const card = (await lines(page, 0, 80))
      console.log('CARD: ' + card.slice(card.indexOf('Cash in leave'), card.indexOf('Cash in leave') + 600))
      await page.screenshot({ path: path.join(OUT, `ui-encash-request-${who}-2-filled-${WIDTH}.png`) })
      step = 'send'
      await page.getByRole('button', { name: 'Send request' }).click()
      await page.waitForTimeout(3500)
      await settle(page)
      const after = await lines(page, 0, 90)
      console.log('AFTER SEND: ' + after.slice(after.indexOf('Cash in leave'), after.indexOf('Cash in leave') + 1100))
      await page.screenshot({ path: path.join(OUT, `ui-encash-request-${who}-3-sent-${WIDTH}.png`) })
    }

    if (mode === 'decide') {
      step = `${a} for ${b}`
      const verb = a === 'reject' ? 'Reject' : 'Approve'
      const button = page.getByRole('button', { name: new RegExp('^' + verb + ' .* for ' + b) }).first()
      await button.waitFor({ state: 'visible', timeout: 60000 })
      await page.screenshot({ path: path.join(OUT, `ui-encash-decide-${who}-2-waiting-${WIDTH}.png`) })
      await button.click()
      await page.waitForTimeout(4000)
      await settle(page)
      const after = await lines(page, 0, 90)
      console.log('AFTER DECISION: ' + after.slice(0, 1500))
      await page.screenshot({ path: path.join(OUT, `ui-encash-decide-${who}-3-done-${WIDTH}.png`) })
    }
  } catch (e) {
    console.log(`ERROR at "${step}": ` + String(e).slice(0, 500))
    try { await page.screenshot({ path: path.join(OUT, `ui-encash-${mode}-${who}-error-${WIDTH}.png`) }) } catch (e2) { /* ignore */ }
    console.log('SCREEN: ' + (await lines(page, 0, 40)).slice(0, 1500))
  }
  console.log('api:', log.api.filter((x) => x.includes('/api/leave/encash')).join(' ; '))
  console.log('errors:', log.errors.slice(0, 5).join(' ; ') || 'none')
  await browser.close()
})()
