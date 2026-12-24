/* An employee applies for leave THROUGH THE REAL SCREEN (Leave Requests > Apply Leave), the way a person does (Master Setup proof, 21 Dec 2026).
 *
 *   MS_WEB=http://localhost:3080 node ms_ui_apply.cjs <who e.g. a_priya> "<leave type>" <from YYYY-MM-DD> <to YYYY-MM-DD> ["reason"]
 *
 * Opens /module/hrit-solutions/leave-management/leave-requests?apply=1, chooses the leave type, picks both days on the calendar (by clicking, never by typing into the page's state),
 * writes a reason, presses Submit Request, and prints what the screen says and the leave API calls it made. Never prints a token or a URL query.
 */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')

const [who = 'a_priya', type = 'Casual Leave', from = '2027-02-02', to = '2027-02-04', reason = 'Family function'] = process.argv.slice(2)
const OUT = path.join(__dirname, 'shots')
const WIDTH = Number(process.env.MS_WIDTH || 1440)
const TAG = `${who}-${from}`

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']

/** Open a DatePicker trigger and click the day: go to the month with the page's own "next month" button, then press the day. */
async function pickDate(page, trigger, iso) {
  const [y, m, d] = iso.split('-').map(Number)
  await trigger.click()
  const pop = page.locator('[data-radix-popper-content-wrapper], [role="dialog"]').last()
  await page.waitForTimeout(500)
  for (let i = 0; i < 40; i++) {
    const caption = (await pop.innerText()).replace(/\n+/g, ' ')
    const shown = MONTHS.findIndex((name) => caption.includes(name + ' ' + y)) === m - 1
    // the dropdown layout has a month and a year <select>; the plain layout prints "February 2027"
    const monthSelect = pop.locator('select').first()
    if (await monthSelect.count()) {
      const selects = pop.locator('select')
      for (let s = 0; s < (await selects.count()); s++) {
        const options = await selects.nth(s).locator('option').allInnerTexts()
        if (options.includes(MONTHS[m - 1])) await selects.nth(s).selectOption({ label: MONTHS[m - 1] })
        else if (options.includes(String(y))) await selects.nth(s).selectOption({ label: String(y) })
      }
      break
    }
    if (shown) break
    await pop.getByRole('button', { name: /next month/i }).click()
    await page.waitForTimeout(150)
  }
  const dayButton = pop.locator(`[data-day="${iso}"] button, button[data-day="${iso}"]`).first()
  if (await dayButton.count()) await dayButton.click()
  else await pop.getByRole('button', { name: new RegExp(`${MONTHS[m - 1]} ${d}\\w*, ${y}`) }).first().click()
  await page.waitForTimeout(300)
}

;(async () => {
  const { browser, page, log } = await open(who, WIDTH, WIDTH < 600 ? 844 : 900)
  let step = 'start'
  try {
    step = 'open the page'
    await page.goto(WEB + '/module/hrit-solutions/leave-management/leave-requests?apply=1', { waitUntil: 'domcontentloaded', timeout: 180000 })
    if (!(await waitText(page, 'Apply Leave', 150000))) throw new Error('the Leave Requests page never loaded')
    await settle(page)
    if (!(await page.locator('#fromDate').isVisible().catch(() => false))) {
      await page.getByRole('button', { name: 'Apply Leave' }).first().click() // the page opens the drawer from ?apply=1 only on first load
    }
    await page.locator('#fromDate').waitFor({ state: 'visible', timeout: 90000 })

    step = 'choose the leave type'
    await page.locator('[role="dialog"]').getByRole('combobox', { name: 'Leave Type' }).or(page.locator('[role="dialog"]').getByRole('button', { name: /Leave Type|Select leave type/ })).first().click()
    await page.getByRole('option', { name: new RegExp('^' + type) }).first().click()
    await page.waitForTimeout(300)

    step = 'pick the first day'
    await pickDate(page, page.locator('#fromDate'), from)
    step = 'pick the last day'
    await pickDate(page, page.locator('#toDate'), to)

    step = 'write the reason'
    await page.locator('#reason').fill(reason)
    await page.waitForTimeout(500)
    await page.screenshot({ path: path.join(OUT, `ui-apply-${TAG}-filled-${WIDTH}.png`) })
    console.log('FORM: ' + (await text(page, 3000)).split('\n').filter((l) => /Duration|days?\b|balance|Start Date|End Date/i.test(l)).slice(0, 8).join(' | '))

    step = 'submit'
    await page.getByRole('button', { name: 'Submit Request' }).click()
    await page.waitForTimeout(4000)
    await settle(page)
    await page.screenshot({ path: path.join(OUT, `ui-apply-${TAG}-sent-${WIDTH}.png`) })
    const after = (await text(page, 5000)).split('\n')
    console.log('AFTER SUBMIT: ' + after.filter((l) => /applied|success|error|refus|cannot|must|pending|Pending|days|Requests/i.test(l)).slice(0, 12).join(' | '))
  } catch (e) {
    console.log(`ERROR at "${step}": ` + String(e).slice(0, 500))
    try { await page.screenshot({ path: path.join(OUT, `ui-apply-${TAG}-error-${WIDTH}.png`) }) } catch (e2) { /* ignore */ }
    console.log('SCREEN: ' + (await text(page, 2000)).split('\n').slice(0, 30).join(' | ').slice(0, 1500))
  }
  console.log('api:', log.api.filter((x) => x.includes('/api/leave')).join(' ; '))
  console.log('errors:', log.errors.slice(0, 6).join(' ; ') || 'none')
  await browser.close()
})()
