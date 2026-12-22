/* S7 of CODEX-HANDOVER.md: real-browser proof of what happens when a save does NOT simply succeed. Same world as sp_proof_gantt_edit.cjs (tenant 99605, d1_admin, project 52, task 6746), outside hosts blocked.
 *   node sp_proof_gantt_failures.cjs       exit 0 only if (a1), (a2), (b) and (c) pass. Sets the task to 2027-01-06 .. 2027-01-11 first, so every run starts from the same dates.
 * (a1) 409, "Keep theirs": another person changes the task's due date in the database AFTER the screen read it; the drop must answer 409, show "Use mine" / "Keep theirs", write nothing; "Keep theirs"
 *      sends no further write, leaves the other person's date in the database, and the bar then looks exactly as after a fresh load;
 * (a2) 409, "Use mine": the same conflict; "Use mine" sends a second PUT (answer 200) and the database then holds the dates of the person's own drop;
 * (b)  failure: the server answers 500 (held back by the harness, not by the product): the bar RETURNS to where it was, the failure banner says something, the database is unchanged;
 * (c)  SLOW SAVE (the bug the existing Task Calendar has: a slow save snaps the event back): the answer is held 7 s; the bar must STAY at the dropped place while waiting, after the answer, and 8 s
 *      later, and the database must hold the new date. */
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
const dbRow = () => JSON.parse(execFileSync('php', [REPO + '/Docs/support-projects/_evidence/e2e/sp_task_rows.php', String(TASK)], { cwd: REPO, env }).toString()).tasks[String(TASK)]
const dbSet = (due, start) => execFileSync('php', [REPO + '/Docs/support-projects/_evidence/e2e/sp_task_set.php', String(TASK), due, ...(start ? [start] : [])], { cwd: REPO, env }).toString()
const addDays = (iso, n) => { const d = new Date(iso + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10) }
const SCHEDULE = '**/api/task-management/workspace/*/schedule*'
const to8070 = (url) => url.replace('127.0.0.1:8000', '127.0.0.1:8070')
const bar = (page) => page.locator(`[data-gantt-bar="task:${TASK}"]`).first()
const barBox = async (page) => { const b = await bar(page).boundingBox(); return { x: b.x, w: b.width } }
const putsSince = (problems, n) => problems.writes.slice(n).filter((w) => w.method === 'PUT' && /schedule/.test(w.url))
async function waitPuts(problems, n, count, ms = 45000) {
  const t0 = Date.now()
  while (Date.now() - t0 < ms) {
    const p = putsSince(problems, n)
    if (p.length >= count && p.slice(0, count).every((x) => x.status)) return p
    await lib.sleep(400)
  }
  return putsSince(problems, n)
}
const cors = (route) => ({ 'access-control-allow-origin': route.request().headers().origin || lib.WEB, 'access-control-allow-credentials': 'true', vary: 'Origin' })

;(async () => {
  const browser = await lib.launch()
  dbSet(BASE_DUE, BASE_START)
  const { context, page, problems } = await lib.signedIn(browser, 'd1_admin', 1440, 900, 'Asia/Kolkata')
  const ok = { a1: false, a2: false, b: false, c: false }
  const reopen = async () => { await page.reload({ waitUntil: 'domcontentloaded' }); await page.waitForSelector(`[data-gantt-bar="task:${TASK}"]`, { timeout: 120000 }); await lib.settle(page) }
  const dragBar = async (dx) => { const c = await lib.centre(bar(page)); await lib.drag(page, { x: c.x, y: c.y }, { x: c.x + dx, y: c.y }, 14) }
  try {
    await lib.open(page, `/module/crm/support/projects/${PROJECT}`, null)
    await page.waitForSelector(`[data-gantt-bar="task:${TASK}"]`, { timeout: 120000 })
    await lib.settle(page)

    // (a1) 409 -> Keep theirs
    const base = dbRow()
    const wBase = (await barBox(page)).w
    const theirs = addDays(base.task_date, 4)
    dbSet(theirs)   // another person moved the due date after the screen read it
    let n = problems.writes.length
    await dragBar(48)
    const p1 = await waitPuts(problems, n, 1)
    await page.waitForSelector('[data-gantt-conflict]', { timeout: 15000 }).catch(() => null)
    const conflict = await page.locator('[data-gantt-conflict]').first().innerText().catch(() => '')
    const hasChoice = /Use mine/.test(conflict) && /Keep theirs/.test(conflict)
    const dbDuringConflict = dbRow()
    say('(a1) PUT:', p1[0] ? 'HTTP ' + p1[0].status : 'NONE', '| banner:', JSON.stringify(conflict.replace(/\s+/g, ' ').slice(0, 160)), '| DB still theirs:', dbDuringConflict.task_date === theirs)
    await lib.shot(page, 'proof-409-choice', 1440)
    let putsAfterChoice = 0
    let wKept = null
    if (hasChoice) {
      const before = putsSince(problems, n).length
      await page.locator('[data-gantt-conflict]').getByRole('button', { name: 'Keep theirs' }).click()
      await page.waitForTimeout(4000)
      putsAfterChoice = putsSince(problems, n).length - before
      wKept = (await barBox(page)).w
    }
    const dbAfterKeep = dbRow()
    const bannerGone = (await page.locator('[data-gantt-conflict]').count()) === 0
    await reopen()
    const wFresh = (await barBox(page)).w
    say('     after Keep theirs: extra PUTs', putsAfterChoice, '| banner gone:', bannerGone, '| DB:', dbAfterKeep.planned_start_date, '->', dbAfterKeep.task_date, '| bar width base/kept/fresh:', [wBase, wKept, wFresh].map((v) => (v == null ? 'n/a' : Math.round(v))).join(' / '))
    ok.a1 = !!p1[0] && p1[0].status === 409 && hasChoice && dbDuringConflict.task_date === theirs && putsAfterChoice === 0 && bannerGone && dbAfterKeep.task_date === theirs && dbAfterKeep.planned_start_date === base.planned_start_date && wKept != null && Math.abs(wKept - wFresh) < 3 && wFresh > wBase + 20

    // (a2) 409 -> Use mine
    const row2 = dbRow()
    const theirs2 = addDays(row2.task_date, 2)
    dbSet(theirs2)
    n = problems.writes.length
    await dragBar(48)
    const q1 = await waitPuts(problems, n, 1)
    await page.waitForSelector('[data-gantt-conflict]', { timeout: 15000 }).catch(() => null)
    const choice2 = (await page.locator('[data-gantt-conflict]').getByRole('button', { name: 'Use mine' }).count()) > 0
    let q2 = []
    if (choice2) {
      await page.locator('[data-gantt-conflict]').getByRole('button', { name: 'Use mine' }).click()
      q2 = await waitPuts(problems, n, 2)
    }
    await page.waitForTimeout(2500)
    const dbMine = dbRow()
    let mine = {}
    try { mine = JSON.parse(q1[0].body) } catch (e) { /* the body is capped at 1200 characters */ }
    say('(a2) PUT 1:', q1[0] ? 'HTTP ' + q1[0].status : 'NONE', '| PUT 2:', q2[1] ? 'HTTP ' + q2[1].status : 'NONE', '| my drop asked for', mine.planned_start_date, '->', mine.due_date, '| DB now:', dbMine.planned_start_date, '->', dbMine.task_date)
    await lib.shot(page, 'proof-409-use-mine', 1440)
    ok.a2 = !!q1[0] && q1[0].status === 409 && choice2 && !!q2[1] && q2[1].status === 200 && !!mine.due_date && dbMine.task_date === mine.due_date && dbMine.planned_start_date === mine.planned_start_date
    await reopen()

    // (b) the server fails: 500 (answered by the harness at once)
    const b0 = dbRow()
    const xBefore = (await barBox(page)).x
    n = problems.writes.length
    const SENTENCE = 'The dates could not be saved. Please try again.'
    await page.route(SCHEDULE, (route) => (route.request().method() === 'PUT'
      ? route.fulfill({ status: 500, contentType: 'application/json', headers: cors(route), body: JSON.stringify({ status: 0, message: SENTENCE }) })
      : route.fallback()))
    await dragBar(48)
    await page.waitForSelector('[data-gantt-failure]', { timeout: 15000 }).catch(() => null)
    await page.waitForTimeout(1500)
    const xAfter = (await barBox(page)).x
    const failureText = await page.locator('[data-gantt-failure]').first().innerText().catch(() => '')
    const afterB = dbRow()
    say('(b) PUT:', putsSince(problems, n)[0] ? 'HTTP ' + putsSince(problems, n)[0].status : 'NONE', '| bar x before/after:', Math.round(xBefore), Math.round(xAfter), '| banner:', JSON.stringify(failureText.replace(/\s+/g, ' ').slice(0, 160)), '| shows the server sentence:', failureText.includes(SENTENCE), '| DB unchanged:', afterB.task_date === b0.task_date && afterB.planned_start_date === b0.planned_start_date)
    await lib.shot(page, 'proof-500-rollback', 1440)
    ok.b = Math.abs(xAfter - xBefore) < 3 && failureText.trim() !== '' && afterB.task_date === b0.task_date && afterB.planned_start_date === b0.planned_start_date
    await page.unroute(SCHEDULE)
    await reopen()

    // (c) a slow save: the answer is held 7 s
    const c0 = dbRow()
    const x0 = (await barBox(page)).x
    n = problems.writes.length
    await page.route(SCHEDULE, async (route) => {
      if (route.request().method() !== 'PUT') return route.fallback()
      const response = await route.fetch({ url: to8070(route.request().url()) })
      await new Promise((r) => setTimeout(r, 7000))
      return route.fulfill({ response })
    })
    await dragBar(48)
    await page.waitForTimeout(1500)
    const xDropped = (await barBox(page)).x
    await page.waitForTimeout(3000)
    const xMid = (await barBox(page)).x                       // still waiting for the answer
    const waitingAtMid = putsSince(problems, n).every((x) => !x.status)
    const answered = await waitPuts(problems, n, 1)
    const xAnswered = (await barBox(page)).x                  // the answer has arrived
    await page.waitForTimeout(8000)
    const xLater = (await barBox(page)).x                     // 8 s later: nothing may have put it back
    const afterC = dbRow()
    say('(c) PUT:', answered[0] ? 'HTTP ' + answered[0].status : 'NONE', '| no answer yet at the middle sample:', waitingAtMid, '| bar x start/dropped/waiting/answered/later =', [x0, xDropped, xMid, xAnswered, xLater].map(Math.round).join(' / '), '| DB:', c0.planned_start_date, '->', c0.task_date, 'became', afterC.planned_start_date, '->', afterC.task_date)
    await lib.shot(page, 'proof-slow-save', 1440)
    ok.c = waitingAtMid && !!answered[0] && answered[0].status === 200 && xDropped > x0 + 20 && Math.abs(xMid - xDropped) < 3 && Math.abs(xAnswered - xDropped) < 3 && Math.abs(xLater - xDropped) < 3 && afterC.task_date !== c0.task_date
    await page.unroute(SCHEDULE)
  } catch (error) {
    say('STOPPED:', String(error).slice(0, 500))
    try { await lib.shot(page, 'proof-failures-error', 1440) } catch (e) { /* ignore */ }
  }
  try { dbSet(BASE_DUE, BASE_START) } catch (e) { /* the sentinel task goes back to its starting dates */ }
  say('--- console errors:', JSON.stringify(problems.console.slice(0, 4)), '| BLOCKED:', JSON.stringify(problems.blocked))
  say(`RESULT  (a1) 409 Keep theirs ${ok.a1 ? 'PASS' : 'FAIL'}  (a2) 409 Use mine ${ok.a2 ? 'PASS' : 'FAIL'}  (b) failure rolls back ${ok.b ? 'PASS' : 'FAIL'}  (c) slow save stays ${ok.c ? 'PASS' : 'FAIL'}`)
  await context.close(); await browser.close()
  process.exit(ok.a1 && ok.a2 && ok.b && ok.c ? 0 : 1)
})().catch((e) => { console.error(e); process.exit(2) })
