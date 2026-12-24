/* Master Setup, two areas THROUGH THE REAL SCREEN (22 Dec 2026): Task priorities and deadlines, and Capability scale and scoring.
 *   MS_WEB=http://localhost:3080 node ms_ui_area.cjs task   <who e.g. c_admin> <opens HH:MM> <closes HH:MM> <urgent> <high> <medium> <low|none>
 *                                          (append `tickets=yes` to turn the support ticket switch on)
 *   MS_WEB=...                   node ms_ui_area.cjs capability <who> <level5> <level4> <level3> <level2> <min questions>
 *   MS_WEB=...                   node ms_ui_area.cjs rating <who> <points>
 *   MS_WEB=...                   node ms_ui_area.cjs credential <who> <expiring days> <reminders e.g. 60,14>
 *   MS_WEB=...                   node ms_ui_area.cjs hiring <who> Screened=Short-listed Interview=Meeting Hired=Joined      (Step=Word pairs; an empty word clears that box)
 *   MS_WEB=...                   node ms_ui_area.cjs outreach <who> <daily|none> <per contact|none> <quiet from HH:MM|none> <quiet until HH:MM>
 *   MS_WEB=...                   node ms_ui_area.cjs grades <who> example   OR   rows=G1:Trainee|G2:Executive|G3:Manager
 *   MS_WEB=...                   node ms_ui_area.cjs terms <who> <quote days|none> <payment days|none>
 *   MS_WEB=...                   node ms_ui_area.cjs outcomes <who> "<won stage>" "<lost stage>"      (values of the shared stage list)
 *   MS_WEB=...                   node ms_ui_area.cjs loss <who> [example] [labels=Price too high|Competitor won] [required=yes|no]
 *   MS_WEB=...                   node ms_ui_area.cjs documents <who> example      OR   invoice=series,TAX,6,no quote=random order=series,SO,5,yes sep=-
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
  hiring: { module: 'talent', title: 'Hiring stages', ready: 'Words for each step' },
  outreach: { module: 'crm', title: 'Outreach limits', ready: 'Sending limits' },
  documents: { module: 'crm', title: 'Document numbers', ready: 'Numbering' },
  loss: { module: 'crm', title: 'Loss reasons', ready: 'Reasons a deal can be lost' },
  terms: { module: 'crm', title: 'Quote and invoice terms', ready: 'Quotes are valid for' },
  grades: { module: 'talent', title: 'Designations and grades', ready: 'Grades, in order' },
  outcomes: { module: 'crm', title: 'Won and lost stages', ready: 'Counts as won' },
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
      // the support ticket switch (added 23 Dec 2026): pass `tickets=yes` (or `tickets=no`) after the six values
      const wantTickets = rest.find((x) => x.startsWith('tickets='))
      if (wantTickets) {
        step = 'set the ticket switch'
        await page.getByLabel('Count support ticket response time in working hours only', { exact: true }).setChecked(wantTickets === 'tickets=yes', { force: true })
      }
    } else if (which === 'rating') {
      step = 'type the points'
      await page.getByLabel("Points on a new review cycle's rating scale").fill(rest[0])
    } else if (which === 'hiring') {
      // rest: Step=Word pairs, e.g. Screened=Short-listed Interview=Meeting Hired=Joined (an empty word clears the box: Offer=)
      step = 'type the words'
      for (const pair of rest) {
        const at = pair.indexOf('=')
        await page.getByLabel('Word for ' + pair.slice(0, at), { exact: true }).fill(pair.slice(at + 1))
      }
    } else if (which === 'outreach') {
      // rest: <daily or none> <per contact or none> <quiet from HH:MM or none> <quiet until HH:MM>
      const [daily, perContact, from, until] = rest
      if (daily === 'example') {
        // the server's own example as a button: it fills the boxes, saves nothing
        step = 'press the example button'
        await page.getByRole('button', { name: 'Start from an example: Recommended' }).click()
        await page.waitForTimeout(500)
      } else {
      step = 'type the limits'
      await page.getByLabel('Most messages in a day', { exact: true }).fill(daily === 'none' ? '' : daily)
      await page.getByLabel('Most messages per contact in 7 days', { exact: true }).fill(perContact === 'none' ? '' : perContact)
      if (from !== 'none') {
        await page.getByLabel('Do not send from', { exact: true }).fill(from)
        await page.getByLabel('Do not send until', { exact: true }).fill(until)
      }
      }
    } else if (which === 'grades') {
      // rest: `example` (the server's own ladder) OR  rows=G1:Trainee|G2:Executive|G3:Manager   (grade:designation; the designation may be empty)
      step = 'set the ladder'
      if (rest[0] === 'example') {
        await page.getByRole('button', { name: /^Start from an example/ }).click()
        await page.waitForTimeout(500)
      } else {
        const rows = rest.find((x) => x.startsWith('rows=')).slice(5).split('|').map((x) => x.split(':'))
        const boxes = () => page.locator('input[aria-label^="Grade "]').count()
        while ((await boxes()) < rows.length) { await page.getByRole('button', { name: 'Add a grade' }).click(); await page.waitForTimeout(250) }
        for (let i = 0; i < rows.length; i++) {
          await page.getByLabel('Grade ' + (i + 1), { exact: true }).fill(rows[i][0])
          await page.getByLabel('Designation of ' + rows[i][0], { exact: true }).fill(rows[i][1] || '')
        }
        while ((await boxes()) > rows.length) { await page.getByRole('button', { name: /^Remove / }).last().click(); await page.waitForTimeout(250) }
      }
    } else if (which === 'outcomes') {
      // rest: <won stage> <lost stage>, the values of the shared stage list (the two boxes are native drop-downs)
      step = 'choose the two stages'
      const [wonStage, lostStage] = rest
      await page.getByLabel('Stage that counts as won', { exact: true }).selectOption(wonStage)
      await page.getByLabel('Stage that counts as lost', { exact: true }).selectOption(lostStage)
    } else if (which === 'terms') {
      // rest: <quote days|none> <payment days|none>
      step = 'type the two numbers'
      const [quoteDays, paymentDays] = rest
      await page.getByLabel('Days a quote stays valid', { exact: true }).fill(quoteDays === 'none' ? '' : quoteDays)
      await page.getByLabel('Days after the invoice date an invoice is due', { exact: true }).fill(paymentDays === 'none' ? '' : paymentDays)
    } else if (which === 'loss') {
      // rest: `example` (the server's own list) and / or  labels=Price too high|Competitor won|Budget frozen   and / or  required=yes|no
      step = 'set the reasons'
      const labelsArg = rest.find((x) => x.startsWith('labels='))
      const needed = rest.find((x) => x.startsWith('required='))
      if (rest.includes('example')) {
        await page.getByRole('button', { name: 'Start from an example: Standard reasons' }).click()
        await page.waitForTimeout(500)
      }
      if (labelsArg) {
        const labels = labelsArg.slice(7).split('|')
        const boxes = () => page.locator('input[aria-label^="Reason "]').count()
        while ((await boxes()) < labels.length) { await page.getByRole('button', { name: 'Add a reason' }).click(); await page.waitForTimeout(250) }
        for (let i = 0; i < labels.length; i++) await page.getByLabel('Reason ' + (i + 1), { exact: true }).fill(labels[i])
        while ((await boxes()) > labels.length) { await page.getByRole('button', { name: /^Remove / }).last().click(); await page.waitForTimeout(250) }
      }
      if (needed) await page.getByLabel('A reason is required before a deal can be marked Lost', { exact: true }).setChecked(needed === 'required=yes', { force: true })
    } else if (which === 'documents') {
      // rest: `example` (the server's own example) OR any of  invoice=series,TAX,6,no  quote=random  order=series,SO,5,yes  sep=-   (kind=mode,prefix,digits,year yes|no)
      step = 'set the numbering'
      const names = { invoice: 'Invoices', quote: 'Quotes', order: 'Sales orders' }
      if (rest[0] === 'example') {
        await page.getByRole('button', { name: 'Start from an example: Numbered series' }).click()
        await page.waitForTimeout(500)
      } else {
        for (const spec of rest) {
          if (spec.startsWith('sep=')) {
            await page.getByText(spec.slice(4) === '-' ? 'Dash (-)' : 'Slash (/)', { exact: true }).click()
            continue
          }
          const [kind, value] = spec.split('=')
          const [mode, prefix, digits, year] = value.split(',')
          const section = page.locator('section', { has: page.getByRole('heading', { name: names[kind], exact: true }) })
          await section.getByText(mode === 'series' ? 'Numbered series' : 'Random code', { exact: true }).click()
          if (mode === 'series') {
            await section.locator('[data-field="' + kind + '.prefix"]').fill(prefix)
            await section.locator('[data-field="' + kind + '.digits"]').fill(digits)
            await section.locator('[data-field="' + kind + '.with_year"]').setChecked(year === 'yes', { force: true })
          }
        }
      }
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
    console.log('SAVED: ' + (await text(page, 4000)).split(NL).filter((l) => /Saved\.|working|Working|task|Task|Level|level|score|called|steps|messages|Messages|quiet|numbered|Next |financial year|random code|Reason|reason|valid|due|Expired|quote|grade|Grade|ladder/.test(l)).slice(0, 14).join(' | ').slice(0, 1200))
  } catch (e) {
    console.log(`ERROR at "${step}": ` + String(e).slice(0, 600))
    try { await shot(page, 'error') } catch (e2) { /* ignore */ }
    console.log('SCREEN: ' + (await lines(page, 0, 40)).slice(0, 1800))
  }
  console.log('api:', log.api.filter((x) => x.includes('master-setup')).join(' ; '))
  console.log('errors:', log.errors.slice(0, 6).join(' ; ') || 'none')
  await browser.close()
})()
