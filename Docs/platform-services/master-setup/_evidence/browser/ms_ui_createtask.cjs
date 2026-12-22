/* Task screens after Master Setup > Task priorities and deadlines (22 Dec 2026), THROUGH THE REAL SCREENS.
 *   MS_WEB=http://localhost:3080 node ms_ui_createtask.cjs <who e.g. c_admin>
 * 1. Task Management dashboard > Assign Task: prints the priority choices the form offers (Urgent first?), picks Urgent and prints the due date the form shows and the line under it, then
 *    picks Low (no clock) and prints what happens to a date the feature filled in, then types a date of its own, picks Urgent again and shows the typed date is kept.
 * 2. Priority Management: prints the sentence about the hours and the four system rows.
 * Never prints a token or a URL query. */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')

const who = process.argv[2] || 'c_admin'
const WIDTH = Number(process.env.MS_WIDTH || 1440)
const NL = String.fromCharCode(10)
const OUT = path.join(__dirname, 'shots')
const shot = (page, name) => page.screenshot({ path: path.join(OUT, `ui-createtask-${who}-${name}-${WIDTH}.png`) })
const lines = async (page, from = 0, to = 60) => (await text(page, 12000)).split(NL).slice(from, to).join(' | ')

async function dueState(page) {
  return page.evaluate(() => {
    const dialog = document.querySelector('[role="dialog"]')
    if (!dialog) return { error: 'no dialog' }
    const label = Array.from(dialog.querySelectorAll('label, span, p, div')).find((el) => /^Due date/i.test((el.textContent || '').trim()) && el.children.length <= 1)
    const field = label ? label.closest('div') : null
    const inputs = Array.from((field || dialog).querySelectorAll('input')).map((i) => ({ type: i.type, value: i.value, name: i.name || i.getAttribute('aria-label') || '' }))
    const note = Array.from(dialog.querySelectorAll('[aria-live]')).map((n) => (n.textContent || '').trim()).filter(Boolean)
    return { inputs: inputs.slice(0, 6), note }
  })
}

;(async () => {
  const { browser, page, log } = await open(who, WIDTH, WIDTH < 600 ? 844 : 900)
  let step = 'start'
  try {
    step = 'open the dashboard'
    await page.goto(WEB + '/module/task-management/task-management-dashboard', { waitUntil: 'domcontentloaded', timeout: 180000 })
    if (!(await waitText(page, 'Assign Task', 150000))) throw new Error('no Assign Task button; screen: ' + (await lines(page, 0, 30)))
    await settle(page)
    await shot(page, '1-dashboard')

    step = 'open the form'
    await page.getByRole('button', { name: /Assign Task/ }).first().click()
    const dialog = page.locator('[role="dialog"]').first()
    await dialog.waitFor({ timeout: 60000 })
    await page.waitForTimeout(3500)
    await settle(page)
    const choices = await dialog.locator('button[aria-pressed]').allInnerTexts()
    console.log('PRIORITY CHOICES: ' + JSON.stringify(choices))
    await shot(page, '2-form')

    step = 'pick Urgent'
    await dialog.locator('button[aria-pressed]', { hasText: 'Urgent' }).first().click()
    await page.waitForTimeout(3500)
    console.log('AFTER URGENT: ' + JSON.stringify(await dueState(page)))
    await shot(page, '3-urgent')

    step = 'pick Low'
    await dialog.locator('button[aria-pressed]', { hasText: 'Low' }).first().click()
    await page.waitForTimeout(3500)
    console.log('AFTER LOW (no clock): ' + JSON.stringify(await dueState(page)))
    await shot(page, '4-low')

    step = 'pick High, type my own date, pick Urgent again'
    await dialog.locator('button[aria-pressed]', { hasText: 'High' }).first().click()
    await page.waitForTimeout(3000)
    console.log('AFTER HIGH: ' + JSON.stringify(await dueState(page)))
    const dateBox = dialog.locator('input[type="date"]').first()
    if (await dateBox.count()) {
      await dateBox.fill('2027-03-15')
      await page.waitForTimeout(500)
      await dialog.locator('button[aria-pressed]', { hasText: 'Urgent' }).first().click()
      await page.waitForTimeout(3000)
      console.log('AFTER TYPED DATE + URGENT: ' + JSON.stringify(await dueState(page)))
      await shot(page, '5-typed-kept')
    } else {
      console.log('NOTE: no input[type=date] found in the dialog')
    }
    await page.keyboard.press('Escape')

    step = 'priority management'
    await page.goto(WEB + '/module/task-management/task-priority', { waitUntil: 'domcontentloaded', timeout: 180000 })
    if (!(await waitText(page, 'Priority', 120000))) throw new Error('no priority screen')
    await settle(page)
    await page.waitForTimeout(1500)
    console.log('PRIORITY SCREEN: ' + (await lines(page, 0, 80)).slice(250, 1800))
    await shot(page, '6-priority-management')
  } catch (e) {
    console.log(`ERROR at "${step}": ` + String(e).slice(0, 600))
    try { await shot(page, 'error') } catch (e2) { /* ignore */ }
    console.log('SCREEN: ' + (await lines(page, 0, 40)).slice(0, 1800))
  }
  console.log('api:', log.api.filter((x) => x.includes('sla-default') || x.includes('priorities')).join(' ; '))
  console.log('errors:', log.errors.slice(0, 6).join(' ; ') || 'none')
  await browser.close()
})()
