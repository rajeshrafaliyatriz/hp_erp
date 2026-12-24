/* The screens of the work of 23 and 24 Dec 2026 THROUGH A REAL BROWSER, at three widths, with axe-core. (24 Dec 2026)
 *
 *   MS_WEB=http://localhost:3100 node ms_ui_final.cjs [screen names, default all]
 *     screens: task grade nolist retention library sla tickets ticket
 *   MS_WIDTHS=1440,1024,390   MS_SHOTS=<folder for the screenshots, default the scratchpad: pictures are not kept in the repository>
 *
 * Needs my back end on :8080 (the page's own API names point there), the front end of the same commits on MS_WEB, and the sentinel organisations in the state `python ms_ui_prepare.py` leaves them in.
 * Signs a sentinel person in without the login form (ms_browser_lib.cjs). For each screen and width it prints what the screen says (PASS / FAIL per check, by visible words), then every axe-core rule
 * that fails (id, impact, count, the first element; nothing is filtered out) and the page's sideways overflow in pixels. A check that cannot be made says so: nothing is skipped silently.
 * Nothing is saved by any screen here: the grade exception stays a draft, the keeping time is typed but not saved, no ticket is changed. Never prints a token.
 */
const fs = require('fs')
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')

const AXE = fs.readFileSync([process.env.MS_AXE, 'd:/Vivek Work/next/g2gv0/node_modules/axe-core/axe.min.js', 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js'].find((p) => p && fs.existsSync(p)), 'utf8')
const OUT = process.env.MS_SHOTS || 'C:/Users/vivek/AppData/Local/Temp/claude/s/491378300928/scratchpad/shots'
fs.mkdirSync(OUT, { recursive: true })
const WIDTHS = (process.env.MS_WIDTHS || '1440,1024,390').split(',').map(Number)
const PREP = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'e2e', 'ms_ui_prepare.json'), 'utf8'))

// The button that opens "Who this applies to": "Applies to: Everyone (3)" on a wide screen, the shorter "Everyone (3) · from 24 Dec" on a phone.
const APPLIES_BUTTON = /^Applies to| · from \d/
const has = async (page, needle) => (await text(page, 60000)).includes(needle)
const lines = async (page, n = 40) => (await text(page, 8000)).split('\n').slice(0, n).join(' | ')
const master = (module) => `${WEB}/platform-services/master-setup?module=${module}`

async function openArea(page, module, title, ready) {
  await page.goto(master(module), { waitUntil: 'domcontentloaded', timeout: 180000 })
  if (!(await waitText(page, title, 150000))) return false
  await settle(page)
  // The first match can be a word in the menu that is hidden at a narrow width, so the first VISIBLE one is clicked.
  await page.getByText(title).filter({ visible: true }).first().click()
  const shown = await waitText(page, ready, 120000)
  await settle(page)
  await page.waitForTimeout(1200)
  return shown
}

/** Each screen: who looks, and a function that opens it and returns [[what was checked, true / false], ...]. */
const SCREENS = {
  task: {
    who: 'c_admin',
    run: async (page) => [['Task priorities and deadlines opens and shows "Words for the priorities"', await openArea(page, 'task', 'Task priorities and deadlines', 'Words for the priorities')]],
  },
  grade: {
    who: 'c_admin',
    run: async (page) => {
      const out = []
      out.push(['Probation and notice opens', await openArea(page, 'talent', 'Probation and notice', 'Months of probation for a new joiner')])
      await page.getByRole('button', { name: APPLIES_BUTTON }).filter({ visible: true }).first().click()
      await page.waitForTimeout(1500)
      const sheet = page.locator('[role="dialog"]').first()
      out.push(['the drawer lists the rule that already exists for "Grade G3"', /grade G3/i.test(await sheet.innerText())])
      await sheet.getByText('A grade', { exact: true }).click()
      await page.waitForTimeout(500)
      const options = await sheet.locator('select').first().evaluate((s) => Array.from(s.options).map((o) => o.text.trim()))
      out.push(['the grade list offers G1 and G2 (G3 has its rule already) in the list order: ' + JSON.stringify(options), JSON.stringify(options) === JSON.stringify(['Choose', 'G1', 'G2'])])
      await sheet.locator('select').first().selectOption({ label: 'G2' })
      await page.waitForTimeout(400)
      await sheet.getByRole('button', { name: 'Add exception' }).click()
      await page.waitForTimeout(2000)
      await settle(page)
      const body = await text(page, 60000)
      out.push(['the draft reads "Grade G2" and says it is not saved yet', /grade G2/i.test(body) && /not saved yet/i.test(body)])
      // At a phone width "What this does" and "Who gets this change" are folded away behind a button; a person who wants them opens it, so this does too.
      const reveal = page.getByRole('button', { name: /Show what this does/i }).filter({ visible: true })
      const folded = (await reveal.count()) > 0
      if (folded) { await reveal.first().click(); await page.waitForTimeout(800) }
      // The count of people for the draft ("Grade G2 (0)") comes from the server a moment after the exception is added: wait for it (or for the wide block) instead of reading too early.
      await page.waitForFunction(() => /Only for grade G2|Grade G2 \(\d+\)/.test(document.body.innerText), null, { timeout: 30000 }).catch(() => undefined)
      const opened = await text(page, 60000)
      // A wide screen has the block "Who gets this change" ("Only for grade G2"); a phone says the same in the button that opens the drawer ("Grade G2 (0) · from ...") and under the form ("0 people").
      out.push(['the draft says who it reaches: "Only for grade G2" (wide) or "Grade G2 (0)" in the button (phone)' + (folded ? ' (after opening "Show what this does")' : ''), opened.includes('Only for grade G2') || /Grade G2 \(\d+\)/.test(opened)])
      out.push(['no technical word reaches the screen (scope_type, grade_list, undefined, [object)', !/scope_type|grade_list|undefined|\[object/.test(body)])
      return out
    },
  },
  nolist: {
    who: 'd_admin',
    run: async (page) => {
      const out = []
      out.push(['Probation and notice opens (organisation D, no list of grades)', await openArea(page, 'talent', 'Probation and notice', 'Months of probation for a new joiner')])
      await page.getByRole('button', { name: APPLIES_BUTTON }).filter({ visible: true }).first().click()
      await page.waitForTimeout(1500)
      const sheet = page.locator('[role="dialog"]').first()
      const body = await sheet.innerText()
      out.push(['the drawer says where the list of grades is written', body.includes('first write the list of grades under Designations and grades')])
      out.push(['"A grade" is not offered when there is no list', !(await sheet.getByText('A grade', { exact: true }).count())])
      return out
    },
  },
  retention: {
    who: 'c_admin',
    run: async (page) => {
      const out = []
      const label = 'Mark a document for review this many days after it was added'
      out.push(['Keeping time of documents opens', await openArea(page, 'documents', 'Keeping time of documents', label)])
      const box = page.getByLabel(label).first()
      out.push(['the box holds the saved 365', (await box.inputValue()) === '365'])
      await box.fill('400')
      await page.waitForTimeout(2500)
      await settle(page)
      const body = await text(page, 60000)
      out.push(['typing 400 shows the server\'s own sentence ("marked for review 400 days after it was added")', body.includes('marked for review 400 days after it was added')])
      out.push(['the note "Nothing is deleted and nobody is told." is on the screen', body.includes('Nothing is deleted and nobody is told')])
      // At a phone width the part "What this does" is folded away behind a button (the sentence above is its short form); a person who wants the worked example opens it, so this does too.
      const reveal = page.getByRole('button', { name: /Show what this does/i }).filter({ visible: true })
      if (await reveal.count()) { await reveal.first().click(); await page.waitForTimeout(800) }
      const opened = await text(page, 60000)
      out.push(['the worked example says kept until and marked from' + ((await reveal.count()) ? ' (after opening "Show what this does")' : ''), /is kept until .* and marked from /.test(opened)])
      return out
    },
  },
  library: {
    who: 'c_admin',
    run: async (page) => {
      const out = []
      await page.goto(`${WEB}/documents`, { waitUntil: 'domcontentloaded', timeout: 180000 })
      const shown = await waitText(page, 'Offer letter (old)', 150000)
      await settle(page)
      await page.waitForTimeout(1500)
      out.push(['the library lists the six documents of organisation C', shown && (await has(page, 'Contract (due today)'))])
      const marks = await page.locator('[data-keeping-time-over]').count()
      out.push(['two documents carry the mark "Keeping time over" (400 and 366 days old); the one due today does not: marks = ' + marks, marks === 2])
      const filter = page.getByRole('button', { name: 'Keeping time over' }).first()
      out.push(['the filter "Keeping time over" is offered', (await filter.count()) > 0])
      if (await filter.count()) {
        await filter.click()
        await page.waitForTimeout(2500)
        await settle(page)
        const body = await text(page, 60000)
        out.push(['with the filter on, the two documents past their time are listed and the others are not', body.includes('Offer letter (old)') && body.includes('Appraisal form (over yesterday)') && !body.includes('Contract (due today)') && !body.includes('Policy acknowledgement (new)')])
        out.push(['the filter says it is pressed (aria-pressed=true)', (await filter.getAttribute('aria-pressed')) === 'true'])
      }
      return out
    },
  },
  sla: {
    who: 'c_admin',
    run: async (page) => {
      const out = []
      await page.goto(`${WEB}/platform-services/fields-configuration?module=crm&tab=sla-policies`, { waitUntil: 'domcontentloaded', timeout: 180000 })
      out.push(['the SLA policies tab shows the Finish row', await waitText(page, 'Finish within', 150000)])
      await settle(page)
      await page.waitForTimeout(1200)
      const body = await text(page, 60000)
      out.push(['High reads "48 hours to finish"', body.includes('48 hours to finish')])
      out.push(['three priorities have a Finish box (High, Normal, Urgent): boxes = ' + (await page.getByLabel(/^Finish hours for /).count()), (await page.getByLabel(/^Finish hours for /).count()) === 3])
      out.push(['the page says nobody is told', body.includes('nobody is told')])
      return out
    },
  },
  tickets: {
    who: 'c_admin',
    run: async (page) => {
      const out = []
      await page.goto(`${WEB}/module/crm/support/tickets`, { waitUntil: 'domcontentloaded', timeout: 180000 })
      out.push(['the ticket list shows the four tickets', await waitText(page, 'Printer not working (on track)', 150000)])
      await settle(page)
      await page.waitForTimeout(1500)
      const body = await text(page, 60000)
      out.push(['an open High ticket says "On track to finish"', body.includes('On track to finish')])
      out.push(['a late High ticket says "Late to finish"', body.includes('Late to finish')])
      return out
    },
  },
  ticket: {
    who: 'c_admin',
    run: async (page) => {
      const out = []
      await page.goto(`${WEB}/module/crm/support/tickets/${PREP.tickets.late}`, { waitUntil: 'domcontentloaded', timeout: 180000 })
      out.push(['the ticket page opens and shows the finish badge', await waitText(page, 'Late to finish', 150000)])
      await settle(page)
      await page.waitForTimeout(1200)
      const body = await text(page, 60000)
      // The labels of this page are drawn in capitals by the page's own style (innerText follows it), so the label is looked for without regard to case.
      out.push(['the ticket page has a "Finish time" field (label read without regard to case)', /finish time/i.test(body)])
      out.push(['the late ticket says "Late to finish"', body.includes('Late to finish')])
      out.push(['the field says by when ("Finish by ...") and how long ("N hours to finish")', body.includes('Finish by ') && /\d+ hours? to finish/.test(body)])
      return out
    },
  },
}

;(async () => {
  const wanted = process.argv.slice(2)
  const names = Object.keys(SCREENS).filter((n) => !wanted.length || wanted.includes(n))
  let bad = 0
  for (const name of names) {
    for (const width of WIDTHS) {
      const { browser, page, log } = await open(SCREENS[name].who, width, width < 600 ? 844 : 900)
      console.log(`== ${name} at ${width} px (as ${SCREENS[name].who})`)
      try {
        for (const [what, ok] of await SCREENS[name].run(page)) {
          console.log(`  ${ok ? 'PASS' : 'FAIL'} ${what}`)
          if (!ok) bad++
        }
        await page.screenshot({ path: path.join(OUT, `final-${name}-${width}.png`), fullPage: false })
        await page.evaluate(AXE)
        const violations = await page.evaluate(async () => {
          // eslint-disable-next-line no-undef
          const r = await axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] }, resultTypes: ['violations'] })
          return r.violations.map((v) => ({ id: v.id, impact: v.impact, count: v.nodes.length, help: v.help, first: (v.nodes[0].target || []).join(' ').slice(0, 100),
            nodes: v.nodes.slice(0, 4).map((n) => ({ target: (n.target || []).join(' ').slice(0, 120), html: n.html.replace(/\s+/g, ' ').slice(0, 190), why: (n.failureSummary || '').replace(/\s+/g, ' ').slice(0, 300) })) }))
        })
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
        console.log(`  axe: ${violations.length} rule(s) fail; sideways overflow ${overflow}px`)
        for (const v of violations) {
          console.log(`    - ${v.id} (${v.impact}) x${v.count}: ${v.help} :: ${v.first}`)
          // MS_DETAIL=1 prints the elements behind a rule (first four): the html and axe's own reason, so a failure can be traced to the component that made it.
          if (process.env.MS_DETAIL && !/^landmark-(banner|main)-is-top-level$/.test(v.id)) for (const n of v.nodes) console.log(`        . ${n.target} :: ${n.html} :: ${n.why}`)
        }
        if (overflow > 0) bad++
        // A request the page itself cancels (it asks for the impact again when the choice changes) is not an error of the screen.
        const errors = log.errors.filter((e) => !/favicon|Download the React DevTools|ERR_ABORTED/.test(e))
        if (errors.length) console.log('  page errors: ' + errors.slice(0, 6).join(' || '))
      } catch (e) {
        bad++
        console.log('  ERROR ' + String(e).split('\n').slice(0, 3).join(' | ').slice(0, 420))
        try { console.log('  screen: ' + (await lines(page, 25)).slice(0, 700)) } catch (_) { /* the page is gone */ }
      } finally {
        await browser.close()
      }
    }
  }
  console.log(bad === 0 ? 'ALL PASS' : `${bad} check(s) need a look`)
  process.exit(bad === 0 ? 0 : 1)
})()
