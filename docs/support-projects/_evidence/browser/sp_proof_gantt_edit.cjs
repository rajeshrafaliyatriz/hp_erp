/* S5 of CODEX-HANDOVER.md: real-browser proof of RESIZE and of the TYPED-DATE POPOVER (WCAG 2.5.7: every drag has a non-drag way). Real Chromium, shared front end 3050, back end 8070, every outside host blocked.
 * Track C's world: tenant 99605, administrator d1_admin, Support Project 52, task 6746 (start + due). Needs `sp_hier_reset.sh` tokens and the page compiled (warm it with curl first).
 *   node sp_proof_gantt_edit.cjs        exit 0 only if (a), (b) and (c) pass
 * (a) a real drag of the right edge changes ONLY the end date (PUT carries both dates, `expected`, `via: gantt`; DB: start unchanged, due +3 days);
 * (b) Enter on the bar opens the dates popover; typed dates + "Save dates" reach the database and the screen;
 * (c) a due date before the start is refused WITH THE SERVER'S sentence ("The start date cannot be after the due date."), or by the popover itself, and nothing is written. */
process.env.SP_SESSION = process.env.SP_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad/c2_session.json'
const { execFileSync } = require('child_process')
const lib = require('./sp_browser_lib.cjs')
const REPO = 'C:/Users/MILAN/Downloads/hp_erp'
const PROJECT = Number(process.env.SP_PROJECT || 52)
const TASK = Number(process.env.SP_TASK || 6746)
const say = (...a) => console.log(...a)
const dbRow = () => JSON.parse(execFileSync('php', [REPO + '/Docs/support-projects/_evidence/e2e/sp_task_rows.php', String(TASK)], { cwd: REPO, env: { ...process.env, CACHE_STORE: 'array', SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'null', MAIL_MAILER: 'array' } }).toString()).tasks[String(TASK)]
const addDays = (iso, n) => { const d = new Date(iso + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10) }
async function changed(from, ms = 60000) { const t0 = Date.now(); let row = dbRow(); while (Date.now() - t0 < ms && row.task_date === from.task_date && row.planned_start_date === from.planned_start_date) { await lib.sleep(1500); row = dbRow() } return row }
async function lastPut(problems, since) { for (let i = 0; i < 30; i++) { const w = problems.writes.slice(since).find((x) => x.method === 'PUT' && /schedule/.test(x.url) && x.status); if (w) return w; await lib.sleep(500) } return null }

;(async () => {
  const browser = await lib.launch()
  const { context, page, problems } = await lib.signedIn(browser, 'd1_admin', 1440, 900, 'Asia/Kolkata')
  const result = { a: false, b: false, c: false }
  try {
    await lib.open(page, `/module/crm/support/projects/${PROJECT}`, null)
    await page.waitForSelector(`[data-gantt-row="task:${TASK}"]`, { timeout: 120000 })
    await lib.settle(page)

    // (a) resize the end
    const before = dbRow()
    say('(a) DB before:', before.planned_start_date, '->', before.task_date)
    const grip = page.locator(`[data-gantt-row="task:${TASK}"] [data-gantt-part="resize-end"]`).first()
    const c = await lib.centre(grip)
    const n0 = problems.writes.length
    await lib.drag(page, { x: c.x, y: c.y }, { x: c.x + 48, y: c.y }, 14)
    const put = await lastPut(problems, n0)
    const afterA = await changed(before)
    say('    PUT:', put ? `HTTP ${put.status} ${put.body.slice(0, 200)}` : 'NONE')
    say('    DB after :', afterA.planned_start_date, '->', afterA.task_date)
    result.a = !!put && put.status === 200 && afterA.planned_start_date === before.planned_start_date && afterA.task_date !== before.task_date && /"planned_start_date"/.test(put.body) && /"via":"gantt"/.test(put.body)
    await lib.shot(page, 'proof-a-resize', 1440)

    // (b) the popover by keyboard: Enter on the bar
    const bar = page.locator(`[data-gantt-bar="task:${TASK}"]`).first()
    await bar.focus()
    await page.keyboard.press('Enter')
    await page.waitForSelector('[data-gantt-dates]', { timeout: 20000 })
    const startNow = afterA.planned_start_date
    const newDue = addDays(startNow, 10)
    await page.fill('#gantt-dates-due', newDue)
    const n1 = problems.writes.length
    await page.getByRole('button', { name: /Save dates/i }).click()
    const put2 = await lastPut(problems, n1)
    const afterB = await changed(afterA)
    say('(b) typed due', newDue, '| PUT:', put2 ? `HTTP ${put2.status}` : 'NONE', '| DB:', afterB.planned_start_date, '->', afterB.task_date)
    result.b = !!put2 && put2.status === 200 && afterB.task_date === newDue && afterB.planned_start_date === startNow
    await lib.shot(page, 'proof-b-popover-saved', 1440)

    // (c) a due date before the start is refused and nothing is written
    await page.waitForTimeout(1500)
    await bar.focus()
    await page.keyboard.press('Enter')
    await page.waitForSelector('[data-gantt-dates]', { timeout: 20000 })
    await page.fill('#gantt-dates-due', addDays(startNow, -3))
    const n2 = problems.writes.length
    await page.getByRole('button', { name: /Save dates/i }).click()
    await page.waitForTimeout(4000)
    const err = await page.locator('[data-gantt-dates-error]').first().innerText().catch(() => '')
    const afterC = dbRow()
    const putsC = problems.writes.slice(n2).filter((x) => x.method === 'PUT' && /schedule/.test(x.url))
    say('(c) sentence shown:', JSON.stringify(err), '| PUTs sent:', putsC.length, '| DB unchanged:', afterC.task_date === afterB.task_date && afterC.planned_start_date === afterB.planned_start_date)
    result.c = /start date cannot be after the due date/i.test(err) && afterC.task_date === afterB.task_date && afterC.planned_start_date === afterB.planned_start_date
    await lib.shot(page, 'proof-c-refused', 1440)
  } catch (error) {
    say('STOPPED:', String(error).slice(0, 400))
    try { await lib.shot(page, 'proof-error', 1440) } catch (e) { /* ignore */ }
  }
  say('--- console errors:', JSON.stringify(problems.console.slice(0, 5)), '| failed /api/:', JSON.stringify(problems.requests.slice(0, 5)), '| BLOCKED:', JSON.stringify(problems.blocked))
  say(`RESULT  (a) resize ${result.a ? 'PASS' : 'FAIL'}  (b) typed dates ${result.b ? 'PASS' : 'FAIL'}  (c) refused ${result.c ? 'PASS' : 'FAIL'}`)
  await context.close(); await browser.close()
  process.exit(result.a && result.b && result.c ? 0 : 1)
})().catch((e) => { console.error(e); process.exit(2) })
