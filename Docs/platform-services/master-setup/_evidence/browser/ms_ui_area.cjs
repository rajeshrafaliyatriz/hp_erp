/* Master Setup, two areas THROUGH THE REAL SCREEN (22 Dec 2026): Task priorities and deadlines, and Capability scale and scoring.
 *   MS_WEB=http://localhost:3080 node ms_ui_area.cjs task   <who e.g. c_admin> <opens HH:MM> <closes HH:MM> <urgent> <high> <medium> <low|none>
 *   MS_WEB=...                   node ms_ui_area.cjs capability <who> <level5> <level4> <level3> <level2> <min questions>
 *   MS_WEB=...                   node ms_ui_area.cjs rating <who> <points>
 *   MS_WEB=...                   node ms_ui_area.cjs credential <who> <expiring days> <reminders e.g. 60,14>
 * Opens /platform-services/master-setup?module=<task|competency> as that person, opens the area, prints what the screen says, types the numbers into their labelled boxes, picks "Today",
 * presses Save and prints the confirmation and the "What this does" sentences. Never prints a token or a URL query. */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')

const [which = 'task', who = 'c_admin', ...rest] = process.argv.slice(2)
const OUT = path.join(__dirname, 'shots')
const WIDTH = Number(process.env.MS_WIDTH || 1440)
const NL = String.fromCharCode(10)
const shot = (page, name) => page.screenshot({ path: path.join(OUT, `ui-area-${which}-${who}-${name}-${WIDTH}.png`) })
const lines = async (page, from = 0, to = 40) => (await text(page, 9000)).split(NL).slice(from, to).join(' | ')

const AREAS = {
  task: { module: 'task', title: 'Task priorities and deadlines', ready: 'Time to finish' },
  capability: { module: 'competency', title: 'Capability scale and scoring', ready: 'Score to level' },
  rating: { module: 'talent', title: 'Performance rating scale', ready: 'Rating scale' },
  credential: { module: 'competency', title: 'Credential reminders', ready: 'Credential reminders' },
}

;(async () => {
  const area = AREAS[which]
  const { browser, page, log } = await open(who, WIDTH, WIDTH < 600 ? 844 : 900)
  let step = 'start'
  try {
    step = 'open the page'
    await page.goto(WEB + '/platform-services/master-setup?module=' + area.module, { waitUntil: 'domcontentloaded', timeout: 180000 })
    if (!(await waitText(page, area.title, 150000))) throw new Error('the list never showed ' + area.title + '; screen: ' + (await lines(page, 0, 30)))
    await settle(page)
    console.log('LIST: ' + (await lines(page, 0, 60)).slice(300, 1100))
    await shot(page, '1-list')

    step = 'open the area'
    await page.getByText(area.title).first().click()
    if (!(await waitText(page, area.ready, 120000))) throw new Error('the form never opened; screen: ' + (await lines(page, 0, 40)))
    await settle(page)
    await page.waitForTimeout(1500)
    console.log('FORM: ' + (await lines(page, 0, 70)).slice(300, 2200))
    await shot(page, '2-form')

    step = 'use the starting values if offered'
    const use = page.getByRole('button', { name: 'Use these values' })
    if (await use.count()) { await use.first().click(); await page.waitForTimeout(500) }

    if (which === 'task') {
      const [opens, closes, urgent, high, medium, low] = rest
      step = 'type the working hours'
      await page.getByLabel('Time the working day opens').fill(opens)
      await page.getByLabel('Time the working day closes').fill(closes)
      step = 'type the hours of each level'
      const level = async (label, value) => {
        const box = page.getByLabel('Working hours to finish ' + label + ' task')
        await box.fill(value === 'none' ? '' : value)
      }
      await level('an Urgent', urgent)
      await level('a High', high)
      await level('a Medium', medium)
      await level('a Low', low)
    } else if (which === 'rating') {
      step = 'type the points'
      await page.getByLabel("Points on a new review cycle's rating scale").fill(rest[0])
    } else if (which === 'credential') {
      step = 'type the expiring window and the reminders'
      const [expiring, list] = rest
      await page.getByLabel('Show as expiring soon this many days before it lapses').fill(expiring)
      const wanted = list.split(',')
      const boxes = () => page.locator('input[aria-label^="Remind people this many days before, reminder"]').count()
      while ((await boxes()) > wanted.length) { await page.getByRole('button', { name: 'Remove reminder ' + (await boxes()) }).click(); await page.waitForTimeout(300) }
      while ((await boxes()) < wanted.length) { await page.getByRole('button', { name: 'Add a reminder' }).click(); await page.waitForTimeout(300) }
      for (let i = 0; i < wanted.length; i++) await page.getByLabel('Remind people this many days before, reminder ' + (i + 1), { exact: true }).fill(wanted[i])
    } else {
      const [l5, l4, l3, l2, min] = rest
      step = 'type the bands'
      await page.getByLabel('Lowest score for Level 5, in percent').fill(l5)
      await page.getByLabel('Lowest score for Level 4, in percent').fill(l4)
      await page.getByLabel('Lowest score for Level 3, in percent').fill(l3)
      await page.getByLabel('Lowest score for Level 2, in percent').fill(l2)
      await page.getByLabel('Scored questions needed before a level is proposed').fill(min)
    }
    await page.waitForTimeout(2000)
    await settle(page)
    const body = (await text(page, 9000)).split(NL)
    const at = body.findIndex((l) => /What this does/.test(l))
    console.log('PREVIEW: ' + body.slice(at, at + 16).join(' | ').slice(0, 1100))
    await shot(page, '3-typed')

    step = 'choose when it starts'
    const when = page.getByLabel('From when')
    if (await when.count()) await when.selectOption({ label: 'Today' })
    await settle(page)

    step = 'save'
    await page.getByRole('button', { name: 'Save', exact: true }).last().click()
    if (!(await waitText(page, 'Saved.', 60000))) throw new Error('no "Saved." line after Save; screen: ' + (await lines(page, 0, 30)))
    await settle(page)
    await shot(page, '4-saved')
    console.log('SAVED: ' + (await text(page, 4000)).split(NL).filter((l) => /Saved\.|working|Working|task|Task|Level|level|score/.test(l)).slice(0, 14).join(' | ').slice(0, 1200))
  } catch (e) {
    console.log(`ERROR at "${step}": ` + String(e).slice(0, 600))
    try { await shot(page, 'error') } catch (e2) { /* ignore */ }
    console.log('SCREEN: ' + (await lines(page, 0, 40)).slice(0, 1800))
  }
  console.log('api:', log.api.filter((x) => x.includes('master-setup')).join(' ; '))
  console.log('errors:', log.errors.slice(0, 6).join(' ; ') || 'none')
  await browser.close()
})()
