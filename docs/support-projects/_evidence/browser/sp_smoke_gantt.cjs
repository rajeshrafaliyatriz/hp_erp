/* The first REAL-BROWSER smoke of the Support Projects screens and the Gantt (16 Dec 2026, lead). Real Chromium, real pointer events, the shared front end on 3050, my back end on 8070 (same dev database),
 * every outside host BLOCKED (sp_browser_lib.cjs), tokens never printed. Track C's group world: tenant 99605, administrator d1_admin, Support Project 52 with a due-only task and a start+due task.
 *
 *   SP_SESSION=<c2_session.json> node sp_smoke_gantt.cjs
 *
 * Steps: (1) the Support Projects list loads and shows the project; (2) its detail opens on the Timeline; (3) the Gantt draws the rows; (4) a REAL drag of the start+due bar one week-scale step to the
 * right sends one PUT with `via: gantt` and `expected`, the screen shows the new dates and the DATABASE row agrees (polled); (5) axe on the page; (6) the screenshots. Prints what it saw; exit 0 only if the
 * drag reached the database. It is a smoke, not the whole proof: it finds out whether the screens work at all.
 */
process.env.SP_SESSION = process.env.SP_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad/c2_session.json'
const { execFileSync } = require('child_process')
const lib = require('./sp_browser_lib.cjs')

const PROJECT = Number(process.env.SP_PROJECT || 52)
const TASK_RANGE = Number(process.env.SP_TASK || 6746)
const REPO = 'C:/Users/MILAN/Downloads/hp_erp'

function dbRow(id) {
  const out = execFileSync('php', [REPO + '/Docs/support-projects/_evidence/e2e/sp_task_rows.php', String(id)], { cwd: REPO, env: { ...process.env, CACHE_STORE: 'array', SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'null', MAIL_MAILER: 'array' } }).toString()
  return JSON.parse(out).tasks[String(id)]
}
const say = (...a) => console.log(...a)

;(async () => {
  const browser = await lib.launch()
  const { context, page, problems } = await lib.signedIn(browser, 'd1_admin', 1440, 900, 'Asia/Kolkata')
  let ok = false
  try {
    // 1 the list
    await lib.open(page, '/module/crm/support/projects', null)
    await page.waitForSelector('text=SP HIER B1 Support Project', { timeout: 120000 })
    say('1 LIST: the Support Projects list shows the project')
    await lib.shot(page, 'smoke-1-list', 1440)

    // 2 the detail (open by the link in the list)
    await page.click('text=SP HIER B1 Support Project')
    await page.waitForURL(new RegExp('/module/crm/support/projects/' + PROJECT), { timeout: 60000 }).catch(() => {})
    say('2 DETAIL: url =', page.url().replace(/^https?:\/\/[^/]+/, ''))
    const tabs = await page.locator('[role="tab"]').allInnerTexts().catch(() => [])
    say('  tabs:', JSON.stringify(tabs))
    if (tabs.some((t) => /timeline/i.test(t))) await page.locator('[role="tab"]', { hasText: /timeline/i }).first().click().catch(() => {})

    // 3 the Gantt
    await page.waitForSelector('[data-gantt-row]', { timeout: 120000 })
    await lib.settle(page)
    const rows = await page.locator('[data-gantt-row]').evaluateAll((els) => els.map((e) => e.getAttribute('data-gantt-row')))
    say('3 GANTT rows:', JSON.stringify(rows))
    await lib.shot(page, 'smoke-3-gantt', 1440)

    // 4 a real drag of the start+due bar
    const before = dbRow(TASK_RANGE)
    say('4 DB before:', before.planned_start_date, '->', before.task_date)
    const handle = page.locator(`[data-gantt-row="task:${TASK_RANGE}"] [data-gantt-part="move"]`).first()
    const target = (await handle.count()) ? handle : page.locator(`[data-gantt-row="task:${TASK_RANGE}"] [data-gantt-cell="shape"]`).first()
    const c = await lib.centre(target)
    const writesBefore = problems.writes.length
    await lib.drag(page, { x: c.x, y: c.y }, { x: c.x + 80, y: c.y }, 16)
    // wait for the PUT to be answered, then for the database to hold a different date (polled: one read after a response proved unreliable once)
    let after = before
    for (let i = 0; i < 40 && after.task_date === before.task_date && after.planned_start_date === before.planned_start_date; i++) { await lib.sleep(1500); after = dbRow(TASK_RANGE) }
    let put = null
    for (let i = 0; i < 30 && !(put && put.status); i++) { put = problems.writes.slice(writesBefore).find((w) => w.method === 'PUT' && /schedule/.test(w.url)); if (!(put && put.status)) await lib.sleep(500) }   // the answer can arrive after the database already shows the move
    say('  PUT:', put ? `${put.url} -> HTTP ${put.status}  body ${put.body.slice(0, 220)}` : 'NONE SENT')
    say('  DB after :', after.planned_start_date, '->', after.task_date)
    ok = !!put && put.status === 200 && (after.task_date !== before.task_date || after.planned_start_date !== before.planned_start_date)
    await lib.shot(page, 'smoke-4-after-drag', 1440)

    // 5 axe
    const axe = await lib.axe(page)
    say('5 AXE:'); for (const v of axe) say(`   ${v.id} (${v.impact}) x${v.nodes}  first: ${String(v.first).slice(0, 150)}`)
  } catch (error) {
    say('SMOKE STOPPED:', String(error).slice(0, 400))
    try { await lib.shot(page, 'smoke-error', 1440) } catch (e) { /* ignore */ }
  }
  say('--- console errors:', JSON.stringify(problems.console.slice(0, 6)))
  say('--- page errors   :', JSON.stringify(problems.page.slice(0, 4)))
  say('--- failed /api/  :', JSON.stringify(problems.requests.slice(0, 6)))
  say('--- BLOCKED outside hosts:', JSON.stringify(problems.blocked))
  say(ok ? 'SMOKE: PASS (the drag reached the database)' : 'SMOKE: FAIL')
  await context.close(); await browser.close()
  process.exit(ok ? 0 : 1)
})().catch((e) => { console.error(e); process.exit(2) })
