/* S6 of CODEX-HANDOVER.md: real-browser proof of the KEYBOARD on a bar and of the UNSCHEDULED TRAY (WCAG 2.1.1 and 2.5.7). Same world as sp_proof_gantt_edit.cjs (tenant 99605, d1_admin, project 52, task 6746),
 * outside hosts blocked. Needs one sentinel task WITHOUT dates in project 52: `php Docs/support-projects/_evidence/e2e/sp_task_add_undated.php 52` (prints its id; run it again to clear its dates).
 *   node sp_proof_gantt_keys_tray.cjs [<undated task id>]       exit 0 only if (a) keys, (b) Escape and (c) tray drop and (d) Schedule button pass
 * The keys are the ones B2a built (research C): Left/Right move the whole bar a day, Shift + arrow moves the end, Alt + Shift + arrow moves the start, a key with Ctrl or Alt alone is left to the browser.
 * (a) real key presses: each reaches the database as the exact dates; focus stays on the bar between presses; five quick presses cost at most two requests and end five days on;
 * (b) Escape in the middle of a real pointer drag: nothing is sent, the bar goes back;
 * (c) the tray: the undated task is a chip; dragging the chip onto a day sets ONLY the due date (start stays empty) and the chip leaves the tray;
 * (d) the chip's Schedule button opens the same dates popover; a typed due date is saved, and only the due date. */
process.env.SP_SESSION = process.env.SP_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad/c2_session.json'
const { execFileSync } = require('child_process')
const lib = require('./sp_browser_lib.cjs')
const REPO = 'C:/Users/MILAN/Downloads/hp_erp'
const PROJECT = Number(process.env.SP_PROJECT || 52)
const TASK = Number(process.env.SP_TASK || 6746)
const BASE_START = '2027-01-06'
const BASE_DUE = '2027-01-11'
const say = (...a) => console.log(...a)
const env = { ...process.env, CACHE_STORE: 'array', SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'null', MAIL_MAILER: 'array' }
const php = (script, ...args) => execFileSync('php', [REPO + '/Docs/support-projects/_evidence/e2e/' + script, ...args], { cwd: REPO, env }).toString()
const dbRow = (id = TASK) => JSON.parse(php('sp_task_rows.php', String(id))).tasks[String(id)]
const dbSet = (id, due, start) => php('sp_task_set.php', String(id), due === null ? 'null' : due, ...(start === undefined ? [] : [start === null ? 'null' : start]))
const addDays = (iso, n) => { const d = new Date(iso + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10) }
const UNDATED = Number(process.argv[2] || JSON.parse(php('sp_task_add_undated.php', String(PROJECT))).task)
const bar = (page) => page.locator(`[data-gantt-bar="task:${TASK}"]`).first()
const barBox = async (page) => { const b = await bar(page).boundingBox(); return { x: b.x, w: b.width, y: b.y + b.height / 2 } }
const schedulePuts = (problems, n) => problems.writes.slice(n).filter((w) => w.method === 'PUT' && /schedule/.test(w.url))
async function waitPuts(problems, n, count, ms = 45000) {
  const t0 = Date.now()
  while (Date.now() - t0 < ms) {
    const p = schedulePuts(problems, n)
    if (p.length >= count && p.slice(0, count).every((x) => x.status)) return p
    await lib.sleep(400)
  }
  return schedulePuts(problems, n)
}
async function waitDb(id, test, ms = 60000) {
  const t0 = Date.now()
  let row = dbRow(id)
  while (Date.now() - t0 < ms && !test(row)) { await lib.sleep(1200); row = dbRow(id) }
  return row
}
const is = (row, start, due) => row.planned_start_date === start && row.task_date === due
const parse = (put) => { try { return JSON.parse(put.body) } catch (e) { return {} } }
const focusedIsBar = (page) => page.evaluate((id) => document.activeElement && document.activeElement.getAttribute('data-gantt-bar') === 'task:' + id, TASK)

;(async () => {
  const browser = await lib.launch()
  dbSet(TASK, BASE_DUE, BASE_START)
  dbSet(UNDATED, null, null)
  const { context, page, problems } = await lib.signedIn(browser, 'd1_admin', 1440, 900, 'Asia/Kolkata')
  const ok = { a: false, b: false, c: false, d: false }
  const reopen = async () => { await page.reload({ waitUntil: 'domcontentloaded' }); await page.waitForSelector(`[data-gantt-bar="task:${TASK}"]`, { timeout: 120000 }); await lib.settle(page) }
  try {
    await lib.open(page, `/module/crm/support/projects/${PROJECT}`, null)
    await page.waitForSelector(`[data-gantt-bar="task:${TASK}"]`, { timeout: 120000 })
    await lib.settle(page)

    // (a) the keys
    const log = []
    const press = async (combo, expectStart, expectDue, label) => {
      const n = problems.writes.length
      await page.keyboard.press(combo)
      const puts = await waitPuts(problems, n, 1)
      const row = await waitDb(TASK, (r) => is(r, expectStart, expectDue))
      const body = puts[0] ? parse(puts[0]) : {}
      const kept = await focusedIsBar(page)
      const good = !!puts[0] && puts[0].status === 200 && is(row, expectStart, expectDue) && body.via === 'gantt' && !!body.expected && puts.length === 1
      log.push({ label, good, kept })
      say(`(a) ${label.padEnd(24)} PUT: ${puts[0] ? 'HTTP ' + puts[0].status : 'NONE'} x${puts.length} | body ${JSON.stringify({ s: body.planned_start_date, d: body.due_date, exp: body.expected })} | DB ${row.planned_start_date} -> ${row.task_date} (wanted ${expectStart} -> ${expectDue}) | focus on the bar: ${kept}`)
    }
    await bar(page).focus()
    await press('ArrowRight', '2027-01-07', '2027-01-12', 'Right: a day later')
    await press('ArrowLeft', '2027-01-06', '2027-01-11', 'Left: a day earlier')
    await press('Shift+ArrowRight', '2027-01-06', '2027-01-12', 'Shift+Right: end +1')
    await press('Alt+Shift+ArrowLeft', '2027-01-05', '2027-01-12', 'Alt+Shift+Left: start -1')

    // five quick presses
    const n5 = problems.writes.length
    for (let i = 0; i < 5; i += 1) { await page.keyboard.press('ArrowRight'); await page.waitForTimeout(60) }
    const five = await waitPuts(problems, n5, 1)
    await page.waitForTimeout(12000)
    const fiveAll = schedulePuts(problems, n5)
    const rowFive = await waitDb(TASK, (r) => is(r, '2027-01-10', '2027-01-17'), 40000)
    say(`(a) five quick presses     PUTs: ${fiveAll.length} (statuses ${fiveAll.map((x) => x.status).join(',')}) | DB ${rowFive.planned_start_date} -> ${rowFive.task_date} (wanted 2027-01-10 -> 2027-01-17) | focus on the bar: ${await focusedIsBar(page)}`)
    const fiveGood = fiveAll.length >= 1 && fiveAll.length <= 2 && fiveAll.every((x) => x.status === 200) && is(rowFive, '2027-01-10', '2027-01-17') && five.length >= 1
    ok.a = log.every((x) => x.good && x.kept) && fiveGood
    await lib.shot(page, 'proof-keys-after-five', 1440)

    // (b) Escape in the middle of a pointer drag
    const xBefore = (await barBox(page)).x
    const nb = problems.writes.length
    const c = await lib.centre(bar(page))
    await page.mouse.move(c.x, c.y)
    await page.mouse.down()
    for (let i = 1; i <= 8; i += 1) { await page.mouse.move(c.x + i * 8, c.y); await page.waitForTimeout(30) }
    const xMid = (await barBox(page)).x
    await page.keyboard.press('Escape')
    await page.waitForTimeout(300)
    await page.mouse.up()
    await page.waitForTimeout(4000)
    const xEnd = (await barBox(page)).x
    const putsB = schedulePuts(problems, nb)
    const rowB = dbRow()
    say(`(b) Escape in a drag: bar x before/while dragging/after ${[xBefore, xMid, xEnd].map(Math.round).join(' / ')} | PUTs sent: ${putsB.length} | DB unchanged: ${is(rowB, '2027-01-10', '2027-01-17')}`)
    await lib.shot(page, 'proof-escape-in-drag', 1440)
    ok.b = xMid > xBefore + 20 && Math.abs(xEnd - xBefore) < 3 && putsB.length === 0 && is(rowB, '2027-01-10', '2027-01-17')

    // (c) the tray: drag the chip onto a day
    await reopen()
    const toggle = page.locator('button').filter({ hasText: /^Unscheduled/ }).first()
    const expanded = await toggle.getAttribute('aria-expanded')
    if (expanded !== 'true') await toggle.click()
    await page.waitForSelector(`[data-gantt-chip="${UNDATED}"]`, { state: 'visible', timeout: 15000 })
    const traySeen = await page.locator('[data-gantt-tray]').first().innerText()
    const calib = await barBox(page)          // the bar of 2027-01-10 .. 2027-01-17 calibrates the day width
    const dayWidth = calib.w / 8
    const dropX = calib.x + 12 * dayWidth + dayWidth / 2        // the bar is far to the right in a 1440 px window: 12 days on is still inside it
    const wantedDue = addDays('2027-01-10', 12)
    const chip = await lib.centre(page.locator(`[data-gantt-chip="${UNDATED}"] > span`).first())
    const nc = problems.writes.length
    await lib.drag(page, { x: chip.x, y: chip.y }, { x: dropX, y: calib.y }, 18)
    const putsC = await waitPuts(problems, nc, 1)
    const rowC = await waitDb(UNDATED, (r) => r.task_date !== null)
    const bodyC = putsC[0] ? parse(putsC[0]) : {}
    await page.waitForTimeout(1500)
    const chipLeft = (await page.locator(`[data-gantt-chip="${UNDATED}"]`).count()) === 0
    say(`(c) tray drop: tray says ${JSON.stringify(traySeen.replace(/\s+/g, ' ').slice(0, 90))} | day width ${dayWidth} | PUT: ${putsC[0] ? 'HTTP ' + putsC[0].status : 'NONE'} body ${JSON.stringify({ s: bodyC.planned_start_date, d: bodyC.due_date, exp: bodyC.expected })} | DB start ${rowC.planned_start_date} due ${rowC.task_date} (wanted due ${wantedDue}, start empty) | chip left the tray: ${chipLeft}`)
    await lib.shot(page, 'proof-tray-drop', 1440)
    ok.c = !!putsC[0] && putsC[0].status === 200 && rowC.planned_start_date === null && rowC.task_date === wantedDue && chipLeft && bodyC.via === 'gantt' && bodyC.planned_start_date === undefined

    // (d) the Schedule button and the typed due date
    dbSet(UNDATED, null, null)
    await reopen()
    const toggle2 = page.locator('button').filter({ hasText: /^Unscheduled/ }).first()
    if ((await toggle2.getAttribute('aria-expanded')) !== 'true') await toggle2.click()
    await page.waitForSelector(`[data-gantt-schedule="${UNDATED}"]`, { state: 'visible', timeout: 15000 })
    await page.locator(`[data-gantt-schedule="${UNDATED}"]`).click()
    await page.waitForSelector('[data-gantt-dates]', { timeout: 20000 })
    const typed = '2027-02-03'
    await page.fill('#gantt-dates-due', typed)
    const nd = problems.writes.length
    await page.getByRole('button', { name: /Save dates/i }).click()
    const putsD = await waitPuts(problems, nd, 1)
    const rowD = await waitDb(UNDATED, (r) => r.task_date !== null)
    say(`(d) Schedule button: PUT ${putsD[0] ? 'HTTP ' + putsD[0].status : 'NONE'} body ${JSON.stringify({ s: parse(putsD[0] || { body: '{}' }).planned_start_date, d: parse(putsD[0] || { body: '{}' }).due_date })} | DB start ${rowD.planned_start_date} due ${rowD.task_date} (wanted due ${typed}, start empty)`)
    await lib.shot(page, 'proof-tray-schedule-button', 1440)
    ok.d = !!putsD[0] && putsD[0].status === 200 && rowD.planned_start_date === null && rowD.task_date === typed
  } catch (error) {
    say('STOPPED:', String(error).slice(0, 500))
    try { await lib.shot(page, 'proof-keys-tray-error', 1440) } catch (e) { /* ignore */ }
  }
  try { dbSet(TASK, BASE_DUE, BASE_START); dbSet(UNDATED, null, null) } catch (e) { /* both tasks go back to their starting dates */ }
  say('--- console errors:', JSON.stringify(problems.console.slice(0, 4)), '| failed /api/:', JSON.stringify(problems.requests.slice(0, 4)), '| BLOCKED:', JSON.stringify(problems.blocked))
  say(`RESULT  (a) keys ${ok.a ? 'PASS' : 'FAIL'}  (b) Escape in a drag ${ok.b ? 'PASS' : 'FAIL'}  (c) tray drop ${ok.c ? 'PASS' : 'FAIL'}  (d) Schedule button ${ok.d ? 'PASS' : 'FAIL'}`)
  await context.close(); await browser.close()
  process.exit(ok.a && ok.b && ok.c && ok.d ? 0 : 1)
})().catch((e) => { console.error(e); process.exit(2) })
