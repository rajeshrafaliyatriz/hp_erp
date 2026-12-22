/* CHARACTERISATION of the existing Task Calendar drag (PROMPT.md Step 1c). Real Chromium, real pointer events, the real front end and my back end on 8070 (dev database).
 *
 *   node Docs/support-projects/_evidence/browser/sp_char_calendar_drag.cjs [tzId]      (default Asia/Kolkata; also run it with America/Los_Angeles)
 *
 * For each of three seeded tasks (due only / start+due / timed) it records: the cell the pointer grabbed and dropped on, the exact write the browser sent (token redacted) and its answer,
 * the `task` row before and after (read straight from the database by sp_task_rows.php), and the events written. The result is the contract the Gantt move must match at the database
 * level. Nothing is sent to anyone: the only writes are the schedule PUTs the calendar itself makes, on throwaway sentinel tasks (organisation 99601).
 */
const lib = require('./sp_browser_lib.cjs')
const { execFileSync } = require('child_process')

const REPO = 'C:/Users/MILAN/Downloads/hp_erp'
const TZ = process.argv[2] || process.env.SP_TZ || 'Asia/Kolkata'
const MANIFEST = JSON.parse(require('fs').readFileSync(REPO + '/Docs/support-projects/_evidence/e2e/sp_sentinel_manifest.json', 'utf8'))
const IDS = process.env.SP_TASK_IDS ? process.env.SP_TASK_IDS.split(',').map(Number) : [MANIFEST.world.tasks.due_only, MANIFEST.world.tasks.start_and_due, MANIFEST.world.tasks.timed]

function rows(ids) {
  const out = execFileSync('php', [REPO + '/Docs/support-projects/_evidence/e2e/sp_task_rows.php', ids.join(',')], {
    cwd: REPO, encoding: 'utf8', env: { ...process.env, CACHE_STORE: 'array', SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'sync' },
  })
  return JSON.parse(out.slice(out.indexOf('{')))
}
const pick = (r) => r && ({ task_date: r.task_date, planned_start_date: r.planned_start_date, time_start: r.time_start, time_end: r.time_end, status: r.status, updated_at: r.updated_at, updated_by: r.updated_by })

/** The calendar day cell under a screen point (FullCalendar daygrid cells carry data-date). */
async function cellDateAt(page, x, y) {
  return page.evaluate(([px, py]) => {
    for (const c of document.querySelectorAll('.fc-daygrid-day[data-date]')) {
      const r = c.getBoundingClientRect()
      if (px >= r.left && px <= r.right && py >= r.top && py <= r.bottom) return c.getAttribute('data-date')
    }
    return null
  }, [x, y])
}

async function newWrites(problems, since, waitMs = 9000) {
  const start = Date.now()
  while (Date.now() - start < waitMs) {
    const w = problems.writes.slice(since).filter((x) => x.status)
    if (w.length) return w
    await lib.sleep(300)
  }
  return problems.writes.slice(since)
}

;(async () => {
  const result = { timezone: TZ, ran_at: new Date().toISOString(), cases: [] }
  const browser = await lib.launch()
  const { context, page, problems } = await lib.signedIn(browser, 'a_agent1', 1440, 900, TZ)
  try {
    await lib.open(page, '/module/task-management/task-calendar', '.fc-daygrid-day')
    await page.waitForSelector('.fc-event', { timeout: 60000 })
    await lib.settle(page)
    await lib.shot(page, 'calendar-before-' + TZ.replace('/', '_'), 1440)

    const cases = [
      { key: 'due_only', id: IDS[0], title: 'SP CHAR due only', dropOnto: '2026-12-22', note: 'a task with only a due date, dragged to another day' },
      { key: 'start_and_due', id: IDS[1], title: 'SP CHAR start and due', dropOnto: '2026-12-24', note: 'a task with start 16 Dec and due 18 Dec, grabbed on its middle day' },
      { key: 'timed', id: IDS[2], title: 'SP CHAR timed', dropOnto: '2026-12-21', note: 'a task with 10:00-11:00, dragged in the month grid' },
    ]
    for (const c of cases) {
      const before = rows([c.id])
      const loc = page.locator('.fc-event', { hasText: c.title }).first()
      const entry = { key: c.key, task_id: c.id, note: c.note, db_before: pick(before.tasks[String(c.id)]), events_before: before.events.length }
      if (!(await loc.count())) { entry.error = 'event not found on the calendar'; result.cases.push(entry); continue }
      await loc.scrollIntoViewIfNeeded()
      const from = await lib.centre(loc)
      entry.grabbed_cell = await cellDateAt(page, from.x, from.y)
      const target = page.locator(`.fc-daygrid-day[data-date="${c.dropOnto}"]`).first()
      const to = await lib.centre(target)
      const since = problems.writes.length
      const callsSince = problems.calls.length
      const dropAt = Date.now()
      await lib.drag(page, from, to)
      const writes = await newWrites(problems, since)
      entry.ms_from_drop_to_response = Date.now() - dropAt
      await lib.settle(page)
      // The database is polled until the new due date shows (or 8 s): the first read right after the response once saw the OLD row (observed 15 Dec), so one read proves nothing.
      let after = rows([c.id]); entry.db_reads = [{ at_ms: Date.now() - dropAt, due: after.tasks[String(c.id)].task_date }]
      for (let i = 0; i < 8 && after.tasks[String(c.id)].task_date !== (writes[0] && JSON.parse((writes[0].body || '{}').replace(/"token":"\*\*\*"/, '"token":"x"')).due_date); i++) { await lib.sleep(1000); after = rows([c.id]); entry.db_reads.push({ at_ms: Date.now() - dropAt, due: after.tasks[String(c.id)].task_date }) }
      entry.dropped_cell = c.dropOnto
      entry.writes = writes
      entry.db_after = pick(after.tasks[String(c.id)])
      entry.events_after = after.events.length
      entry.newest_event = after.events[0] || null
      const where = () => page.locator('.fc-event', { hasText: c.title }).first().evaluate((el) => { const cell = el.closest('[data-date]'); return cell ? cell.getAttribute('data-date') : null }).catch(() => null)
      entry.screen_after = await where()
      await lib.sleep(3000)
      entry.screen_after_3s = await where()
      entry.get_calls_after_drop = problems.calls.slice(callsSince).filter((x) => x.startsWith('GET ')).map((x) => x.split('?')[0])
      await lib.shot(page, 'calendar-after-' + c.key + '-' + TZ.replace('/', '_'), 1440)
      result.cases.push(entry)
    }

    // RESIZE: the multi-day task's right edge two cells to the right.
    const loc = page.locator('.fc-event', { hasText: 'SP CHAR start and due' }).first()
    const entry = { key: 'resize_end', task_id: IDS[1], note: 'drag the right edge of the start+due task two days later', db_before: pick(rows([IDS[1]]).tasks[String(IDS[1])]) }
    if (await loc.count()) {
      await loc.hover()
      const handle = loc.locator('.fc-event-resizer-end').first()
      if (await handle.count()) {
        const h = await lib.centre(handle)
        const hb = h.box
        const since = problems.writes.length
        await lib.drag(page, { x: h.x, y: h.y }, { x: h.x + 2 * 150, y: h.y })
        const writes = await newWrites(problems, since)
        await lib.settle(page)
        entry.writes = writes
        entry.db_after = pick(rows([IDS[1]]).tasks[String(IDS[1])])
        entry.handle_size = { w: Math.round(hb.width), h: Math.round(hb.height) }
      } else { entry.error = 'no resize handle present on the event (resizing not enabled for it)' }
    } else { entry.error = 'event not found' }
    result.cases.push(entry)
  } catch (e) {
    result.fatal = String(e && e.stack || e).slice(0, 800)
  } finally {
    result.console_errors = problems.console.slice(0, 10)
    result.page_errors = problems.page.slice(0, 10)
    result.failed_requests = problems.requests.slice(0, 10)
    result.api_calls_seen = problems.calls.length
    await browser.close()
  }
  const file = __dirname + '/calendar_drag_characterisation-' + TZ.replace('/', '_') + '.json'
  require('fs').writeFileSync(file, JSON.stringify(result, null, 2))
  console.log(JSON.stringify(result.cases.map((c) => ({ key: c.key, grabbed: c.grabbed_cell, dropped: c.dropped_cell, before: c.db_before, after: c.db_after, put: (c.writes || []).map((w) => w.method + ' ' + w.url.split('?')[0] + ' ' + w.status), error: c.error })), null, 1))
  console.log('fatal:', result.fatal || 'none', '| console errors:', result.console_errors.length, '| written to', file)
})()
