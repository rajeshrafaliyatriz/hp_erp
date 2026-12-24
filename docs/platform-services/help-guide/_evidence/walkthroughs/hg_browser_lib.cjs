/* Browser helpers for the Help Guide walkthroughs (21 Dec 2026). Derived from Docs/platform-services/workflows-schedules/_evidence/browser/wf_browser_lib.cjs.
 * Signs a synthetic demo person in WITHOUT the login form (the three things g2gv0 reads before the first navigation: localStorage `userData`, localStorage `gtg-session`,
 * the cookie `gtg-session`), drives real Chromium, records every console error and every failed or refused request, and reroutes the front end's API calls from
 * 127.0.0.1:8000 to the lead's server on 127.0.0.1:8010. The token comes from a session file outside the repository (created by the lead) and is never logged or saved.
 *
 * Added for the guides: settle() (no in-flight /api/ request, no skeleton, no "Loading" text for 2 s), screenshots at device scale factor 2 cropped to one element,
 * and a text snapshot of everything a person can read or click on the screen (the replay compares the guide's bold names to it).
 */
const { chromium } = require(process.env.HG_PLAYWRIGHT || 'D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core') // another machine: set HG_PLAYWRIGHT to its playwright-core folder (and HG_CHROME to its chrome.exe)
const fs = require('fs')
const path = require('path')

const WEB = process.env.HG_WEB || 'http://localhost:3000' // never 127.0.0.1: Next 16 blocks the dev resources for that origin and every authenticated page stays blank
const SESSION = process.env.HG_SESSION || 'D:/dev/hg-sessions/session.json'
const SHOTS = process.env.HG_SHOTS ? path.resolve(process.env.HG_SHOTS) : path.join(__dirname, 'shots')
const ROLE_LABEL = { administrator: 'Admin', hr_manager: 'HR', department_head: 'Head', employee: 'Employee' }

const session = () => JSON.parse(fs.readFileSync(SESSION, 'utf-8'))
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

/*
 * ONE BROWSER AT A TIME (22 Dec 2026). The shared web dev server takes 5 to 6 GB and stalled for an hour on 21 Dec when several browsers hit it, so every walk,
 * probe and cleanup helper now waits for a lock directory before it opens Chromium and gives it back when its browser closes (or the process ends). The lock
 * is `mkdir`, which is atomic; a lock older than 30 minutes is treated as left by a crashed run and taken over. Set HG_NO_LOCK=1 to skip it.
 */
const LOCK = process.env.HG_LOCK || 'D:/dev/hg-sessions/browser.lock'
const sleepMs = (ms) => new Promise((r) => setTimeout(r, ms))
async function acquireLock(maxWaitMs = 45 * 60 * 1000) {
  if (process.env.HG_NO_LOCK) return () => {}
  fs.mkdirSync(path.dirname(LOCK), { recursive: true })
  // First come, first served (22 Dec 2026, after a track starved for 30 minutes under a plain poll-and-grab lock): every waiter drops a ticket file named
  // <zero-padded ms>-<pid>.t into the queue folder and only the OLDEST live ticket may take the lock. A ticket whose process has died is deleted by the next waiter.
  const QUEUE = LOCK + '.queue'
  fs.mkdirSync(QUEUE, { recursive: true })
  const ticket = path.join(QUEUE, `${String(Date.now()).padStart(15, '0')}-${process.pid}.t`)
  fs.writeFileSync(ticket, new Date().toISOString())
  const alive = (pid) => { try { process.kill(pid, 0); return true } catch (e) { return e.code === 'EPERM' } }
  const dropTicket = () => { try { fs.rmSync(ticket, { force: true }) } catch {} }
  const started = Date.now()
  let announced = false
  try {
    for (;;) {
      const tickets = fs.readdirSync(QUEUE).filter((n) => n.endsWith('.t')).sort()
      for (const t of tickets) { const pid = Number(t.split('-')[1].replace('.t', '')); if (!alive(pid)) { try { fs.rmSync(path.join(QUEUE, t), { force: true }) } catch {} } }
      const first = fs.readdirSync(QUEUE).filter((n) => n.endsWith('.t')).sort()[0]
      if (first === path.basename(ticket)) {
        try {
          fs.mkdirSync(LOCK)
          fs.writeFileSync(path.join(LOCK, 'owner.txt'), `pid ${process.pid} since ${new Date().toISOString()} argv ${process.argv.slice(1).join(' ').slice(0, 160)}\n`)
          break
        } catch (e) {
          if (e.code !== 'EEXIST') throw e
          // 23 Dec 2026: a lock whose owner process is DEAD (killed with taskkill /F, so no exit handler ran) is released at once; before this it blocked everybody for 30 minutes.
          try {
            const owner = fs.readFileSync(path.join(LOCK, 'owner.txt'), 'utf8')
            const m = /^pid (\d+)/.exec(owner)
            if (m && !alive(Number(m[1]))) { fs.rmSync(LOCK, { recursive: true, force: true }); continue }
          } catch {}
          let age = 0
          try { age = Date.now() - fs.statSync(LOCK).mtimeMs } catch { continue }
          if (age > 30 * 60 * 1000) { try { fs.rmSync(LOCK, { recursive: true, force: true }) } catch {} ; continue }
        }
      }
      if (!announced) { console.log('  waiting in the one-browser queue (another walk is running)'); announced = true }
      if (Date.now() - started > maxWaitMs) throw new Error('gave up waiting for the browser lock after 45 minutes')
      await sleepMs(3000)
    }
  } catch (e) { dropTicket(); throw e }
  dropTicket()
  let released = false
  const release = () => { if (released) return; released = true; try { fs.rmSync(LOCK, { recursive: true, force: true }) } catch {} }
  process.once('exit', release)
  process.once('SIGINT', () => { release(); process.exit(130) })
  process.once('SIGTERM', () => { release(); process.exit(143) })
  return release
}

async function launch() {
  const release = await acquireLock()
  try {
    const browser = await chromium.launch({ executablePath: process.env.HG_CHROME || 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
    const close = browser.close.bind(browser)
    browser.close = async (...a) => { try { return await close(...a) } finally { release() } }
    return browser
  } catch (e) { release(); throw e }
}

/** A browser context that is already signed in as `who` (a key of the session file). Returns the page and the lists of what went wrong. */
async function signedIn(browser, who, { width = 1280, height = 1200, dsf = 2 } = {}) {
  const person = session()[who]
  if (!person) throw new Error('no such person in the session file: ' + who)
  const context = await browser.newContext({ viewport: { width, height }, deviceScaleFactor: dsf })
  const role = person.role_key || 'employee'
  const userData = {
    user_id: person.user_id, user_name: person.user_name, first_name: person.first_name, last_name: ROLE_LABEL[role] || '', user_email: person.user_name, user_image: null,
    user_profile_name: role, user_profile_id: person.profile_id, role_key: role,
    sub_institute_id: person.tenant, birthdate: null, employee_no: null, org_name: person.org_name || 'G2G Demo', org_id: person.tenant, org_short_code: 'G2G', org_logo: null,
    org_type: null, year_title: '2026', syear: '2026', start_date: '2026-04-01', end_date: '2027-03-31', org_user: 'G2G', token: person.token,
  }
  await context.addCookies([{ name: 'gtg-session', value: '1', url: WEB }])
  await context.addInitScript(([data]) => {
    window.localStorage.setItem('userData', JSON.stringify(data))
    window.localStorage.setItem('gtg-session', JSON.stringify({
      user: { id: String(data.user_id), email: data.user_email, name: data.first_name + ' ' + data.last_name, role: data.role_key || 'employee', profileName: data.user_profile_name, profileId: String(data.user_profile_id), subInstituteId: String(data.sub_institute_id) },
      isAuthenticated: true,
      isLoading: false,
    }))
  }, [userData])
  // The front end's .env points at port 8000, a single-threaded server other sessions keep busy; the guides' runs send the same requests to the lead's server on 8010.
  if (!process.env.HG_API_KEEP) {
    await context.route(/^http:\/\/127\.0\.0\.1:8000\//, (route) => route.continue({ url: route.request().url().replace('127.0.0.1:8000', '127.0.0.1:8010') }))
  }
  const page = await context.newPage()
  const problems = { console: [], page: [], requests: [] }
  const flight = { n: 0 }
  const clean = (u) => u.replace(/^https?:\/\/[^/]+/, '').split('?')[0].slice(0, 140) // never keep a query string: it can carry ?token=
  page.on('pageerror', (e) => problems.page.push(String(e).slice(0, 240)))
  page.on('console', (m) => { if (m.type() === 'error') problems.console.push(m.text().slice(0, 240).replace(/token=[^&\s]+/g, 'token=***')) })
  page.on('request', (r) => { if (/\/api\//.test(r.url())) flight.n++ })
  page.on('requestfinished', (r) => { if (/\/api\//.test(r.url())) flight.n = Math.max(0, flight.n - 1) })
  page.on('response', (r) => { if (r.status() >= 400 && /\/api\//.test(r.url())) problems.requests.push(`${r.status()} ${r.request().method()} ${clean(r.url())}`) })
  page.on('requestfailed', (r) => {
    if (/\/api\//.test(r.url())) flight.n = Math.max(0, flight.n - 1)
    const why = (r.failure() || {}).errorText || ''
    if (/\/api\//.test(r.url()) && !/ERR_ABORTED/.test(why)) problems.requests.push(`FAILED ${why} ${r.method()} ${clean(r.url())}`)
  })
  return { context, page, problems, flight, who, person }
}

/**
 * Wait until the screen has stopped changing: no /api/ request in flight, no animate-pulse skeleton, no "Loading" text, all three for 2 s in a row (60 s ceiling).
 * Returns true when it settled, false at the ceiling (the caller decides whether that is a defect).
 */
async function settle(page, flight, { quietMs = 2000, ceilingMs = 150000 } = {}) {
  const start = Date.now()
  let quietSince = null
  while (Date.now() - start < ceilingMs) {
    const busy = await page.evaluate(() => {
      const visible = (el) => { const r = el.getBoundingClientRect(); const cs = getComputedStyle(el); return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none' }
      if (Array.from(document.querySelectorAll('.animate-pulse, [aria-busy="true"]')).some(visible)) return 'skeleton'
      const text = document.body ? document.body.innerText : ''
      if (text.trim().length < 15) return 'empty-page' // nothing has rendered yet (the client bundle is still compiling)
      if (/\bLoading\b|Checking what is already set up/i.test(text)) return 'loading-text'
      return ''
    }).catch(() => 'navigating')
    if (!busy && flight.n === 0) {
      if (quietSince === null) quietSince = Date.now()
      if (Date.now() - quietSince >= quietMs) return true
    } else quietSince = null
    await sleep(200)
  }
  return false
}

/** Go to a path and wait until the real content has settled (Next compiles a page the first time it is asked for, which can take a minute or more). */
async function open(page, flight, route, readySelector, timeout = Number(process.env.HG_NAV_TIMEOUT || 420000)) {
  // The shared dev server is slow and is sometimes restarted: a navigation that times out is retried once, after /login answers 200 (the lead's rule), and is not a guide failure.
  for (let attempt = 1; ; attempt++) {
    try {
      await page.goto(WEB + route, { waitUntil: 'domcontentloaded', timeout })
      break
    } catch (e) {
      if (attempt >= 2) throw e
      console.log('    navigation timed out; waiting for /login to answer, then retrying once')
      for (let i = 0; i < 6; i++) {
        const ok = await fetch(WEB + '/login', { signal: AbortSignal.timeout(120000) }).then((r) => r.status === 200).catch(() => false)
        if (ok) break
      }
    }
  }
  if (readySelector) await page.waitForSelector(readySelector, { timeout })
  return settle(page, flight)
}

/** Everything a person can read or click on, as one lower-cased set of strings: visible text of headings, buttons, links, tabs, labels, legends, options, table headers,
 *  placeholders, aria-labels, titles and the page text itself. The replay checks the guide's bold names against it. */
async function textSnapshot(page) {
  return page.evaluate(() => {
    const norm = (s) => String(s || '').replace(/\s+/g, ' ').trim().toLowerCase()
    const out = new Set()
    const visible = (el) => { const r = el.getBoundingClientRect(); const cs = getComputedStyle(el); return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none' }
    const sel = 'h1,h2,h3,h4,h5,h6,button,a,input,textarea,select,label,legend,summary,th,td,li,option,[role=tab],[role=menuitem],[role=option],[role=button],[role=link],[role=radio],[role=checkbox],[role=switch],[role=combobox],[role=heading],[role=dialog] p,p,span,div'
    for (const el of document.querySelectorAll(sel)) {
      if (!visible(el)) continue
      const t = norm(el.innerText || el.textContent)
      if (t && t.length <= 160) out.add(t)
      for (const a of ['aria-label', 'placeholder', 'title', 'value']) {
        const v = norm(el.getAttribute && el.getAttribute(a))
        if (v && v.length <= 160) out.add(v)
      }
    }
    const body = norm(document.body.innerText)
    return { items: Array.from(out), body }
  })
}

/** Does the snapshot contain this name? A name matches an exact item, or appears inside the page text (labels often sit in a longer line). Case and spacing are ignored. */
function hasName(snapshot, name) {
  const n = String(name).replace(/\s+/g, ' ').trim().toLowerCase()
  return snapshot.items.includes(n) || snapshot.body.includes(n)
}

/** Blur anything in `root` that looks like a real e-mail or phone number (anything not on the synthetic demo domain). Returns what was masked, as counts only. */
async function maskReal(page, root = 'body') {
  return page.evaluate((rootSel) => {
    const rootEl = document.querySelector(rootSel) || document.body
    const mailRe = /[\w.+-]+@[\w-]+(\.[\w-]+)+/g
    const phoneRe = /(\+?\d[\d\s().-]{8,}\d)/g
    const okMail = (m) => /@g2g-demo\.example$/i.test(m) || /@wf-test\.invalid$/i.test(m)
    let masked = 0
    const walker = document.createTreeWalker(rootEl, NodeFilter.SHOW_TEXT)
    const hits = []
    while (walker.nextNode()) {
      const node = walker.currentNode
      const t = node.nodeValue || ''
      const bad = (t.match(mailRe) || []).some((m) => !okMail(m)) || phoneRe.test(t)
      phoneRe.lastIndex = 0
      if (bad && node.parentElement) hits.push(node.parentElement)
    }
    for (const el of hits) { el.style.filter = 'blur(5px)'; masked++ }
    for (const input of rootEl.querySelectorAll('input')) {
      const v = input.value || ''
      if (((v.match(mailRe) || []).some((m) => !okMail(m))) || /(\+?\d[\d\s().-]{8,}\d)/.test(v)) { input.style.filter = 'blur(5px)'; masked++ }
    }
    return masked
  }, root)
}

module.exports = { acquireLock, launch, signedIn, settle, open, textSnapshot, hasName, maskReal, sleep, session, WEB, SHOTS, SESSION, fs, path }
