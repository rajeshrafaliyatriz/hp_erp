/* S8 of CODEX-HANDOVER.md: real-browser proof that the OTHER screens agree with the Gantt, in two time zones, and that the phone width works. Same world as sp_proof_gantt_edit.cjs (tenant 99605, project 52,
 * task 6746, assigned to d1_agent1). Outside hosts blocked.
 *   node sp_proof_gantt_parity.cjs      exit 0 only if every check passes in BOTH zones (Asia/Kolkata, America/Los_Angeles) and at 390 px
 * Per zone:
 *  (1) the administrator drags the bar three days in the Gantt: the database holds start + 3 and due + 3 as plain days (a zone that shifts a date by one day fails here);
 *  (2) the assignee's Task Calendar draws the task from the same first day to the same last day;
 *  (3) the assignee's My Tasks table shows the same start and due day;
 *  (4) the assignee drags the task two days in the Task Calendar (the existing screen, its own write path): the database moves two days, and
 *  (5) the Gantt, reloaded, opens its dates popover on exactly those two days.
 * At 390 px: the page does not scroll sideways, the task names come first (the left column), the bar still opens the dates popover and typed dates are saved. */
process.env.SP_SESSION = process.env.SP_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad/c2_session.json'
const { execFileSync } = require('child_process')
const lib = require('./sp_browser_lib.cjs')
const REPO = 'C:/Users/MILAN/Downloads/hp_erp'
const PROJECT = Number(process.env.SP_PROJECT || 52)
const TASK = Number(process.env.SP_TASK || 6746)
const TITLE = 'support start_and_due'
const BASE_START = '2027-01-06'
const BASE_DUE = '2027-01-11'
const say = (...a) => console.log(...a)
const env = { ...process.env, CACHE_STORE: 'array', SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'null', MAIL_MAILER: 'array' }
const php = (script, ...args) => execFileSync('php', [REPO + '/Docs/support-projects/_evidence/e2e/' + script, ...args], { cwd: REPO, env }).toString()
const dbRow = () => JSON.parse(php('sp_task_rows.php', String(TASK))).tasks[String(TASK)]
const dbSet = (due, start) => php('sp_task_set.php', String(TASK), due, start)
const addDays = (iso, n) => { const d = new Date(iso + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10) }
const is = (row, start, due) => row.planned_start_date === start && row.task_date === due
async function waitDb(test, ms = 60000) { const t0 = Date.now(); let row = dbRow(); while (Date.now() - t0 < ms && !test(row)) { await lib.sleep(1200); row = dbRow() } return row }
/** "6 Jan 2027" the way the tables print a day in the en-IN locale the harness uses. */
const shown = (iso) => { const [y, m, d] = iso.split('-').map(Number); return `${d} ${['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][m - 1]} ${y}` }

/** First and last day the Task Calendar draws the task over (FullCalendar's month grid: the cells under each segment of the event). */
const calendarCoverage = (page) => page.evaluate((t) => {
  const events = [...document.querySelectorAll('.fc-event')].filter((e) => (e.textContent || '').includes(t))
  const cells = [...document.querySelectorAll('.fc-daygrid-day[data-date]')].map((c) => ({ d: c.getAttribute('data-date'), r: c.getBoundingClientRect() }))
  const dates = []
  for (const e of events) {
    const r = e.getBoundingClientRect()
    const cy = r.top + r.height / 2
    for (const c of cells) if (c.r.left < r.right - 2 && c.r.right > r.left + 2 && c.r.top <= cy && cy <= c.r.bottom) dates.push(c.d)
  }
  dates.sort()
  return { first: dates[0] || null, last: dates[dates.length - 1] || null, segments: events.length }
}, TITLE)

async function openGantt(page) {
  await lib.open(page, `/module/crm/support/projects/${PROJECT}`, null)
  await page.waitForSelector(`[data-gantt-bar="task:${TASK}"]`, { timeout: 120000 })
  await lib.settle(page)
}

// The Task Calendar owns its toolbar instead of rendering FullCalendar's
// `.fc-next-button`. Keep the proof tied to the visible Today control and its
// adjacent navigation buttons, so it tests the real screen rather than an
// implementation detail that this app intentionally does not render.
const calendarStep = (page, direction) => {
  const today = page.getByRole('button', { name: 'Today' }).first()
  return direction < 0
    ? today.locator('xpath=preceding-sibling::button[1]')
    : today.locator('xpath=following-sibling::button[1]')
}

async function showCalendarDate(page, iso) {
  // FullCalendar can keep the month heading mounted while the screen's own
  // feed effect briefly unmounts the grid. Poll the real cells so the proof
  // cannot capture that loading gap as a missing task.
  for (let attempt = 0; attempt < 120; attempt += 1) {
    const dates = await page.locator('.fc-daygrid-day[data-date]').evaluateAll((cells) => cells.map((cell) => cell.getAttribute('data-date')).filter(Boolean).sort())
    if (!dates.length) { await page.waitForTimeout(500); continue }
    if (dates.includes(iso)) return
    await calendarStep(page, iso < dates[0] ? -1 : 1).click()
    await page.waitForTimeout(800)
  }
  throw new Error(`calendar did not show ${iso}`)
}

async function oneZone(browser, tz, ok) {
  const tag = tz.replace('/', '_')
  say(`\n=== ${tz} ===`)
  dbSet(BASE_DUE, BASE_START)
  const adm = await lib.signedIn(browser, 'd1_admin', 1440, 900, tz)
  const agent = await lib.signedIn(browser, 'd1_agent1', 1440, 900, tz)
  const outcome = { zone: tz, one: false, two: false, three: false, four: false, five: false }
  try {
    // (1) the Gantt move
    await openGantt(adm.page)
    const c = await lib.centre(adm.page.locator(`[data-gantt-bar="task:${TASK}"]`).first())
    await lib.drag(adm.page, { x: c.x, y: c.y }, { x: c.x + 48, y: c.y }, 14)
    const wantStart = addDays(BASE_START, 3)
    const wantDue = addDays(BASE_DUE, 3)
    const row1 = await waitDb((r) => is(r, wantStart, wantDue))
    say(`(1) Gantt drag +48 px: DB ${row1.planned_start_date} -> ${row1.task_date} (wanted ${wantStart} -> ${wantDue})`)
    outcome.one = is(row1, wantStart, wantDue)

    // (2) the Task Calendar of the assignee
    await lib.open(agent.page, '/module/task-management/task-calendar', '.fc-daygrid-day')
    await showCalendarDate(agent.page, wantDue)
    await agent.page.waitForSelector(`.fc-event:has-text("${TITLE}")`, { timeout: 60000 })
    await lib.settle(agent.page)
    const cover = await calendarCoverage(agent.page)
    say(`(2) Task Calendar: ${cover.first} .. ${cover.last} in ${cover.segments} piece(s) (wanted ${wantStart} .. ${wantDue})`)
    await lib.shot(agent.page, `parity-calendar-${tag}`, 1440)
    outcome.two = cover.first === wantStart && cover.last === wantDue

    // (3) My Tasks
    await lib.open(agent.page, '/module/task-management/my-tasks', null)
    await agent.page.waitForSelector(`tr:has-text("${TITLE}")`, { timeout: 60000 })
    const cells = await agent.page.locator(`tr:has-text("${TITLE}")`).first().locator('td').allInnerTexts()
    say(`(3) My Tasks row: start "${(cells[4] || '').replace(/\s+/g, ' ')}" | due "${(cells[5] || '').replace(/\s+/g, ' ')}" (wanted ${shown(wantStart)} / ${shown(wantDue)})`)
    await lib.shot(agent.page, `parity-my-tasks-${tag}`, 1440)
    outcome.three = (cells[4] || '').includes(shown(wantStart)) && (cells[5] || '').includes(shown(wantDue))

    // (4) the reverse: the assignee drags the task two days in the Task Calendar
    await lib.open(agent.page, '/module/task-management/task-calendar', '.fc-daygrid-day')
    await showCalendarDate(agent.page, wantDue)
    await agent.page.waitForSelector(`.fc-event:has-text("${TITLE}")`, { timeout: 60000 })
    await lib.settle(agent.page)
    const ev = agent.page.locator(`.fc-event:has-text("${TITLE}")`).first()
    await ev.scrollIntoViewIfNeeded()
    const from = await lib.centre(ev)
    const grabbed = await agent.page.evaluate(([x, y]) => { for (const el of document.querySelectorAll('.fc-daygrid-day[data-date]')) { const r = el.getBoundingClientRect(); if (x >= r.left && x <= r.right && y >= r.top && y <= r.bottom) return el.getAttribute('data-date') } return null }, [from.x, from.y])
    const dropDay = addDays(grabbed, 2)
    const to = await lib.centre(agent.page.locator(`.fc-daygrid-day[data-date="${dropDay}"]`).first())
    await lib.drag(agent.page, from, to)
    const wantStart2 = addDays(wantStart, 2)
    const wantDue2 = addDays(wantDue, 2)
    const row4 = await waitDb((r) => is(r, wantStart2, wantDue2))
    say(`(4) Task Calendar drag (grabbed ${grabbed}, dropped ${dropDay}): DB ${row4.planned_start_date} -> ${row4.task_date} (wanted ${wantStart2} -> ${wantDue2})`)
    await lib.shot(agent.page, `parity-calendar-after-drag-${tag}`, 1440)
    outcome.four = is(row4, wantStart2, wantDue2)

    // (5) the Gantt, reloaded, says the same two days in its dates popover
    await openGantt(adm.page)
    await adm.page.locator(`[data-gantt-bar="task:${TASK}"]`).first().focus()
    await adm.page.keyboard.press('Enter')
    await adm.page.waitForSelector('[data-gantt-dates]', { timeout: 20000 })
    const s = await adm.page.inputValue('#gantt-dates-start')
    const d = await adm.page.inputValue('#gantt-dates-due')
    say(`(5) Gantt dates popover: ${s} .. ${d} (wanted ${wantStart2} .. ${wantDue2})`)
    await lib.shot(adm.page, `parity-gantt-popover-${tag}`, 1440)
    outcome.five = s === wantStart2 && d === wantDue2
    await adm.page.keyboard.press('Escape')
  } catch (error) {
    say('STOPPED:', String(error).slice(0, 500))
    try { await lib.shot(agent.page, `parity-error-${tag}`, 1440) } catch (e) { /* ignore */ }
  }
  say(`console errors: admin ${JSON.stringify(adm.problems.console.slice(0, 3))} | assignee ${JSON.stringify(agent.problems.console.slice(0, 3))} | BLOCKED: ${JSON.stringify([...adm.problems.blocked, ...agent.problems.blocked])}`)
  ok.push(outcome)
  await adm.context.close(); await agent.context.close()
}

async function phone(browser, ok) {
  say('\n=== 390 px ===')
  dbSet(BASE_DUE, BASE_START)
  const { context, page, problems } = await lib.signedIn(browser, 'd1_admin', 390, 844, 'Asia/Kolkata')
  const outcome = { zone: '390 px', sideways: false, names: false, popover: false, saved: false }
  try {
    await openGantt(page)
    const widths = await page.evaluate(() => ({ doc: document.documentElement.scrollWidth, view: window.innerWidth, body: document.body.scrollWidth }))
    outcome.sideways = widths.doc <= widths.view + 1
    const firstRow = await page.locator(`[data-gantt-row="task:${TASK}"]`).first().boundingBox()
    const nameBox = await page.locator(`[data-gantt-row="task:${TASK}"]`).first().innerText()
    const columns = await page.evaluate(() => document.querySelectorAll('[role="columnheader"]').length)
    say(`page width ${widths.doc} of ${widths.view} px (sideways scroll: ${!outcome.sideways}) | the task row starts at x ${Math.round(firstRow.x)} and says ${JSON.stringify(nameBox.replace(/\s+/g, ' ').slice(0, 70))} | column headers: ${columns}`)
    await lib.shot(page, 'parity-phone-gantt', 390)
    outcome.names = /start_and_due/.test(nameBox) && firstRow.x < 40
    const bar = page.locator(`[data-gantt-bar="task:${TASK}"]`).first()
    await bar.scrollIntoViewIfNeeded()
    await bar.focus()
    await page.keyboard.press('Enter')
    await page.waitForSelector('[data-gantt-dates]', { timeout: 20000 })
    outcome.popover = true
    const target = addDays(BASE_DUE, 5)
    await page.fill('#gantt-dates-due', target)
    const n = problems.writes.length
    await page.getByRole('button', { name: /Save dates/i }).click()
    const row = await waitDb((r) => r.task_date === target)
    await lib.shot(page, 'parity-phone-popover', 390)
    say(`popover opened by Enter, typed due ${target}: DB ${row.planned_start_date} -> ${row.task_date} (${problems.writes.length - n} write)`)
    outcome.saved = row.task_date === target && row.planned_start_date === BASE_START
    const after = await page.evaluate(() => ({ doc: document.documentElement.scrollWidth, view: window.innerWidth }))
    outcome.sideways = outcome.sideways && after.doc <= after.view + 1
  } catch (error) {
    say('STOPPED:', String(error).slice(0, 500))
    try { await lib.shot(page, 'parity-phone-error', 390) } catch (e) { /* ignore */ }
  }
  say(`console errors: ${JSON.stringify(problems.console.slice(0, 3))} | BLOCKED: ${JSON.stringify(problems.blocked)}`)
  ok.push(outcome)
  await context.close()
}

;(async () => {
  const browser = await lib.launch()
  const results = []
  for (const tz of ['Asia/Kolkata', 'America/Los_Angeles']) await oneZone(browser, tz, results)
  await phone(browser, results)
  try { dbSet(BASE_DUE, BASE_START) } catch (e) { /* the task goes back to its starting dates */ }
  await browser.close()
  const zoneOk = (r) => r.one && r.two && r.three && r.four && r.five
  const verdict = results.map((r) => (r.zone === '390 px' ? `390 px: no sideways scroll ${r.sideways ? 'PASS' : 'FAIL'}, names first ${r.names ? 'PASS' : 'FAIL'}, popover ${r.popover ? 'PASS' : 'FAIL'}, typed dates saved ${r.saved ? 'PASS' : 'FAIL'}` : `${r.zone}: gantt move ${r.one ? 'PASS' : 'FAIL'}, calendar ${r.two ? 'PASS' : 'FAIL'}, my tasks ${r.three ? 'PASS' : 'FAIL'}, calendar drag ${r.four ? 'PASS' : 'FAIL'}, gantt reload ${r.five ? 'PASS' : 'FAIL'}`))
  say('\nRESULT\n  ' + verdict.join('\n  '))
  const all = results.every((r) => (r.zone === '390 px' ? r.sideways && r.names && r.popover && r.saved : zoneOk(r)))
  process.exit(all && results.length === 3 ? 0 : 1)
})().catch((e) => { console.error(e); process.exit(2) })
