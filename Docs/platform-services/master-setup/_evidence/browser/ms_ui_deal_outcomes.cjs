/* The CRM "New Opportunity" form follows the organisation's lost stage (Master Setup > Won and lost stages), in a real browser (23 Dec 2026).
 *   MS_WEB=http://localhost:3080 node ms_ui_deal_outcomes.cjs <who e.g. c_admin> "<the organisation's lost stage>"
 * The organisation must already have SAVED its stages (ms_deal_outcomes_check.py leaves it with today's words: save a pair first). Opens the Opportunities screen, "Add Opportunity", picks the
 * organisation's lost stage and reports whether the reason fields of a lost deal appear, then picks `Closed Lost` and reports the same. Creates nothing (the form is closed without saving).
 * Never prints a token or a URL query. */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')

const [who = 'c_admin', lostStage = 'Perception Analysis'] = process.argv.slice(2)
const OUT = path.join(__dirname, 'shots')

;(async () => {
  const { browser, page, log } = await open(who, 1440, 900)
  let step = 'start'
  let failed = false
  const say = (name, ok, detail) => { if (!ok) failed = true; console.log((ok ? 'PASS ' : 'FAIL ') + name + (detail ? '  ' + detail : '')) }
  try {
    step = 'open the opportunities screen'
    await page.goto(WEB + '/module/crm/sales/opportunities', { waitUntil: 'domcontentloaded', timeout: 420000 })
    if (!(await waitText(page, 'Add Opportunity', 150000))) throw new Error('the screen never showed "Add Opportunity"; screen: ' + (await text(page, 600)))
    await settle(page)
    await page.getByRole('button', { name: 'Add Opportunity' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByText('New Opportunity').first().waitFor({ timeout: 60000 })
    await page.waitForTimeout(1500)

    const choose = async (from, to) => {
      step = 'choose the stage ' + to
      // the stage box is the drop-down that currently shows the stage the form starts with
      await dialog.locator('button[role="combobox"]', { hasText: from }).first().click()
      await page.getByRole('option', { name: to, exact: true }).click()
      await page.waitForTimeout(800)
    }
    const start = (await dialog.locator('button[role="combobox"]').allInnerTexts()).map((t) => t.trim()).find((t) => /^(Prospecting|Qualification|Needs Analysis)$/.test(t))
    if (!start) throw new Error('could not find the stage box; boxes: ' + (await dialog.locator('button[role="combobox"]').allInnerTexts()).join(' | '))

    await choose(start, lostStage)
    const reasonFields = dialog.locator('[data-opportunity-reason-fields]')
    say('the organisation\'s lost stage (' + lostStage + ') asks for a reason', (await reasonFields.count()) > 0)
    await page.screenshot({ path: path.join(OUT, 'ui-deal-outcomes-' + who + '-own-lost-1440.png') })

    await choose(lostStage, 'Closed Lost')
    say('Closed Lost, which is an ordinary stage for this organisation, does not', (await reasonFields.count()) === 0)
    await page.screenshot({ path: path.join(OUT, 'ui-deal-outcomes-' + who + '-closed-lost-1440.png') })

    await choose('Closed Lost', start)
    say('an ordinary stage does not', (await reasonFields.count()) === 0)
    await page.keyboard.press('Escape')
  } catch (error) {
    failed = true
    console.log('FAIL at step "' + step + '": ' + String(error).slice(0, 400))
  }
  console.log('api: ' + log.api.filter((x) => /opportunit|pipeline/.test(x)).slice(0, 6).join(' ; '))
  console.log('errors: ' + (log.errors.length ? log.errors.slice(0, 5).join(' ; ') : 'none'))
  await browser.close()
  process.exit(failed ? 1 : 0)
})()
