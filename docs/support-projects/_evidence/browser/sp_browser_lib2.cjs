/* Browser helpers of Track C (C3), 15 Dec 2026. A NEW file: it `require`s the lead's sp_browser_lib.cjs and adds what the Gantt's proof needs; nothing of the lead's is edited.
 *
 *   const lib2 = require('./sp_browser_lib2.cjs')      // everything of the lead's lib (launch, open, settle, shot, axe, drag, centre, redact, sleep, session, WEB, SHOTS, fs, path) + the helpers below
 *
 * Safety defaults (set BEFORE the lead's lib is loaded, because it reads its environment at load time):
 *   SP_API     defaults to http://127.0.0.1:8072  (MY back end; never the lead's 8070)
 *   SP_SESSION defaults to the scratchpad's c2_session.json (MY personas: shape D and the performance fixture); the lead's sp_session.json is used only when the caller sets SP_SESSION
 *   SP_SHOTS   D:/dev/sp-browser-2026-12-15 (as the lead's lib)
 *   The front end is the shared `next dev` on 3050, read-only. Never start `next dev`.
 *
 * Helpers (each is proved in sp_c2_helper_proof.cjs, with a negative control that can fail):
 *   pollDb(taskId, predicate, timeoutMs)       read the task rows through e2e/sp_task_rows.php until the predicate holds; THROWS on timeout, with the last state (one read right after a response proved unreliable once: SP-29)
 *   stays(taskId, predicate, windowMs)         the opposite proof: the predicate must hold on EVERY read for the whole window (a cancelled drag must not write, not even late)
 *   dragBetween(page, from, to, opts)          real pointer events with intermediate moves; variants: normal | cancel (pointercancel / touchcancel) | second-pointer | escape; mouse or touch (CDP)
 *   keyboardMove(page, locator, keys, opts)    focus an element, press keys, report focus / aria / box / live-region before and after
 *   inTimezone(tz, fn, opts) / inTimezones(fn) a fresh signed-in context in Asia/Kolkata and America/Los_Angeles, with a probe that proves the zone really applied
 *   withoutReload(ctx, fn, opts)               runs fn and retries it when the shared front end hot-reloaded meanwhile (a contaminated run proves nothing about screen versus database)
 *   axeSummary(page, opts)                     axe-core violations by id and impact, with the first target of each
 *   targetSizes(page, selector, opts)          WCAG 2.5.8: flags targets under 24 x 24 CSS px, with the spacing exception applied
 *   frameTimes(page, durationMs) / frameSampler(page)   requestAnimationFrame deltas -> p50 / p95 / max (+ long tasks)
 *   networkLog(page)                           every /api/ call: method, path, status, ms, bytes, body and answer of the writes (tokens redacted)
 *   shotName(parts) / shot2(page, parts)       one naming scheme for screenshots under D:/dev/sp-browser-2026-12-15/
 */
process.env.SP_API = process.env.SP_API || 'http://127.0.0.1:8072'
process.env.SP_SESSION = process.env.SP_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad/c2_session.json'

const lib = require('./sp_browser_lib.cjs')
const { execFileSync } = require('child_process')
const fs = require('fs')
const path = require('path')

const REPO = 'C:/Users/MILAN/Downloads/hp_erp'
const API_FROM = 'http://127.0.0.1:8000'
const API_TO = process.env.SP_API
const PHP = process.env.SP_PHP || 'php'
const TIMEZONES = ['Asia/Kolkata', 'America/Los_Angeles']
const sleep = lib.sleep

// ---------------------------------------------------------------- small pure helpers (unit-tested without a browser)

/** Nearest-rank percentile of an ASCENDING array: p in 0..100. */
function percentile(sortedAsc, p) {
  if (!sortedAsc.length) return null
  const rank = Math.max(1, Math.ceil((p / 100) * sortedAsc.length))
  return sortedAsc[Math.min(sortedAsc.length, rank) - 1]
}

const TZ_SHORT = { 'Asia/Kolkata': 'IST', 'America/Los_Angeles': 'LA', UTC: 'UTC' }
const slug = (s) => String(s == null ? '' : s).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40)

/** c2-<scenario>-<who>-<step>-<tz>-<width>.png : the same inputs always give the same name, different inputs never collide on purpose. Pure. */
function shotName({ scenario, who, step, tz, width } = {}) {
  if (!scenario) throw new Error('shotName needs a scenario')
  const parts = ['c2', slug(scenario), who ? slug(who) : null, step == null ? null : (typeof step === 'number' ? String(step).padStart(2, '0') : slug(step)), tz ? (TZ_SHORT[tz] || slug(tz)) : null, width ? String(width) : null]
  return parts.filter(Boolean).join('-') + '.png'
}

/** Does the circle (cx, cy, r) touch the rectangle? Pure. */
function circleTouchesRect(cx, cy, r, rect) {
  const nx = Math.max(rect.left, Math.min(cx, rect.right))
  const ny = Math.max(rect.top, Math.min(cy, rect.bottom))
  return (cx - nx) ** 2 + (cy - ny) ** 2 < r * r
}

/**
 * WCAG 2.5.8 (Target Size, Minimum) on plain rectangles. `targets` = [{id, left, top, right, bottom, inline?}]. A target smaller than 24 x 24 passes only when the
 * 24 px circle centred on its bounding box touches no other target and no other undersized target's circle (the spacing exception), or when it is an inline link in a sentence.
 * Returns [{id, w, h, undersized, spacingOk, inlineExempt, flagged}]. Pure, so it is tested with known numbers. (Not decidable by a script: "essential", "equivalent control", "user agent".)
 */
function targetSizeVerdicts(targets, min = 24) {
  const info = targets.map((t) => ({ ...t, w: t.right - t.left, h: t.bottom - t.top, cx: (t.left + t.right) / 2, cy: (t.top + t.bottom) / 2 }))
  const small = info.filter((t) => t.w < min - 0.01 || t.h < min - 0.01)
  return info.map((t) => {
    const undersized = t.w < min - 0.01 || t.h < min - 0.01
    if (!undersized) return { id: t.id, w: round(t.w), h: round(t.h), undersized: false, spacingOk: true, inlineExempt: false, flagged: false }
    const r = min / 2
    const hitsTarget = info.some((o) => o.id !== t.id && circleTouchesRect(t.cx, t.cy, r, o))
    const hitsCircle = small.some((o) => o.id !== t.id && Math.hypot(o.cx - t.cx, o.cy - t.cy) < min)
    const spacingOk = !hitsTarget && !hitsCircle
    const inlineExempt = !!t.inline
    return { id: t.id, w: round(t.w), h: round(t.h), undersized: true, spacingOk, inlineExempt, flagged: !spacingOk && !inlineExempt }
  })
}
const round = (n) => Math.round(n * 100) / 100

// ---------------------------------------------------------------- database

/** The stored rows of tasks, straight from the database (the same read-only script the lead uses). */
function taskRows(ids) {
  const list = (Array.isArray(ids) ? ids : [ids]).join(',')
  const out = execFileSync(PHP, [REPO + '/Docs/support-projects/_evidence/e2e/sp_task_rows.php', list], {
    cwd: REPO, encoding: 'utf8', env: { ...process.env, CACHE_STORE: 'array', SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'sync' }, maxBuffer: 16 * 1024 * 1024,
  })
  return JSON.parse(out.slice(out.indexOf('{')))
}

/** A predicate may be a function(rows) or an object {task_date: '2026-12-22', ...} compared against the first task. */
function toPredicate(taskIds, predicate) {
  if (typeof predicate === 'function') return predicate
  const id = String((Array.isArray(taskIds) ? taskIds : [taskIds])[0])
  return (rows) => Object.entries(predicate).every(([k, v]) => rows.tasks[id] && String(rows.tasks[id][k]) === String(v))
}

/**
 * Poll the database until `predicate(rows)` holds. Throws an Error (with .last and .history) when it does not hold within timeoutMs, unless opts.throw === false.
 * opts: { intervalMs = 700, throw = true }. The first read is made at once; every read is recorded in `history`.
 */
async function pollDb(taskId, predicate, timeoutMs = 20000, opts = {}) {
  const test = toPredicate(taskId, predicate)
  const start = Date.now()
  const history = []
  let rows = null
  for (;;) {
    rows = taskRows(taskId)
    const ok = !!test(rows)
    history.push({ at_ms: Date.now() - start, ok, tasks: Object.fromEntries(Object.entries(rows.tasks).map(([k, v]) => [k, { task_date: v.task_date, planned_start_date: v.planned_start_date, time_start: v.time_start, status: v.status, updated_at: v.updated_at }])) })
    if (ok) return { ok: true, attempts: history.length, elapsedMs: Date.now() - start, rows, history }
    if (Date.now() - start + (opts.intervalMs || 700) > timeoutMs) break
    await sleep(opts.intervalMs || 700)
  }
  if (opts.throw === false) return { ok: false, attempts: history.length, elapsedMs: Date.now() - start, rows, history }
  const err = new Error(`pollDb: the predicate did not hold within ${timeoutMs} ms (${history.length} reads). Last state: ${JSON.stringify(history[history.length - 1].tasks)}`)
  err.last = rows
  err.history = history
  throw err
}

/** The opposite proof: `predicate` must hold on EVERY read for the whole window (a drag that was cancelled must leave the row alone, not even late). Throws on the first read where it does not. */
async function stays(taskId, predicate, windowMs = 8000, opts = {}) {
  const test = toPredicate(taskId, predicate)
  const start = Date.now()
  const history = []
  for (;;) {
    const rows = taskRows(taskId)
    const ok = !!test(rows)
    history.push({ at_ms: Date.now() - start, ok })
    if (!ok) {
      const err = new Error(`stays: the predicate stopped holding after ${Date.now() - start} ms: ${JSON.stringify(Object.fromEntries(Object.entries(rows.tasks).map(([k, v]) => [k, { task_date: v.task_date, planned_start_date: v.planned_start_date }])))}`)
      err.last = rows
      err.history = history
      throw err
    }
    if (Date.now() - start + (opts.intervalMs || 700) > windowMs) return { ok: true, reads: history.length, windowMs: Date.now() - start, history }
    await sleep(opts.intervalMs || 700)
  }
}

// ---------------------------------------------------------------- network

/** Attach to a page and record every /api/ call (or every request with opts.all). Returns a handle: entries, mark(), since(m), writes(m), failed(m), waitForWrite(match, ms, m), summary(m), stop(). */
function networkLog(page, opts = {}) {
  const entries = []
  const open = new Map()
  const clean = (u) => lib.redact(u.replace(/^https?:\/\/[^/]+/, '')).slice(0, 240)
  const want = (r) => opts.all || /\/api\//.test(r.url())
  const onRequest = (r) => {
    if (!want(r)) return
    const e = { n: entries.length, method: r.method(), path: clean(r.url()).split('?')[0], url: clean(r.url()), startedAt: Date.now(), status: null, ms: null, bytes: null, failed: null, resourceType: r.resourceType() }
    if (r.method() !== 'GET') e.body = lib.redact(r.postData() || '').slice(0, 1200)
    entries.push(e)
    open.set(r, e)
  }
  const onResponse = async (r) => {
    const e = open.get(r.request())
    if (!e) return
    e.status = r.status()
    if (e.method !== 'GET') { try { e.response = lib.redact(await r.text()).slice(0, 1200) } catch (x) { e.response = '(unreadable)' } }
  }
  const onFinished = async (r) => {
    const e = open.get(r)
    if (!e) return
    e.ms = Date.now() - e.startedAt
    try { const sizes = await r.sizes(); e.bytes = sizes.responseBodySize } catch (x) { /* a request that was redirected or aborted has no sizes */ }
    open.delete(r)
  }
  const onFailed = (r) => {
    const e = open.get(r)
    if (!e) return
    e.ms = Date.now() - e.startedAt
    e.failed = (r.failure() || {}).errorText || 'failed'
    open.delete(r)
  }
  page.on('request', onRequest)
  page.on('response', onResponse)
  page.on('requestfinished', onFinished)
  page.on('requestfailed', onFailed)
  const h = {
    entries,
    mark: () => entries.length,
    since: (m = 0) => entries.slice(m),
    writes: (m = 0) => entries.slice(m).filter((e) => e.method !== 'GET'),
    failed: (m = 0) => entries.slice(m).filter((e) => e.failed && !/ERR_ABORTED/.test(e.failed) || (e.status && e.status >= 400)),
    async waitForWrite(match, ms = 15000, m = 0) {
      const t0 = Date.now()
      while (Date.now() - t0 < ms) {
        const w = h.writes(m).find((e) => e.status && (match ? (typeof match === 'function' ? match(e) : e.path.includes(match)) : true))
        if (w) return w
        await sleep(150)
      }
      return null
    },
    /** Requests still waiting for an answer. */
    pending: () => open.size,
    /** Resolve once nothing has been pending for quietMs (the back end on 8072 is single-threaded and the dev database is remote: a PUT sent while ten GETs are queued waits behind them). */
    async idle(quietMs = 1200, timeoutMs = 90000) {
      const t0 = Date.now()
      let quietSince = open.size === 0 ? Date.now() : null
      while (Date.now() - t0 < timeoutMs) {
        if (open.size === 0) { quietSince = quietSince || Date.now(); if (Date.now() - quietSince >= quietMs) return true } else { quietSince = null }
        await sleep(150)
      }
      return false
    },
    summary(m = 0) {
      const list = entries.slice(m)
      const by = {}
      for (const e of list) { const k = e.method + ' ' + (e.status ? Math.floor(e.status / 100) + 'xx' : e.failed ? 'FAILED' : 'pending'); by[k] = (by[k] || 0) + 1 }
      const slow = [...list].filter((e) => e.ms != null).sort((a, b) => b.ms - a.ms).slice(0, 3).map((e) => `${e.method} ${e.path} ${e.status} ${e.ms}ms`)
      return { calls: list.length, byMethodAndClass: by, writes: list.filter((e) => e.method !== 'GET').length, bytes: list.reduce((a, e) => a + (e.bytes || 0), 0), slowest: slow }
    },
    stop() { page.off('request', onRequest); page.off('response', onResponse); page.off('requestfinished', onFinished); page.off('requestfailed', onFailed) },
  }
  return h
}

// ---------------------------------------------------------------- signing in, time zones

/** Like the lead's signedIn, but the role and the organisation name come from the session entry (my seeds store role_key and org_name), and a networkLog is attached as `net`. */
async function signedIn2(browser, who, opts = {}) {
  const { width = 1440, height = 900, timezoneId = 'Asia/Kolkata', locale = 'en-IN', hasTouch = false } = opts
  const person = lib.session()[who]
  if (!person) throw new Error('no such person in the session file ' + process.env.SP_SESSION + ': ' + who)
  const context = await browser.newContext({ viewport: { width, height }, timezoneId, locale, hasTouch })
  const role = person.role_key || 'employee'
  const userData = {
    user_id: person.user_id, user_name: person.user_name, first_name: person.first_name, last_name: 'SPTest', user_email: person.user_name + '@sp-test.invalid', user_image: null,
    user_profile_name: role, user_profile_id: person.profile_id, role_key: role, sub_institute_id: person.tenant, birthdate: null, employee_no: null, org_name: person.org_name || 'SP TEST ORG',
    org_id: person.tenant, org_short_code: 'SP', org_logo: null, org_type: null, year_title: '2025', syear: '2025', start_date: '2025-04-01', end_date: '2027-03-31', org_user: 'SP', token: person.token,
  }
  await context.addCookies([{ name: 'gtg-session', value: '1', url: lib.WEB }])
  await context.addInitScript(([data]) => {
    window.localStorage.setItem('userData', JSON.stringify(data))
    window.localStorage.setItem('gtg-session', JSON.stringify({
      user: { id: String(data.user_id), email: data.user_email, name: data.first_name + ' ' + data.last_name, role: data.role_key || 'employee', profileName: data.user_profile_name, profileId: String(data.user_profile_id), subInstituteId: String(data.sub_institute_id) },
      isAuthenticated: true, isLoading: false,
    }))
  }, [userData])
  if (!process.env.SP_API_KEEP) {
    await context.route(new RegExp('^' + API_FROM.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&') + '/'), (route) => route.continue({ url: route.request().url().replace(API_FROM, API_TO) }))
  }
  const page = await context.newPage()
  const problems = { console: [], page: [], requests: [], fastRefresh: [] }
  page.on('pageerror', (e) => problems.page.push(String(e).slice(0, 240)))
  page.on('console', (m) => {
    if (m.type() === 'error') problems.console.push(lib.redact(m.text()).slice(0, 240))
    if (/\[Fast Refresh\]/.test(m.text())) problems.fastRefresh.push({ at: Date.now(), text: m.text().slice(0, 80) })
  })
  page.on('framenavigated', (f) => { if (f === page.mainFrame()) problems.navigations = (problems.navigations || 0) + 1 })
  const net = networkLog(page)
  return { context, page, problems, net, who, width, timezoneId, person: { user_id: person.user_id, tenant: person.tenant, role_key: role }, reloads: () => problems.fastRefresh.length }
}

/**
 * THE SHARED FRONT END HOT-RELOADS. The `next dev` on 3050 rebuilds (the console says "[Fast Refresh] rebuilding ... done") whenever ANOTHER session edits a g2gv0 file, and the page under test then
 * remounts and re-reads the server: an optimistic move can look reverted (seen 15 Dec 2026 on the Task Calendar: the event jumped back to its old day while the save was still in flight, then
 * showed the new day after the remount). `withoutReload(ctx, fn, { attempts = 3, reset })` runs fn() and returns { attempt, result }; when a Fast Refresh was logged while fn ran the run is
 * CONTAMINATED: reset() is called and fn() is tried again; after the last attempt it throws, naming the cause. A screen-versus-database claim must never be made from a contaminated run.
 */
async function withoutReload(ctx, fn, opts = {}) {
  const attempts = opts.attempts || 3
  for (let attempt = 1; attempt <= attempts; attempt++) {
    const before = ctx.reloads()
    const result = await fn(attempt)
    if (ctx.reloads() === before) return { attempt, result, contaminatedAttempts: attempt - 1 }
    if (opts.reset) await opts.reset(attempt)
  }
  throw new Error(`withoutReload: ${attempts} attempts, each contaminated by a Fast Refresh of the shared front end (another session is editing g2gv0); run again when it is quiet`)
}

/** What the page itself says about its time zone: the proof that the context really runs in `tz`. Local midnight of 2026-12-18 as an ISO string is the number that exposes a toISOString() date bug. */
async function tzProbe(page) {
  return page.evaluate(() => {
    const d = new Date(2026, 11, 18, 0, 0, 0)
    return { zone: Intl.DateTimeFormat().resolvedOptions().timeZone, offsetMinutes: d.getTimezoneOffset(), localMidnightIso: d.toISOString(), isoDateOfLocalMidnight: d.toISOString().slice(0, 10) }
  })
}
const ZONE_ALIASES = { 'Asia/Kolkata': ['Asia/Calcutta'], 'America/Los_Angeles': ['US/Pacific'] }
const EXPECTED_TZ = {
  'Asia/Kolkata': { offsetMinutes: -330, localMidnightIso: '2026-12-17T18:30:00.000Z' },
  'America/Los_Angeles': { offsetMinutes: 480, localMidnightIso: '2026-12-18T08:00:00.000Z' },
}

/**
 * Run `fn` in a fresh signed-in context whose time zone is `tz`. fn receives { page, context, problems, net, browser, tz, probe, who }. The probe is checked against the known numbers for the two
 * zones of the brief and an Error is thrown if the page does not report them (so a context that silently ignored the zone cannot pass). Returns { tz, probe, result }.
 * opts: { who = 'd1_agent1', width = 1440, height = 900, browser, hasTouch }
 */
async function inTimezone(tz, fn, opts = {}) {
  const who = opts.who || process.env.SP_WHO || 'd1_agent1'
  const own = !opts.browser
  const browser = opts.browser || (await lib.launch())
  const ctx = await signedIn2(browser, who, { width: opts.width || 1440, height: opts.height || 900, timezoneId: tz, hasTouch: opts.hasTouch })
  try {
    await ctx.page.goto('about:blank')
    const probe = await tzProbe(ctx.page)
    const want = EXPECTED_TZ[tz]
    const sameZone = probe.zone === tz || (ZONE_ALIASES[tz] || []).includes(probe.zone)   // Chromium reports Asia/Kolkata as its older name Asia/Calcutta
    if (!sameZone || (want && (probe.offsetMinutes !== want.offsetMinutes || probe.localMidnightIso !== want.localMidnightIso))) {
      throw new Error(`inTimezone(${tz}): the page reports ${JSON.stringify(probe)}, expected ${JSON.stringify(want)}`)
    }
    const result = await fn({ ...ctx, browser, tz, probe, who })
    return { tz, probe, result }
  } finally {
    await ctx.context.close().catch(() => {})
    if (own) await browser.close().catch(() => {})
  }
}

/** The brief's two zones, one after the other (each gets its own context; one browser). Returns { 'Asia/Kolkata': {...}, 'America/Los_Angeles': {...} }. */
async function inTimezones(fn, opts = {}) {
  const browser = opts.browser || (await lib.launch())
  const out = {}
  try {
    for (const tz of opts.tzs || TIMEZONES) out[tz] = await inTimezone(tz, fn, { ...opts, browser })
  } finally {
    if (!opts.browser) await browser.close().catch(() => {})
  }
  return out
}

// ---------------------------------------------------------------- pointer, touch, keyboard

/** Page-side recorder of everything a drag does to the page (capture phase, on window). `read()` returns a summary; `trusted` tells a real browser event from a synthetic one. */
async function installProbe(page) {
  await page.evaluate(() => {
    const old = window.__c2probe
    if (old && old.handler) for (const t of old.types) window.removeEventListener(t, old.handler, { capture: true })   // a flag alone is not enough: document.open() (page.setContent) drops window listeners but keeps window properties
    const events = []
    const types = ['pointerdown', 'pointermove', 'pointerup', 'pointercancel', 'lostpointercapture', 'gotpointercapture', 'mousedown', 'mousemove', 'mouseup', 'touchstart', 'touchmove', 'touchend', 'touchcancel', 'dragstart', 'click', 'keydown', 'contextmenu']
    const state = { events, t0: performance.now(), types }
    const desc = (el) => (el && el.tagName ? el.tagName.toLowerCase() + (typeof el.className === 'string' && el.className ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '') : '')
    const h = (e) => {
      if (events.length > 6000) return
      const c = e.changedTouches && e.changedTouches[0]
      events.push({ type: e.type, t: Math.round(performance.now() - state.t0), id: e.pointerId !== undefined ? e.pointerId : c ? c.identifier : null, pt: e.pointerType || (c ? 'touch' : e.type.startsWith('mouse') ? 'mouse' : null), primary: e.isPrimary !== undefined ? e.isPrimary : null, trusted: e.isTrusted, x: Math.round((e.clientX !== undefined ? e.clientX : c ? c.clientX : 0)), y: Math.round((e.clientY !== undefined ? e.clientY : c ? c.clientY : 0)), target: desc(e.target), key: e.key || null })
    }
    state.handler = h
    for (const t of types) window.addEventListener(t, h, { capture: true, passive: true })
    window.__c2probe = state
  })
}
async function readProbe(page) {
  return page.evaluate(() => {
    const ev = (window.__c2probe && window.__c2probe.events) || []
    const counts = {}
    const untrusted = {}
    const ids = new Set()
    for (const e of ev) { counts[e.type] = (counts[e.type] || 0) + 1; if (e.trusted === false) untrusted[e.type] = (untrusted[e.type] || 0) + 1; if (e.id !== null && e.id !== undefined && e.type.startsWith('pointer')) ids.add(e.id) }
    const edge = (list) => list.filter((e) => e.type !== 'pointermove' && e.type !== 'mousemove' && e.type !== 'touchmove').slice(0, 30)
    return { counts, untrusted, pointerIds: [...ids], total: ev.length, sequence: edge(ev) }
  })
}

const centreOf = async (page, spot) => {
  if (spot && typeof spot.x === 'number' && typeof spot.y === 'number') return { x: spot.x, y: spot.y }
  const loc = typeof spot === 'string' ? page.locator(spot).first() : spot
  if (!(await loc.count())) throw new Error('dragBetween: the element to grab or drop on does not exist: ' + String(spot))
  await loc.scrollIntoViewIfNeeded()
  const c = await lib.centre(loc)
  return { x: c.x, y: c.y }
}
const lerp = (a, b, f) => a + (b - a) * f
const tp = (x, y, id) => ({ x: Math.round(x * 100) / 100, y: Math.round(y * 100) / 100, id, radiusX: 2, radiusY: 2, force: 1 })

/**
 * A drag with real pointer events. from / to: {x, y}, a CSS selector or a Playwright locator (its centre is used).
 * opts: { steps = 14, stepDelayMs = 25, holdMs = 120 (touch: raise it for FullCalendar, which wants a long press), settleMs = 150,
 *         pointer = 'mouse' | 'touch'  (touch goes through the DevTools protocol: real touch events, which Chromium turns into real pointer events),
 *         variant = 'normal' | 'cancel' | 'second-pointer' | 'escape',
 *         cancelAt = 0.5, secondAt = 0.4, secondMode = 'tap' (a mouse click mid-drag: an independent pointer that comes and goes) | 'hold' (a second finger that stays down until the gesture ends),
 *         probe = true }
 * 'cancel': touch -> a real touchcancel (Chromium raises a TRUSTED pointercancel); mouse -> a synthetic PointerEvent('pointercancel', pointerType mouse) is dispatched on the element under the pointer
 *           (a mouse cannot be cancelled through the protocol), and the result says untrusted. The gesture ends there: no release.
 * 'second-pointer' (touch only): at secondAt a second pointer appears: a mouse click ('tap': pointerdown + pointerup with its own pointerId) or a second finger that stays down ('hold').
 * 'escape': Escape is pressed at cancelAt, then the pointer is released at the target.
 * Returns { from, to, pointer, variant, steps, durationMs, events: <what the page received> }.
 */
async function dragBetween(page, from, to, opts = {}) {
  const { steps = 14, stepDelayMs = 25, settleMs = 150, pointer = 'mouse', variant = 'normal', cancelAt = 0.5, secondAt = 0.4, secondMode = 'tap', probe = true } = opts
  const holdMs = opts.holdMs != null ? opts.holdMs : 120
  if (pointer === 'mouse' && variant === 'second-pointer') throw new Error('dragBetween: a second pointer needs pointer: "touch" (there is only one mouse)')
  const a = await centreOf(page, from)
  const b = await centreOf(page, to)
  if (probe) await installProbe(page)
  const t0 = Date.now()
  const at = (f) => ({ x: lerp(a.x, b.x, f), y: lerp(a.y, b.y, f) })
  const note = []

  if (pointer === 'mouse') {
    await page.mouse.move(a.x, a.y)
    await page.mouse.down()
    await sleep(holdMs)
    for (let i = 1; i <= steps; i++) {
      const p = at(i / steps)
      await page.mouse.move(p.x, p.y)
      await sleep(stepDelayMs)
      if (variant === 'cancel' && i === Math.max(1, Math.round(steps * cancelAt))) {
        await page.evaluate(([x, y]) => {
          const el = document.elementFromPoint(x, y) || document.body
          el.dispatchEvent(new PointerEvent('pointercancel', { pointerId: 1, pointerType: 'mouse', isPrimary: true, bubbles: true, cancelable: false, clientX: x, clientY: y }))
        }, [p.x, p.y])
        note.push('synthetic pointercancel dispatched (untrusted); the mouse button is released afterwards so the page is not left in a held state')
        await sleep(settleMs)
        await page.mouse.up()
        return finish()
      }
      if (variant === 'escape' && i === Math.max(1, Math.round(steps * cancelAt))) {
        await page.keyboard.press('Escape')
        note.push('Escape pressed mid-drag')
      }
    }
    await sleep(settleMs)
    await page.mouse.up()
    return finish()
  }

  // touch, through the DevTools protocol
  const cdp = await page.context().newCDPSession(page)
  await cdp.send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 5 })
  const send = (type, points) => cdp.send('Input.dispatchTouchEvent', { type, touchPoints: points })
  try {
    await send('touchStart', [tp(a.x, a.y, 0)])
    await sleep(holdMs)
    let secondDown = false
    let secondDone = false
    for (let i = 1; i <= steps; i++) {
      const p = at(i / steps)
      const first = tp(p.x, p.y, 0)
      if (variant === 'second-pointer' && !secondDone && i >= Math.max(1, Math.round(steps * secondAt))) {
        secondDone = true
        const s = { x: p.x + 40, y: p.y + 40 }
        if (secondMode === 'tap') {
          // DevTools cannot lift ONE of two fingers (touchEnd takes no points and ends them all), so the second pointer is a mouse click: its own pointerId, its own up, while the touch drag goes on
          await page.mouse.move(s.x, s.y)
          await page.mouse.down()
          await sleep(40)
          await page.mouse.up()
          note.push('second pointer (a MOUSE click) at step ' + i + ': pointerdown and pointerup with its own pointerId while the touch drag is in progress')
        } else {
          await send('touchStart', [first, tp(s.x, s.y, 1)])
          secondDown = true
          note.push('second finger down at step ' + i + ' and kept down until the gesture ends')
        }
        continue
      }
      await send('touchMove', secondDown ? [first, tp(p.x + 40, p.y + 40, 1)] : [first])
      await sleep(stepDelayMs)
      if (variant === 'cancel' && i === Math.max(1, Math.round(steps * cancelAt))) {
        await send('touchCancel', [])
        note.push('touchCancel sent (a real one: Chromium raises a trusted pointercancel)')
        await sleep(settleMs)
        return await finish()
      }
      if (variant === 'escape' && i === Math.max(1, Math.round(steps * cancelAt))) {
        await page.keyboard.press('Escape')
        note.push('Escape pressed mid-drag')
      }
    }
    await sleep(settleMs)
    await send('touchEnd', [])
    return await finish()
  } finally {
    await cdp.send('Emulation.setTouchEmulationEnabled', { enabled: false }).catch(() => {})
    await cdp.detach().catch(() => {})
  }

  async function finish() {
    return { from: a, to: b, pointer, variant, steps, durationMs: Date.now() - t0, notes: note, events: probe ? await readProbe(page) : null }
  }
}

const describeEl = (loc) => loc.evaluate((el) => {
  const r = el.getBoundingClientRect()
  const aria = {}
  for (const n of ['aria-label', 'aria-valuenow', 'aria-valuetext', 'aria-grabbed', 'aria-pressed', 'aria-selected', 'aria-activedescendant', 'aria-expanded', 'role', 'tabindex']) if (el.hasAttribute(n)) aria[n] = el.getAttribute(n)
  return { tag: el.tagName.toLowerCase(), cls: typeof el.className === 'string' ? el.className.trim().split(/\s+/).slice(0, 3).join('.') : '', text: (el.textContent || '').trim().slice(0, 60), focused: document.activeElement === el, aria, rect: { x: Math.round(r.x * 10) / 10, y: Math.round(r.y * 10) / 10, w: Math.round(r.width * 10) / 10, h: Math.round(r.height * 10) / 10 } }
})
const liveText = (page) => page.evaluate(() => [...document.querySelectorAll('[aria-live], [role="status"], [role="alert"]')].map((n) => (n.textContent || '').trim()).filter(Boolean).join(' | ').slice(0, 300))

/**
 * Focus `locator`, press `keys` (an array, or a space separated string like "Alt+ArrowRight ArrowRight Enter") and report what changed.
 * Returns { before, after, pressed, moved: {dx, dy} of the element's box, focusAfter (the element that holds focus now), liveBefore / liveAfter (aria-live text), keydown: {n, prevented} }.
 * opts: { stepMs = 80 }.
 */
async function keyboardMove(page, locator, keys, opts = {}) {
  const loc = typeof locator === 'string' ? page.locator(locator).first() : locator
  if (!(await loc.count())) throw new Error('keyboardMove: the element does not exist: ' + String(locator))
  const list = Array.isArray(keys) ? keys : String(keys).trim().split(/\s+/)
  await loc.scrollIntoViewIfNeeded()
  await page.evaluate(() => {
    window.__c2keys = { n: 0, prevented: 0 }
    if (window.__c2keysHandler) window.removeEventListener('keydown', window.__c2keysHandler)
    window.__c2keysHandler = (e) => { window.__c2keys.n++; setTimeout(() => { if (e.defaultPrevented) window.__c2keys.prevented++ }, 0) }
    window.addEventListener('keydown', window.__c2keysHandler)
  })
  await loc.focus()
  const before = await describeEl(loc)
  const liveBefore = await liveText(page)
  for (const k of list) {
    await page.keyboard.press(k)
    await sleep(opts.stepMs || 80)
  }
  await sleep(150)
  const after = await describeEl(loc).catch(() => null)   // the element may have been replaced by a re-render
  const focusAfter = await page.evaluate(() => { const a = document.activeElement; return a ? { tag: a.tagName.toLowerCase(), cls: typeof a.className === 'string' ? a.className.trim().split(/\s+/).slice(0, 2).join('.') : '', text: (a.textContent || '').trim().slice(0, 40) } : null })
  return {
    pressed: list, before, after, focusAfter, liveBefore, liveAfter: await liveText(page), keydown: await page.evaluate(() => window.__c2keys),
    moved: after ? { dx: Math.round((after.rect.x - before.rect.x) * 10) / 10, dy: Math.round((after.rect.y - before.rect.y) * 10) / 10 } : { dx: null, dy: null, replaced: true },
  }
}

// ---------------------------------------------------------------- accessibility, target size

async function ensureAxe(page) {
  const has = await page.evaluate(() => typeof window.axe !== 'undefined').catch(() => false)
  if (!has) await page.addScriptTag({ path: 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js' })
}
const IMPACT_ORDER = ['critical', 'serious', 'moderate', 'minor', null]

/**
 * axe-core on the page as it stands. Returns { url, total, nodes, byImpact: {critical, serious, moderate, minor}, byId: {id: {impact, nodes, help, firstTarget}}, violations: [...worst first], incomplete, passes }.
 * opts: { include: selector, exclude: [selectors], tags: [...] (default WCAG 2.0/2.1/2.2 A and AA), best: false (add best-practice), disable: [rule ids] }.
 */
async function axeSummary(page, opts = {}) {
  await ensureAxe(page)
  const tags = opts.tags || ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'].concat(opts.best ? ['best-practice'] : [])
  const raw = await page.evaluate(async ([include, exclude, tags, disable]) => {
    const context = include || exclude ? { ...(include ? { include: [[include]] } : {}), ...(exclude ? { exclude: exclude.map((s) => [s]) } : {}) } : document
    const rules = {}
    for (const id of disable || []) rules[id] = { enabled: false }
    const r = await window.axe.run(context, { runOnly: { type: 'tag', values: tags }, rules, resultTypes: ['violations', 'incomplete', 'passes'] })
    return {
      url: location.pathname,
      violations: r.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.length, firstTarget: (v.nodes[0] && v.nodes[0].target && v.nodes[0].target.join(' ')) || '', firstHtml: ((v.nodes[0] && v.nodes[0].html) || '').slice(0, 140) })),
      incomplete: r.incomplete.length, passes: r.passes.length,
    }
  }, [opts.include || null, opts.exclude || null, tags, opts.disable || null])
  const violations = raw.violations.sort((a, b) => IMPACT_ORDER.indexOf(a.impact) - IMPACT_ORDER.indexOf(b.impact) || a.id.localeCompare(b.id))
  const byImpact = { critical: 0, serious: 0, moderate: 0, minor: 0 }
  const byId = {}
  for (const v of violations) { byImpact[v.impact] = (byImpact[v.impact] || 0) + v.nodes; byId[v.id] = { impact: v.impact, nodes: v.nodes, help: v.help, firstTarget: v.firstTarget } }
  return { url: raw.url, tags, total: violations.length, nodes: violations.reduce((a, v) => a + v.nodes, 0), byImpact, byId, violations, incomplete: raw.incomplete, passes: raw.passes }
}

/**
 * WCAG 2.5.8 on the live page: every visible element matching `selector` is measured; the other targets of the page (links, buttons, inputs, role=button ... and the matches themselves) decide
 * the spacing exception. Returns { selector, checked, undersized, flagged: [...], undersizedButExempt: [...], note }. A flagged target is under 24 x 24 CSS px, has another target or another
 * undersized target's circle within 24 px of its centre, and is not an inline link in a sentence. opts: { minPx = 24, max = 40 (how many flagged ones to describe) }.
 */
async function targetSizes(page, selector, opts = {}) {
  const min = opts.minPx || 24
  const data = await page.evaluate(([selector, extra]) => {
    const visible = (el) => { const cs = getComputedStyle(el); const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none' && cs.pointerEvents !== 'none' && !el.closest('[inert], [hidden]') }
    const desc = (el) => el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\s+/).slice(0, 3).join('.') : '') + (el.getAttribute('aria-label') ? `[aria-label="${el.getAttribute('aria-label').slice(0, 30)}"]` : '')
    const isInline = (el) => {
      if (el.tagName !== 'A' || getComputedStyle(el).display !== 'inline') return false
      const p = el.parentElement
      return !!p && [...p.childNodes].some((n) => n.nodeType === 3 && (n.textContent || '').trim().length > 0)
    }
    const mine = [...document.querySelectorAll(selector)].filter(visible)
    const others = [...document.querySelectorAll(extra)].filter(visible)
    const all = [...new Set([...mine, ...others])]
    const rect = (el) => { const r = el.getBoundingClientRect(); return { left: r.left, top: r.top, right: r.right, bottom: r.bottom } }
    return { targets: all.map((el, i) => ({ id: i, mine: mine.includes(el), name: desc(el), text: (el.textContent || '').trim().slice(0, 40), inline: isInline(el), ...rect(el) })) }
  }, [selector, 'a[href], button, input:not([type="hidden"]), select, textarea, summary, [role="button"], [role="link"], [role="checkbox"], [role="radio"], [role="menuitem"], [role="tab"], [role="option"], [role="slider"], [tabindex]:not([tabindex="-1"])'])
  const verdicts = targetSizeVerdicts(data.targets, min)
  const byId = new Map(data.targets.map((t) => [t.id, t]))
  const mineV = verdicts.filter((v) => byId.get(v.id).mine)
  const describe = (v) => ({ target: byId.get(v.id).name, text: byId.get(v.id).text, w: v.w, h: v.h, spacingOk: v.spacingOk, inline: v.inlineExempt })
  return {
    selector, minPx: min, checked: mineV.length, undersized: mineV.filter((v) => v.undersized).length,
    flagged: mineV.filter((v) => v.flagged).slice(0, opts.max || 40).map(describe), flaggedCount: mineV.filter((v) => v.flagged).length,
    undersizedButExempt: mineV.filter((v) => v.undersized && !v.flagged).slice(0, 20).map(describe),
    note: 'WCAG 2.5.8 AA: under 24 x 24 CSS px fails unless the 24 px circle around it touches no other target (spacing) or it is an inline link; "essential", "equivalent control" and user-agent sizes cannot be decided by a script',
  }
}

// ---------------------------------------------------------------- frame times

function frameStats(deltas, extra = {}) {
  const sorted = [...deltas].sort((a, b) => a - b)
  const sum = deltas.reduce((a, b) => a + b, 0)
  return {
    frames: deltas.length + 1, p50: round(percentile(sorted, 50)), p95: round(percentile(sorted, 95)), max: round(sorted[sorted.length - 1]), avg: deltas.length ? round(sum / deltas.length) : null,
    over33ms: deltas.filter((d) => d > 33.4).length, over50ms: deltas.filter((d) => d > 50).length, over100ms: deltas.filter((d) => d > 100).length, ...extra,
  }
}

/** Start sampling requestAnimationFrame deltas; call .stop() after the gesture. Returns { frames, p50, p95, max, avg, over33ms, over50ms, over100ms, longTasks: {count, maxMs}, windowMs } in milliseconds. */
async function frameSampler(page) {
  await page.evaluate(() => {
    const s = { t: [], running: true, long: [], t0: performance.now() }
    window.__c2frames = s
    try { new PerformanceObserver((l) => { for (const e of l.getEntries()) s.long.push(e.duration) }).observe({ type: 'longtask', buffered: false }) } catch (e) { /* longtask is not offered everywhere */ }
    const loop = (now) => { if (!s.running) return; s.t.push(now); requestAnimationFrame(loop) }
    requestAnimationFrame(loop)
  })
  return {
    async stop() {
      const r = await page.evaluate(() => { const s = window.__c2frames; s.running = false; return { t: s.t, long: s.long, windowMs: performance.now() - s.t0 } })
      const deltas = []
      for (let i = 1; i < r.t.length; i++) deltas.push(r.t[i] - r.t[i - 1])
      if (deltas.length < 3) return { frames: r.t.length, warning: 'requestAnimationFrame produced fewer than 3 frames: the page is hidden or throttled', windowMs: round(r.windowMs) }
      return frameStats(deltas, { longTasks: { count: r.long.length, maxMs: r.long.length ? round(Math.max(...r.long)) : 0 }, windowMs: round(r.windowMs) })
    },
  }
}
/** Sample for a fixed window (idle baseline, or while a script of yours runs in parallel). */
async function frameTimes(page, durationMs = 1500) {
  const s = await frameSampler(page)
  await sleep(durationMs)
  return s.stop()
}

// ---------------------------------------------------------------- screenshots

/** A screenshot named by shotName under D:/dev/sp-browser-2026-12-15/ (viewport, not full page). parts: { scenario, who, step, tz, width }; width defaults to the viewport's. Returns the path. */
async function shot2(page, parts) {
  const width = parts.width || (page.viewportSize() || {}).width
  const file = path.join(lib.SHOTS, shotName({ ...parts, width }))
  await page.screenshot({ path: file, fullPage: false })
  return file
}

module.exports = {
  ...lib,
  REPO, API_TO, TIMEZONES, EXPECTED_TZ,
  percentile, shotName, circleTouchesRect, targetSizeVerdicts, frameStats,
  taskRows, pollDb, stays, networkLog, signedIn2, withoutReload, tzProbe, inTimezone, inTimezones,
  installProbe, readProbe, dragBetween, keyboardMove, axeSummary, targetSizes, frameSampler, frameTimes, shot2,
}
