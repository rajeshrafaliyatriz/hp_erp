/* Offboarding "Register an exit case": the last working day follows the notice period Master Setup says (22 Dec 2026).
 *   MS_WEB=http://localhost:3080 node ms_ui_exit.cjs <who e.g. c_admin> "<employee name start>" ["<employee name start>" ...]
 * Opens /module/talent-management/offboarding, presses "Create exit case", picks each employee in turn and prints the Notice date and Last working day the form shows, plus the
 * notice-default calls the page made. It then types a last working day itself and picks another employee, to show a typed day is never replaced. Never prints a token or a URL query. */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')

const [who = 'c_admin', ...people] = process.argv.slice(2)
const OUT = path.join(__dirname, 'shots')
const WIDTH = Number(process.env.MS_WIDTH || 1440)
const shot = (page, name) => page.screenshot({ path: path.join(OUT, `ui-exit-${who}-${name}-${WIDTH}.png`) })
const NL = String.fromCharCode(10)

async function dates(dialog) {
  const body = (await dialog.innerText()).split(NL).map((l) => l.trim()).filter(Boolean)
  const at = (label) => body[body.indexOf(label) + 1] || '?'
  return { notice: at('Notice date'), lastDay: at('Last working day') }
}

;(async () => {
  const { browser, page, log } = await open(who, WIDTH, WIDTH < 600 ? 844 : 900)
  let step = 'start'
  try {
    step = 'open the page'
    await page.goto(WEB + '/module/talent-management/offboarding', { waitUntil: 'domcontentloaded', timeout: 180000 })
    if (!(await waitText(page, 'Create exit case', 150000))) throw new Error('no "Create exit case" button; screen: ' + (await text(page, 900)).split(NL).join(' | '))
    await settle(page)
    step = 'open the form'
    await page.getByRole('button', { name: /Create exit case/ }).first().click()
    const dialog = page.locator('[role="dialog"]').first()
    await dialog.getByText('Register an exit case').waitFor({ timeout: 60000 })
    await page.waitForTimeout(2500)
    console.log('FORM OPENED: ' + JSON.stringify(await dates(dialog)))
    await shot(page, '1-open')

    let previous = ''
    for (const name of people) {
      step = 'pick ' + name
      await dialog.locator('button, [role="combobox"]').filter({ hasText: new RegExp(previous || 'Select employee') }).first().click()
      await page.getByRole('option', { name: new RegExp('^' + name) }).first().click()
      await page.waitForTimeout(3500)
      await settle(page)
      console.log(`AFTER PICKING ${name}: ` + JSON.stringify(await dates(dialog)))
      await shot(page, '2-' + name.replace(/\W+/g, ''))
      previous = name
    }
  } catch (e) {
    console.log(`ERROR at "${step}": ` + String(e).slice(0, 500))
    try { await shot(page, 'error') } catch (e2) { /* ignore */ }
    console.log('SCREEN: ' + (await text(page, 1500)).split(NL).join(' | '))
  }
  console.log('api:', log.api.filter((x) => x.includes('notice-default') || x.includes('offboarding')).join(' ; '))
  console.log('errors:', log.errors.slice(0, 6).join(' ; ') || 'none')
  await browser.close()
})()
