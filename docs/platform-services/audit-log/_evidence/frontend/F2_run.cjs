/* F2 browser scenarios. One scenario per run (the dev API server is single-threaded; run them one after another).
 *
 *   node F2_run.cjs <scenario>      scenarios: load | keyboard | tools | people | roles | employee | small
 */
const fs = require('fs')
const { open, auditCallSummary, waitText } = require('./F2_lib.cjs')

const AXE = fs.readFileSync('C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js', 'utf8')
const say = (...a) => console.log(...a)

async function describeActive(page) {
  return page.evaluate(() => {
    const e = document.activeElement
    if (!e || e === document.body) return 'body'
    const name = (e.getAttribute('aria-label') || e.innerText || e.getAttribute('placeholder') || '').trim().replace(/\s+/g, ' ').slice(0, 50)
    return `${e.tagName.toLowerCase()}${e.getAttribute('role') ? '[' + e.getAttribute('role') + ']' : ''} "${name}"${e.hasAttribute('data-audit-opener') ? ' (row opener ' + e.getAttribute('data-audit-opener') + ')' : ''}`
  })
}

async function axeRun(page, context, label) {
  await page.evaluate(AXE)
  const result = await page.evaluate(async (ctx) => {
    // eslint-disable-next-line no-undef
    const r = await axe.run(ctx ? document.querySelector(ctx) : document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] } })
    return r.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.slice(0, 4).map((n) => n.target.join(' ').slice(0, 140)), count: v.nodes.length }))
  }, context)
  say(`--- axe: ${label} (${context || 'whole page'}) : ${result.length} rule(s) violated`)
  for (const v of result) say(`  [${v.impact}] ${v.id} x${v.count}: ${v.help}\n      ${v.nodes.join('\n      ')}`)
  return result
}

async function waitRows(page) {
  return page.waitForFunction(() => document.querySelectorAll('[data-audit-opener]').length > 0, null, { timeout: 170000 }).then(() => true).catch(() => false)
}

const scenarios = {
  // 1. the central log as the auditor: duplicate calls, first look
  async load() {
    const s = await open('a_auditor', 1440)
    await s.page.goto('http://localhost:3000/platform-services/audit-log', { waitUntil: 'domcontentloaded', timeout: 170000 })
    say('rows appeared:', await waitRows(s.page))
    await s.page.waitForTimeout(4000)
    say('--- audit calls (count per path, start offsets)'); auditCallSummary(s.log).forEach((l) => say('  ' + l))
    say('--- all /api calls'); s.log.calls.slice(0, 30).forEach((c) => say(`  ${c.t} ${c.m} ${c.p.slice(0, 90)}`))
    await s.shot('10-auditor-list-1440.png')
    say('errors', s.log.errors.length, s.log.errors.slice(0, 5)); say('failed', s.log.failed)
    await s.browser.close()
  },

  // 2. keyboard-only pass + axe, as the auditor
  async keyboard() {
    const s = await open(process.env.F2_WHO || 'a_auditor', 1440)
    const { page } = s
    await page.goto('http://localhost:3000/platform-services/audit-log', { waitUntil: 'domcontentloaded', timeout: 170000 })
    say('rows appeared:', await waitRows(page))
    await page.waitForTimeout(1500)
    // Tab from the top of the page until a row opener has focus.
    await page.evaluate(() => { window.scrollTo(0, 0); if (document.activeElement && document.activeElement.blur) document.activeElement.blur() })
    const order = []
    let found = null
    for (let i = 0; i < 120 && !found; i++) {
      await page.keyboard.press('Tab')
      const d = await describeActive(page)
      order.push(d)
      if (d.includes('row opener')) found = d
    }
    say(`TAB: reached a row after ${order.length} presses:`); order.forEach((o, i) => say(`   ${i + 1}. ${o}`))
    const openerId = await page.evaluate(() => document.activeElement.getAttribute('data-audit-opener'))
    await page.keyboard.press('Enter')
    const dialog = page.locator('[role=dialog]')
    await dialog.first().waitFor({ state: 'visible', timeout: 30000 }).catch(() => say('DIALOG DID NOT OPEN'))
    await page.waitForTimeout(600)
    const inside = await page.evaluate(() => !!document.activeElement && !!document.activeElement.closest('[role=dialog]'))
    say('ENTER opened the drawer; focus is inside it:', inside, '| focused:', await describeActive(page))
    await s.shot('11-drawer-keyboard-1440.png')
    await waitText(page, 'What changed', 60000)
    await page.waitForTimeout(3000)
    await axeRun(page, '[role=dialog]', 'drawer open')
    // Tab inside the drawer must stay inside it
    const trap = []
    for (let i = 0; i < 12; i++) { await page.keyboard.press('Tab'); trap.push(await page.evaluate(() => !!document.activeElement.closest('[role=dialog]'))) }
    say('12 Tabs in the drawer all stayed inside it:', trap.every(Boolean))
    await page.keyboard.press('Escape')
    await page.waitForTimeout(800)
    const closed = (await dialog.count()) === 0
    const back = await page.evaluate((id) => document.activeElement && document.activeElement.getAttribute('data-audit-opener') === id, openerId)
    say('ESCAPE closed the drawer:', closed, '| focus returned to the same row:', back, '| focused:', await describeActive(page))
    await axeRun(page, null, 'central list, drawer closed')
    await axeRun(page, '[role=tabpanel]', 'central list tabpanel only (my part)')
    say('errors', s.log.errors.length, s.log.errors.slice(0, 5)); say('failed', s.log.failed)
    await s.browser.close()
  },

  // 3. Technical details, Export, search, Done by, Reset
  async tools() { process.env.F2_WHO = process.env.F2_WHO || 'a_auditor'
    const s = await open(process.env.F2_WHO, 1440)
    const { page } = s
    await page.goto('http://localhost:3000/platform-services/audit-log', { waitUntil: 'domcontentloaded', timeout: 170000 })
    say('rows appeared:', await waitRows(page))
    const rowCount = () => page.evaluate(() => document.querySelectorAll('[data-audit-opener]').length)
    const base = await rowCount()
    say('rows with no filter:', base)

    // Technical details
    await page.getByRole('button', { name: /changed what the role/i }).first().click()
    await waitText(page, 'What changed', 60000)
    await page.waitForTimeout(3000)
    await page.getByText('Technical details', { exact: true }).click()
    await page.waitForTimeout(500)
    const tech = await page.locator('[role=dialog]').innerText()
    for (const label of ['Event type', 'Correlation', 'Request', 'Event reference', 'Route', 'Address']) say(`  technical label "${label}" present:`, tech.includes(label))
    say('  event type value shown:', /role\.data_scope_changed/.test(tech))
    await s.shot('12-technical-details-1440.png')
    await page.keyboard.press('Escape')
    await page.waitForTimeout(600)

    // Export
    const before = s.log.downloads.length
    const wait = page.waitForEvent('download', { timeout: 120000 }).catch(() => null)
    await page.getByRole('button', { name: 'Export', exact: true }).click()
    const dl = await wait
    if (dl) {
      const p = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/c7689b02-6bcc-4fb8-9952-8a1e780073e0/scratchpad/F2_export.csv'
      await dl.saveAs(p)
      const text = fs.readFileSync(p, 'utf8')
      say('EXPORT: download started:', dl.suggestedFilename(), '| bytes', text.length, '| lines', text.trim().split('\n').length, '| header:', text.split('\n')[0].replace('\ufeff', ''))
    } else say('EXPORT: NO DOWNLOAD STARTED')
    await page.waitForTimeout(1500)

    // Search by a name
    const search = page.getByLabel('Search', { exact: true })
    await search.fill('Esha')
    await page.waitForFunction((n) => document.querySelectorAll('[data-audit-opener]').length !== n, base, { timeout: 60000 }).catch(() => {})
    await page.waitForTimeout(3500)
    const sentences = await page.evaluate(() => [...document.querySelectorAll('[data-audit-opener]')].map((b) => b.innerText.trim()))
    say('SEARCH "Esha": rows =', sentences.length, '| all mention Esha:', sentences.every((x) => /Esha/.test(x)))
    sentences.forEach((x) => say('   - ' + x.slice(0, 120)))
    say('  chip shown:', await page.getByText('Search: "Esha"').count() === 1)
    await s.shot('13-search-esha-1440.png')

    // Reset
    await page.getByRole('button', { name: 'Reset', exact: true }).click()
    await page.waitForFunction((n) => document.querySelectorAll('[data-audit-opener]').length >= n, base, { timeout: 60000 }).catch(() => {})
    await page.waitForTimeout(2500)
    say('RESET: rows back to', await rowCount(), '| search box empty:', (await search.inputValue()) === '', '| chips gone:', (await page.getByText('Search: "Esha"').count()) === 0)

    // Done by
    const pick = async (name, mode) => {
      const answered = page.waitForResponse((r) => r.url().includes('/api/audit/events') && (mode ? r.url().includes('mode=' + mode) : !r.url().includes('mode=')), { timeout: 90000 }).catch(() => null)
      await page.getByRole('combobox', { name: 'Done by' }).click()
      await page.getByRole('option', { name }).click()
      const r = await answered
      const fromApi = r ? (await r.json()).data.entries.length : 'no answer'
      await page.waitForTimeout(1500)
      return `${await rowCount()} rows on screen (API answered ${fromApi})`
    }
    say('DONE BY default label:', await page.getByRole('combobox', { name: 'Done by' }).innerText())
    say('DONE BY "Automatically":', await pick('Automatically', 'automatic'))
    await s.shot('14-done-by-automatic-1440.png')
    say('DONE BY "A person":', await pick('A person', 'manual'))
    say('  chip says:', await page.getByText('Done by a person').count() === 1)
    say('DONE BY back to "Anyone or anything":', await pick('Anyone or anything', ''))
    say('errors', s.log.errors.length, s.log.errors.slice(0, 5)); say('failed', s.log.failed)
    await s.browser.close()
  },

  // 4. the people: employee (My activity), role-less viewer (empty state), HR; 1440 and 390
  async people() {
    for (const [who, width, path, shot, wantText] of [
      ['a_employee', 1440, '/platform-services/audit-log', '15-employee-my-activity-1440.png', 'updated the profile of Esha'],
      ['a_viewer', 1440, '/platform-services/audit-log', '16-viewer-empty-1440.png', 'Nothing to show here yet'],
    ]) {
      const s = await open(who, width)
      await s.page.goto('http://localhost:3000' + path, { waitUntil: 'domcontentloaded', timeout: 170000 })
      say(`\n=== ${who} ${width}px: waited for "${wantText}":`, await waitText(s.page, wantText, 120000))
      await s.page.waitForTimeout(4000)
      const body = (await s.page.locator('main, body').first().innerText()).replace(/\n{2,}/g, '\n').slice(0, 1200)
      say(body)
      say('tabs:', await s.page.getByRole('tab').allInnerTexts())
      say('export button present:', (await s.page.getByRole('button', { name: 'Export', exact: true }).count()) > 0)
      say('(current name) marks on screen:', await s.page.getByText('(current name)').count())
      await s.shot(shot)
      say('errors', s.log.errors.length, s.log.errors.slice(0, 4)); say('failed', s.log.failed)
      await s.browser.close()
    }
  },

  // 5. 390 px
  async small() {
    for (const [who, shot] of [['a_auditor', '17-auditor-list-390.png'], ['a_employee', '18-employee-390.png']]) {
      const s = await open(who, 390, 844)
      await s.page.goto('http://localhost:3000/platform-services/audit-log', { waitUntil: 'domcontentloaded', timeout: 170000 })
      say(`\n=== ${who} 390px rows/list appeared:`, await waitRows(s.page))
      await s.page.waitForTimeout(3000)
      say('horizontal overflow:', await s.page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1), '| scrollWidth', await s.page.evaluate(() => document.documentElement.scrollWidth))
      const small = await s.page.evaluate(() => [...document.querySelectorAll('[role=tabpanel] button, [role=tabpanel] a, [role=tabpanel] input, [role=tabpanel] [role=combobox]')].filter((e) => { const r = e.getBoundingClientRect(); return r.width > 0 && (r.width < 24 || r.height < 24) }).map((e) => (e.getAttribute('aria-label') || e.innerText || e.tagName).trim().slice(0, 40)))
      say('controls smaller than 24x24 CSS px in the panel:', small.length, small.slice(0, 8))
      await s.shot(shot)
      await axeRun(s.page, '[role=tabpanel]', 'tabpanel at 390 px')
      say('errors', s.log.errors.length, s.log.errors.slice(0, 4)); say('failed', s.log.failed)
      await s.browser.close()
    }
  },
}

Object.assign(scenarios, require('./F2_more.cjs'))

const name = process.argv[2]
if (!scenarios[name]) { console.error('unknown scenario'); process.exit(2) }
scenarios[name]().catch((e) => { console.error('SCRIPT ERROR: ' + String(e).slice(0, 600)); process.exit(1) })
