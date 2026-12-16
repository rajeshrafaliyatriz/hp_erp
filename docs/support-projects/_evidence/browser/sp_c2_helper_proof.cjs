/* PROOF RUN of the Track C browser helpers (sp_browser_lib2.cjs), 15 Dec 2026. Every check can FAIL; the process exits 1 if any does, and every result is written to
 * Docs/support-projects/_evidence/harness/c3_proof_results.json.
 *
 *   node Docs/support-projects/_evidence/browser/sp_c2_helper_proof.cjs [--only=pure|synthetic|calendar]
 *
 * pure       the arithmetic (percentile, WCAG 2.5.8 geometry, file names) with known numbers; no browser.
 * synthetic  headless Chromium on small pages made here (no server), each with a CONTROL that must come out the other way: a page that ignores a second finger vs one that does not, an image without alt text
 *            vs a clean page, a main thread blocked for 150 ms vs an idle one, a widget that moves with the keys vs one that ignores them, a lone 10 px button vs two next to each other.
 * calendar   the EXISTING Task Calendar (/module/task-management/task-calendar), real front end on 3050 -> MY back end on 8072 -> the dev database, signed in as MY shape-D persona d1_agent1 (tenant 99605):
 *            a due-only task dragged to another day and confirmed by pollDb; the same drag with a pointercancel; the frame times of the drag; an axe run; the drag in Asia/Kolkata and America/Los_Angeles;
 *            target sizes; the keyboard. The only writes are the schedule PUTs the calendar itself makes, on sentinel tasks of tenant 99605 (reset first with sp_c2_set_dates.php).
 *            (The brief names the lead's sentinel A session; the permission system refused my use of the lead's token file, so MY OWN personas stand in. See the work log.)
 */
const lib = require('./sp_browser_lib2.cjs')
const assert = require('assert')
const { execFileSync } = require('child_process')

const REPO = lib.REPO
const OUT = REPO + '/Docs/support-projects/_evidence/harness'
const MANIFEST = JSON.parse(lib.fs.readFileSync(REPO + '/Docs/support-projects/_evidence/e2e/sp_hier_manifest.json', 'utf8'))
const TASKS = MANIFEST.world.b1.tasks            // { due_only, start_and_due, timed } of tenant 99605
const WHO = 'd1_agent1'                          // the assignee of those tasks (employee profile of branch 1)
const only = (process.argv.find((a) => a.startsWith('--only=')) || '').slice(7)
const match = (process.argv.find((a) => a.startsWith('--match=')) || '').slice(8)   // run only the checks whose name contains this text
const results = []
const observations = {}

async function check(name, fn) {
  if (match && !name.includes(match)) return
  const t0 = Date.now()
  try {
    const detail = await fn()
    results.push({ name, ok: true, ms: Date.now() - t0, detail })
    console.log('PASS  ' + name)
  } catch (e) {
    results.push({ name, ok: false, ms: Date.now() - t0, error: String(e && e.message || e).slice(0, 700) })
    console.log('FAIL  ' + name + '  -  ' + String(e && e.message || e).slice(0, 220))
  }
}
const setDates = (id, due, start, time) => JSON.parse(execFileSync('php', [REPO + '/Docs/support-projects/_evidence/e2e/sp_c2_set_dates.php', String(id), due, start || 'null'].concat(time ? ['--time=' + time] : []),
  { cwd: REPO, encoding: 'utf8', env: { ...process.env, CACHE_STORE: 'array', SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'sync' } }))
const resetTasks = () => { setDates(TASKS.due_only, '2026-12-18', 'null'); setDates(TASKS.start_and_due, '2026-12-18', '2026-12-16'); setDates(TASKS.timed, '2026-12-17', 'null', '10:00:00-11:00:00') }

// ------------------------------------------------------------------------------------------------------- pure
async function pure() {
  await check('percentile: nearest rank on known arrays', () => {
    assert.strictEqual(lib.percentile([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], 50), 5)
    assert.strictEqual(lib.percentile([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], 95), 10)
    assert.strictEqual(lib.percentile([16, 16, 17, 17, 100], 50), 17)
    assert.strictEqual(lib.percentile([16, 16, 17, 17, 100], 95), 100)
    assert.strictEqual(lib.percentile([], 50), null)
    return 'p50/p95 of 1..10 = 5/10; of [16,16,17,17,100] = 17/100'
  })
  await check('frameStats: counts the slow frames', () => {
    const s = lib.frameStats([16.7, 16.7, 16.6, 60, 120])
    assert.strictEqual(s.over50ms, 2); assert.strictEqual(s.over100ms, 1); assert.strictEqual(s.max, 120); assert.strictEqual(s.frames, 6)
    return s
  })
  await check('shotName: stable, sanitised, ordered; refuses a missing scenario', () => {
    assert.strictEqual(lib.shotName({ scenario: 'Calendar drag', who: 'd1_agent1', step: 3, tz: 'Asia/Kolkata', width: 1440 }), 'c2-calendar-drag-d1-agent1-03-IST-1440.png')
    assert.strictEqual(lib.shotName({ scenario: 'x', tz: 'America/Los_Angeles', width: 390 }), 'c2-x-LA-390.png')
    assert.strictEqual(lib.shotName({ scenario: 'a/b ../c', step: 'after drop' }), 'c2-a-b-c-after-drop.png')
    assert.notStrictEqual(lib.shotName({ scenario: 'a', step: 1 }), lib.shotName({ scenario: 'a', step: 2 }))
    assert.throws(() => lib.shotName({ who: 'x' }), /scenario/)
    return 'ok'
  })
  await check('targetSizeVerdicts: WCAG 2.5.8 geometry with known numbers', () => {
    const R = (id, l, t, w, h, extra = {}) => ({ id, left: l, top: t, right: l + w, bottom: t + h, ...extra })
    const v = Object.fromEntries(lib.targetSizeVerdicts([R('A', 20, 20, 30, 30), R('B', 200, 20, 10, 10), R('C1', 400, 20, 10, 10), R('C2', 412, 20, 10, 10), R('D', 600, 20, 20, 20), R('big', 621, 20, 40, 40), R('E', 800, 20, 40, 12, { inline: true })]).map((x) => [x.id, x]))
    assert.strictEqual(v.A.undersized, false)
    assert.deepStrictEqual([v.B.undersized, v.B.flagged], [true, false])            // alone: the spacing exception applies
    assert.deepStrictEqual([v.C1.flagged, v.C2.flagged], [true, true])              // two small targets within 24 px of each other
    assert.strictEqual(v.D.flagged, true)                                           // 1 px from a large target
    assert.deepStrictEqual([v.E.undersized, v.E.flagged], [true, false])            // an inline link in a sentence is exempt
    assert.strictEqual(v.big.undersized, false)
    return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, x.flagged ? 'FLAGGED' : x.undersized ? 'small, exempt' : 'ok']))
  })
}

// ------------------------------------------------------------------------------------------------------- synthetic pages
const DRAG_HTML = `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>drag</title><style>body{margin:0;font:14px sans-serif;touch-action:none}#target{position:absolute;left:640px;top:100px;width:120px;height:80px;border:2px dashed #888}
#box{position:absolute;left:40px;top:120px;width:60px;height:40px;background:#357;color:#fff;touch-action:none}</style></head><body><div id="target">drop here</div><div id="box" data-state="idle">bar</div>
<script>const box=document.getElementById('box');let drag=null;const naive=false;
box.addEventListener('pointerdown',e=>{if(drag&&!naive)return;if(!drag){drag={id:e.pointerId,ox:e.clientX-box.offsetLeft,left:box.offsetLeft};box.setPointerCapture(e.pointerId);box.dataset.state='dragging'}});
window.addEventListener('pointermove',e=>{if(!drag)return;if(!naive&&e.pointerId!==drag.id)return;box.style.left=(e.clientX-drag.ox)+'px'});
const end=(e,how)=>{if(!drag)return;if(!naive&&e.pointerId!==drag.id)return;if(how==='up'){box.dataset.state='dropped';box.dataset.left=box.offsetLeft}else{box.style.left=drag.left+'px';box.dataset.state='cancelled'}drag=null};
window.addEventListener('pointerup',e=>end(e,'up'));window.addEventListener('pointercancel',e=>end(e,'cancel'));
window.addEventListener('keydown',e=>{if(e.key==='Escape'&&drag){box.style.left=drag.left+'px';box.dataset.state='cancelled';drag=null}});</script></body></html>`
const KEY_HTML = `<!doctype html><html lang="en"><head><title>keys</title></head><body><div id="live" aria-live="polite"></div>
<div id="bar" tabindex="0" role="slider" aria-label="Move task" aria-valuenow="0" style="position:absolute;left:10px;top:50px;width:80px;height:30px;background:#357"></div>
<script>const bar=document.getElementById('bar');let x=10;bar.addEventListener('keydown',e=>{const step=e.shiftKey?50:10;if(e.key==='ArrowRight')x+=step;else if(e.key==='ArrowLeft')x-=step;else return;e.preventDefault();bar.style.left=x+'px';bar.setAttribute('aria-valuenow',String(x-10));document.getElementById('live').textContent='moved to '+(x-10)})</script></body></html>`
const SIZE_HTML = `<!doctype html><html lang="en"><head><title>sizes</title><style>button{position:absolute;padding:0;border:0;background:#357}p{position:absolute;left:800px;top:20px;font-size:10px;width:200px}</style></head><body>
<button id="A" style="left:20px;top:20px;width:30px;height:30px" aria-label="A"></button><button id="B" style="left:200px;top:20px;width:10px;height:10px" aria-label="B"></button>
<button id="C1" style="left:400px;top:20px;width:10px;height:10px" aria-label="C1"></button><button id="C2" style="left:412px;top:20px;width:10px;height:10px" aria-label="C2"></button>
<button id="D" style="left:600px;top:20px;width:20px;height:20px" aria-label="D"></button><button id="big" style="left:621px;top:20px;width:40px;height:40px" aria-label="big"></button>
<p>Read the <a href="#" id="E">release notes</a> now.</p></body></html>`
const AXE_BAD = `<!doctype html><html><body><img src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7"><button></button></body></html>`
const AXE_GOOD = `<!doctype html><html lang="en"><head><title>ok</title></head><body><main><h1>Hello</h1><button>Go</button></main></body></html>`

async function synthetic() {
  const browser = await lib.launch()
  const ctx = await browser.newContext({ viewport: { width: 1000, height: 400 } })
  const page = await ctx.newPage()
  try {
    // ---- axe
    await check('axeSummary finds an image without alt, a nameless button, a missing lang and title (control: a clean page has none)', async () => {
      await page.setContent(AXE_BAD)
      const bad = await lib.axeSummary(page)
      for (const id of ['image-alt', 'button-name', 'html-has-lang', 'document-title']) assert.ok(bad.byId[id], 'axe did not report ' + id + ': ' + Object.keys(bad.byId))
      assert.ok(bad.byImpact.critical >= 2, 'critical nodes: ' + bad.byImpact.critical)
      await page.setContent(AXE_GOOD)
      const good = await lib.axeSummary(page)
      assert.strictEqual(good.total, 0, 'the clean page reported ' + JSON.stringify(good.byId))
      return { bad: { total: bad.total, byImpact: bad.byImpact, ids: Object.keys(bad.byId), first: bad.violations[0] }, good: { total: good.total, passes: good.passes } }
    })
    // ---- target sizes
    await check('targetSizes flags exactly C1, C2 and D (lone B and the inline link E are exempt, A is large)', async () => {
      await page.setContent(SIZE_HTML)
      const r = await lib.targetSizes(page, 'button, a')
      const flagged = r.flagged.map((f) => /#(\w+)/.exec(f.target)[1]).sort()
      assert.deepStrictEqual(flagged, ['C1', 'C2', 'D'], 'flagged: ' + JSON.stringify(flagged))
      const exempt = r.undersizedButExempt.map((f) => /#(\w+)/.exec(f.target)[1]).sort()
      assert.deepStrictEqual(exempt, ['B', 'E'], 'exempt: ' + JSON.stringify(exempt))
      return { checked: r.checked, undersized: r.undersized, flagged, exempt }
    })
    // ---- frame times
    await check('frameTimes: an idle page runs about 60 fps; a main thread blocked for 150 ms every 400 ms shows up as max >= 100 ms', async () => {
      await page.setContent('<!doctype html><html lang="en"><head><title>idle</title></head><body>idle</body></html>')
      const idle = await lib.frameTimes(page, 1500)
      assert.ok(idle.frames >= 30, 'idle frames ' + idle.frames)
      assert.ok(idle.p50 > 8 && idle.p50 < 20, 'idle p50 ' + idle.p50)
      assert.ok(idle.max < 100, 'idle max ' + idle.max)
      await page.setContent('<!doctype html><html lang="en"><head><title>jank</title></head><body>jank<script>setInterval(()=>{const t=performance.now();while(performance.now()-t<150);},400)</script></body></html>')
      const jank = await lib.frameTimes(page, 2500)
      assert.ok(jank.max >= 100, 'jank max ' + jank.max)   // a 150 ms block: the rAF timestamps (frame start times) show 120-150 ms
      assert.ok(jank.over100ms >= 1, 'over100ms ' + jank.over100ms)
      assert.ok(jank.longTasks.count >= 1, 'long tasks ' + jank.longTasks.count)
      return { idle, jank }
    })
    // ---- keyboard
    await check('keyboardMove: three keys move a widget 70 px and say so (control: a key it ignores moves nothing)', async () => {
      await page.setContent(KEY_HTML)
      const r = await lib.keyboardMove(page, '#bar', 'ArrowRight ArrowRight Shift+ArrowRight')
      assert.strictEqual(r.moved.dx, 70); assert.strictEqual(r.after.aria['aria-valuenow'], '70'); assert.ok(/moved to 70/.test(r.liveAfter), r.liveAfter)
      assert.strictEqual(r.keydown.n, 4); assert.strictEqual(r.keydown.prevented, 3)   // ArrowRight, ArrowRight, Shift (not handled), ArrowRight
      await page.setContent(KEY_HTML)
      const none = await lib.keyboardMove(page, '#bar', ['ArrowUp', 'ArrowUp'])
      assert.deepStrictEqual([none.moved.dx, none.moved.dy], [0, 0]); assert.strictEqual(none.keydown.n, 2); assert.strictEqual(none.keydown.prevented, 0)
      return { moved: r.moved, aria: r.after.aria, live: r.liveAfter, ignoredKeys: { moved: none.moved, keydown: none.keydown } }
    })
    // ---- the drag variants
    const dragCase = async (name, opts, hash, assertFn) => check(name, async () => {
      await page.goto('about:blank')
      await page.setContent(hash ? DRAG_HTML.replace('const naive=false;', 'const naive=true;') : DRAG_HTML)
      await page.evaluate(() => { document.getElementById('box').style.left = '40px' })
      const r = await lib.dragBetween(page, '#box', '#target', opts)
      const box = await page.evaluate(() => ({ state: document.getElementById('box').dataset.state, left: Number(document.getElementById('box').dataset.left || document.getElementById('box').offsetLeft) }))
      await assertFn(r, box)
      return { counts: r.events.counts, untrusted: r.events.untrusted, pointerIds: r.events.pointerIds, box, notes: r.notes, ms: r.durationMs }
    })
    await dragCase('dragBetween mouse: real, trusted pointerdown / pointermove / pointerup; the bar is dropped on the target', { steps: 14 }, false, (r, box) => {
      assert.strictEqual(box.state, 'dropped'); assert.ok(Math.abs(box.left - 670) <= 3, 'left ' + box.left)
      assert.strictEqual(r.events.counts.pointerdown, 1); assert.strictEqual(r.events.counts.pointerup, 1); assert.ok(r.events.counts.pointermove >= 14, 'moves ' + r.events.counts.pointermove)
      assert.deepStrictEqual(r.events.untrusted, {})
    })
    await dragCase('dragBetween touch (DevTools protocol): real touch becomes trusted pointer events (pointerType touch); dropped on the target', { pointer: 'touch', steps: 14 }, false, (r, box) => {
      assert.strictEqual(box.state, 'dropped'); assert.ok(Math.abs(box.left - 670) <= 3, 'left ' + box.left)
      assert.ok(r.events.counts.pointerdown >= 1 && r.events.counts.pointerup >= 1); assert.deepStrictEqual(r.events.untrusted, {})
      assert.ok(r.events.sequence.some((e) => e.type === 'pointerdown' && e.pt === 'touch'), 'no touch pointerdown seen')
    })
    await dragCase('pointercancel (touch): a REAL touchcancel gives a TRUSTED pointercancel; the page reverts and does not drop', { pointer: 'touch', variant: 'cancel', steps: 14 }, false, (r, box) => {
      assert.strictEqual(box.state, 'cancelled'); assert.ok(box.left <= 45, 'left ' + box.left)
      assert.strictEqual(r.events.counts.pointercancel, 1); assert.strictEqual(r.events.untrusted.pointercancel, undefined, 'the pointercancel was synthetic')
    })
    await dragCase('pointercancel (mouse): a synthetic pointercancel is delivered (reported as untrusted); the page reverts', { variant: 'cancel', steps: 14 }, false, (r, box) => {
      assert.strictEqual(box.state, 'cancelled'); assert.strictEqual(r.events.counts.pointercancel, 1); assert.strictEqual(r.events.untrusted.pointercancel, 1)
    })
    await dragCase('second pointer (tap) during a touch drag: the page sees two pointer ids; a page that checks pointerId still drops on the target', { pointer: 'touch', variant: 'second-pointer', secondMode: 'tap', steps: 14 }, false, (r, box) => {
      assert.ok(r.events.pointerIds.length >= 2, 'pointer ids ' + JSON.stringify(r.events.pointerIds))
      assert.strictEqual(box.state, 'dropped'); assert.ok(Math.abs(box.left - 670) <= 3, 'left ' + box.left)
    })
    await dragCase('CONTROL: the same second pointer breaks a page that does NOT check pointerId (the drop happens early, far from the target)', { pointer: 'touch', variant: 'second-pointer', secondMode: 'tap', steps: 14 }, true, (r, box) => {
      assert.ok(r.events.pointerIds.length >= 2); assert.strictEqual(box.state, 'dropped'); assert.ok(box.left < 600, 'the naive page should have dropped early, left ' + box.left)
    })
    await dragCase('Escape mid-drag: the page cancels (no drop)', { variant: 'escape', steps: 14 }, false, (r, box) => {
      assert.strictEqual(box.state, 'cancelled'); assert.ok((r.events.counts.keydown || 0) >= 1)
    })
    await check('dragBetween refuses what cannot be done: a second pointer with a mouse, a missing element', async () => {
      await page.setContent(DRAG_HTML)
      await assert.rejects(() => lib.dragBetween(page, '#box', '#target', { variant: 'second-pointer' }), /touch/)
      await assert.rejects(() => lib.dragBetween(page, '#nope', '#target'), /does not exist/)
      return 'both refused'
    })
    // ---- networkLog on a page that calls fetch
    await check('networkLog records a write with method, path, status, ms and a redacted body (token never stored)', async () => {
      await ctx.route('http://sp-test.local/**', (route) => (route.request().url().includes('/api/echo')
        ? route.fulfill({ status: 201, contentType: 'application/json', body: '{"status":1,"token":"SECRETVALUE"}' })
        : route.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><html lang="en"><head><title>x</title></head><body>x</body></html>' })))
      await page.goto('http://sp-test.local/')
      const net = lib.networkLog(page)
      await page.evaluate(() => fetch('/api/echo?x=1', { method: 'PUT', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ due_date: '2026-12-22', token: 'SECRETVALUE' }) }))
      const w = await net.waitForWrite('/api/echo', 8000)
      assert.ok(w, 'no write recorded'); assert.strictEqual(w.method, 'PUT'); assert.strictEqual(w.status, 201); assert.strictEqual(w.path, '/api/echo')
      assert.ok(!JSON.stringify(net.entries).includes('SECRETVALUE'), 'a token leaked into the log')
      assert.ok(/due_date/.test(w.body)); net.stop()
      return { entry: { method: w.method, path: w.path, status: w.status, ms: w.ms, body: w.body, response: w.response }, summary: net.summary() }
    })
  } finally {
    await ctx.close()
    await browser.close()
  }
}

// ------------------------------------------------------------------------------------------------------- the real Task Calendar
const eventLoc = (page, title) => page.locator('.fc-event', { hasText: title }).first()
const cellDate = (page, title) => eventLoc(page, title).evaluate((el) => { const c = el.closest('[data-date]'); return c ? c.getAttribute('data-date') : null }).catch(() => null)
async function openCalendar(page) {
  await lib.open(page, '/module/task-management/task-calendar', '.fc-daygrid-day')
  await page.waitForSelector('.fc-event', { timeout: 60000 })
  await lib.settle(page)
}

async function calendar() {
  resetTasks()
  const browser = await lib.launch()
  const T_DUE = 'SP HIER B1 due only'
  const target = (d) => `.fc-daygrid-day[data-date="${d}"]`
  try {
    const A = await lib.signedIn2(browser, WHO, { timezoneId: 'Asia/Kolkata' })
    const { page, net } = A
    await openCalendar(page)
    await lib.shot2(page, { scenario: 'calendar-before', who: WHO, tz: 'Asia/Kolkata' })

    await check('pollDb + dragBetween + networkLog + frameSampler: the due-only task dragged 18 -> 22 Dec is stored as 22 Dec (polled) and the PUT carries a date-only string; where the SCREEN puts the event is recorded', async () => {
      await net.idle()
      const run = await lib.withoutReload(A, async () => {
        const mark = net.mark()
        const sampler = await lib.frameSampler(page)
        const r = await lib.dragBetween(page, eventLoc(page, T_DUE), target('2026-12-22'))
        const frames = await sampler.stop()
        const screenAtDrop = await cellDate(page, T_DUE)
        const w = await net.waitForWrite('/schedule', 90000, mark)
        assert.ok(w, 'the calendar sent no schedule write'); assert.strictEqual(w.status, 200, 'status ' + w.status)
        const body = JSON.parse(w.body.replace(/"token":"\*\*\*"/, '"token":"x"'))
        assert.strictEqual(body.due_date, '2026-12-22'); assert.ok(/^\d{4}-\d{2}-\d{2}$/.test(body.due_date), 'not a date-only string')
        const polled = await lib.pollDb(TASKS.due_only, { task_date: '2026-12-22' }, 90000)
        const screenAfterAnswer = await cellDate(page, T_DUE)
        await lib.sleep(3000)
        return { w, body, r, frames, polled, screen: { right_after_drop: screenAtDrop, right_after_answer: screenAfterAnswer, three_s_later: await cellDate(page, T_DUE) } }
      }, { reset: async () => { setDates(TASKS.due_only, '2026-12-18', 'null'); await page.reload({ waitUntil: 'domcontentloaded' }); await openCalendar(page); await net.idle() } })
      const x = run.result
      observations.drag_frames = x.frames
      observations.drag_events = x.r.events.counts
      observations.screen_after_save = { database: x.polled.rows.tasks[String(TASKS.due_only)].task_date, screen: x.screen, put_ms: x.w.ms, note: 'PRODUCT observation about the existing Task Calendar, not a helper assertion: when the save is slow the event can sit on its OLD day on screen although the database holds the new one (SP-29)' }
      return { attempt: run.attempt, contaminated_attempts: run.contaminatedAttempts, put: { path: x.w.path, status: x.w.status, body: { ...x.body, token: undefined }, ms_to_answer: x.w.ms }, db_reads: x.polled.attempts, db_ms: x.polled.elapsedMs,
        db_after: x.polled.rows.tasks[String(TASKS.due_only)].task_date, screen: x.screen, events_seen: x.r.events.counts, frames: x.frames }
    })
    await check('CONTROL pollDb: a predicate that cannot hold THROWS after the timeout (and says what it saw)', async () => {
      let err = null
      try { await lib.pollDb(TASKS.due_only, { task_date: '1999-01-01' }, 4000) } catch (e) { err = e }
      assert.ok(err, 'pollDb did not throw'); assert.ok(/did not hold/.test(err.message)); assert.ok(err.history.length >= 2)
      const soft = await lib.pollDb(TASKS.due_only, { task_date: '1999-01-01' }, 2500, { throw: false })
      assert.strictEqual(soft.ok, false)
      return { message: err.message.slice(0, 200), reads: err.history.length }
    })
    await check('axeSummary on the live Task Calendar (a finding, not a pass/fail: it must run and say where)', async () => {
      const a = await lib.axeSummary(page)
      assert.ok(a.passes > 0 && Array.isArray(a.violations))
      observations.axe = { total: a.total, nodes: a.nodes, byImpact: a.byImpact, ids: Object.fromEntries(Object.entries(a.byId).map(([k, v]) => [k, `${v.impact} x${v.nodes} @ ${v.firstTarget}`])) }
      return observations.axe
    })
    await check('targetSizes on the live Task Calendar (a finding): which controls are under 24 x 24 CSS px', async () => {
      const t = await lib.targetSizes(page, '.fc-button, .fc-event, .fc-daygrid-day-number, .fc-col-header-cell-cushion, button, a, [role="button"]')
      assert.ok(t.checked > 10, 'checked ' + t.checked)
      observations.target_sizes = { checked: t.checked, undersized: t.undersized, flagged: t.flaggedCount, first: t.flagged.slice(0, 8) }
      return observations.target_sizes
    })
    await check('keyboardMove on the live Task Calendar: focus the event, press ArrowRight twice: nothing moves and nothing is written (the Calendar has no keyboard move)', async () => {
      const mark = net.mark()
      const before = (await lib.pollDb(TASKS.due_only, () => true, 5000)).rows.tasks[String(TASKS.due_only)].task_date
      const r = await lib.keyboardMove(page, eventLoc(page, T_DUE), 'ArrowRight ArrowRight')
      await lib.sleep(2500)
      assert.strictEqual(net.writes(mark).length, 0, 'a write was sent: ' + JSON.stringify(net.writes(mark).map((w) => w.path)))
      await lib.stays(TASKS.due_only, { task_date: before }, 4000)
      observations.keyboard_calendar = { moved: r.moved, focusAfter: r.focusAfter, keydown: r.keydown }
      return { before, moved: r.moved, focusAfter: r.focusAfter, keydown: r.keydown, writes: 0 }
    })

    // ---- pointercancel on the calendar (an observation: what does FullCalendar do?)
    for (const [label, opts] of [['touch', { pointer: 'touch', variant: 'cancel', holdMs: 1300, steps: 16 }], ['mouse', { pointer: 'mouse', variant: 'cancel', steps: 16 }]]) {
      await check(`pointercancel on the live Task Calendar (${label}): the page really receives the cancel; what the Calendar then does is RECORDED, not assumed`, async () => {
        const reset = async () => { setDates(TASKS.start_and_due, '2026-12-18', '2026-12-16'); await page.reload({ waitUntil: 'domcontentloaded' }); await openCalendar(page) }
        await reset()
        const run = await lib.withoutReload(A, async () => {
          const mark = net.mark()
          const r = await lib.dragBetween(page, eventLoc(page, 'SP HIER B1 start and due'), target('2026-12-23'), opts)
          const delivered = (r.events.counts.pointercancel || 0) + (r.events.counts.touchcancel || 0)
          assert.ok(delivered >= 1, 'the page received no pointercancel / touchcancel: ' + JSON.stringify(r.events.counts))
          await lib.sleep(1500)
          await net.idle(1500, 90000)      // a write that was sent must be ANSWERED before the database is read: the back end is single-threaded and the database is remote
          return { r, delivered, writes: net.writes(mark).map((w) => ({ path: w.path, status: w.status, ms: w.ms, body: w.body.replace(/"token":"\*\*\*",?/, '') })) }
        }, { reset })
        const { r, delivered, writes } = run.result
        const row = lib.taskRows(TASKS.start_and_due).tasks[String(TASKS.start_and_due)]
        let stable = null
        try { await lib.stays(TASKS.start_and_due, { task_date: row.task_date, planned_start_date: row.planned_start_date }, 5000); stable = true } catch (e) { stable = false }
        const out = { attempt: run.attempt, delivered, events: r.events.counts, untrusted: r.events.untrusted, notes: r.notes, writes, db_after: { task_date: row.task_date, planned_start_date: row.planned_start_date }, db_stable_5s: stable, screen: await cellDate(page, 'SP HIER B1 start and due') }
        observations['cancel_' + label] = { delivered, writes: writes.length, db_after: out.db_after, screen: out.screen }
        return out
      })
    }

    // ---- frame times of a second drag (kept separate from the one above so each is explainable)
    await check('frameSampler around a second calendar drag (from a reset state to 24 Dec): frames, p50, p95, max are reported', async () => {
      const fresh = async () => { setDates(TASKS.due_only, '2026-12-18', 'null'); await page.reload({ waitUntil: 'domcontentloaded' }); await openCalendar(page); await net.idle() }
      await fresh()
      const run = await lib.withoutReload(A, async () => {
        const mark = net.mark()
        const s = await lib.frameSampler(page)
        await lib.dragBetween(page, eventLoc(page, T_DUE), target('2026-12-24'))
        const f = await s.stop()
        const w = await net.waitForWrite('/schedule', 90000, mark)
        assert.ok(w && w.status === 200, 'no 200 write')
        await lib.pollDb(TASKS.due_only, { task_date: '2026-12-24' }, 90000)
        return f
      }, { reset: fresh })
      const f = run.result
      assert.ok(f.frames > 10 && f.p50 > 0 && f.max >= f.p95 && f.p95 >= f.p50, JSON.stringify(f))
      observations.drag2_frames = f
      return { attempt: run.attempt, ...f }
    })
    await lib.shot2(page, { scenario: 'calendar-after', who: WHO, tz: 'Asia/Kolkata' })
    observations.fast_refresh_events_in_main_context = A.reloads()
    observations.console_errors_main_context = A.problems.console.length + A.problems.page.length
    await A.context.close()

    // ---- the same drag in each time zone, from a known state each time
    const zones = {}
    for (const tz of lib.TIMEZONES) {
      await check(`inTimezone ${tz}: the page reports the zone (local midnight 18 Dec is ${lib.EXPECTED_TZ[tz].localMidnightIso}) and the drag stores 22 Dec, sent as a date-only string`, async () => {
        const z = await lib.inTimezone(tz, async (ctx) => {
          const reset = async () => { setDates(TASKS.due_only, '2026-12-18', 'null'); await ctx.page.reload({ waitUntil: 'domcontentloaded' }).catch(() => {}); await openCalendar(ctx.page); await ctx.net.idle() }
          setDates(TASKS.due_only, '2026-12-18', 'null')
          await openCalendar(ctx.page)
          await ctx.net.idle()
          const run = await lib.withoutReload(ctx, async () => {
            const mark = ctx.net.mark()
            await lib.dragBetween(ctx.page, eventLoc(ctx.page, T_DUE), target('2026-12-22'))
            const w = await ctx.net.waitForWrite('/schedule', 90000, mark)
            assert.ok(w && w.status === 200, 'no 200 write in ' + tz)
            const body = JSON.parse(w.body.replace(/"token":"\*\*\*"/, '"token":"x"'))
            const polled = await lib.pollDb(TASKS.due_only, { task_date: '2026-12-22' }, 90000)
            await lib.sleep(1500)
            return { sent_due_date: body.due_date, stored: polled.rows.tasks[String(TASKS.due_only)].task_date, db_ms: polled.elapsedMs, put_ms: w.ms, screen_after: await cellDate(ctx.page, T_DUE) }
          }, { reset })
          await lib.shot2(ctx.page, { scenario: 'calendar-tz-after', who: WHO, tz })
          return { attempt: run.attempt, ...run.result }
        }, { who: WHO, browser })
        zones[tz] = z
        assert.strictEqual(z.result.sent_due_date, '2026-12-22'); assert.strictEqual(z.result.stored, '2026-12-22')
        observations['screen_after_save_' + tz.replace('/', '_')] = z.result.screen_after
        return { probe: z.probe, result: z.result }
      })
    }
    await check('CONTROL inTimezone: the two zones really differ in what toISOString() would have sent (a date-only bug would show here)', async () => {
      const k = zones['Asia/Kolkata'].probe, l = zones['America/Los_Angeles'].probe
      assert.strictEqual(k.isoDateOfLocalMidnight, '2026-12-17'); assert.strictEqual(l.isoDateOfLocalMidnight, '2026-12-18')
      return { kolkata: k.isoDateOfLocalMidnight, los_angeles: l.isoDateOfLocalMidnight }
    })
  } finally {
    await browser.close()
    try { resetTasks() } catch (e) { /* the next run resets again */ }
  }
}

;(async () => {
  const t0 = Date.now()
  try {
    if (!only || only === 'pure') await pure()
    if (!only || only === 'synthetic') await synthetic()
    if (!only || only === 'calendar') await calendar()
  } catch (e) {
    results.push({ name: 'RUN ABORTED', ok: false, error: String(e && e.stack || e).slice(0, 900) })
    console.log('ABORTED ' + String(e && e.message || e).slice(0, 300))
  }
  const failed = results.filter((r) => !r.ok)
  const file = `${OUT}/c3_proof_results${only ? '-' + only : ''}.json`
  lib.fs.mkdirSync(OUT, { recursive: true })
  lib.fs.writeFileSync(file, JSON.stringify({ ran_at: new Date().toISOString(), seconds: Math.round((Date.now() - t0) / 1000), only: only || 'all', api: lib.API_TO, session_file: process.env.SP_SESSION.split('/').pop(), persona: WHO, summary: { checks: results.length, failed: failed.length }, observations, results }, null, 2))
  console.log(`\n${results.length - failed.length} of ${results.length} checks pass; written to ${file}`)
  process.exit(failed.length ? 1 : 0)
})()
