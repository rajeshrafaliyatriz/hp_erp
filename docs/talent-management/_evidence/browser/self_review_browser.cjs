/*
 * The Employee's self-review sheet on "My performance", in a real browser (Playwright, headless Chromium) against the LOCAL clone, 23 Dec 2026.
 *   node self_review_browser.cjs <label> [vw] [vh]       default 1280 x 900;  phone: node self_review_browser.cjs self-review-phone 390 844
 * Needs: the Employee session of mint_session.php, the two reviews of seed_self_review.php (user 63, tenant 6: a 10-point one with nothing saved, a 3-point one with a saved 2.4 and
 * some words), the backend on 127.0.0.1:8000 and the front end on :3000. Source e2e_env.sh in the shell first (the one step that moves a review on runs php through it).
 * The only writes are to the clone: the Employee's own self-review of the two seeded reviews and, to show the closed review, a change of that review's stage through
 * `seed_self_review.php --stage` (put back afterwards). No password. Request URLs are printed without their query (the app puts the token there).
 *
 * The local backend is single-threaded and slow (a save can take seconds) and the front end is a SHARED `next dev` that rebuilds when anybody edits a file, which reloads the page
 * under the test. So every wait is a poll with a long limit, and a check during which the page was reloaded is run once more (and says so) instead of being called a failure.
 * Output: ../2026-12-23/<label>/ self-review.json, one screenshot per state, and one line per check on the console.
 */
const fs = require('fs')
const path = require('path')
const { execFileSync } = require('child_process')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const AXE = fs.readFileSync('D:/dev/talent-e2e-db/axe/node_modules/axe-core/axe.min.js', 'utf8')

const SESSION_DIR = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad'
const SEED = path.join(__dirname, '..', 'e2e', 'seed_self_review.php')
const ORIGIN = process.env.ORIGIN || 'http://localhost:3000'
const label = process.argv[2] || 'self-review'
const VW = Number(process.argv[3] || 1280)
const VH = Number(process.argv[4] || 900)
const outDir = path.join(__dirname, '..', '2026-12-23', label)
fs.mkdirSync(outDir, { recursive: true })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const bare = (u) => u.split('?')[0].replace(/^https?:\/\/[^/]+/, '')
const ROUTE = ORIGIN + '/module/talent-management/performance-reviews-and-appraisals'
const TEN = 'E2E self-review check (10 points)'
const THREE = 'E2E self-review check (3 points)'
const report = { label, viewport: `${VW}x${VH}`, checks: [], puts: [], problems: [], reloads: 0 }
let shotNo = 1
let loads = 0

const say = (name, ok, detail) => {
  report.checks.push({ name, ok, detail })
  console.log(`${ok === true ? 'PASS' : ok === false ? 'FAIL' : 'INFO'}  ${name}${detail ? ' :: ' + (typeof detail === 'string' ? detail : JSON.stringify(detail)).slice(0, 360) : ''}`)
}
const shot = (page, name) => page.screenshot({ path: path.join(outDir, String(shotNo++).padStart(2, '0') + '-' + name + '.png') })

/** Polls `fn` until it returns something truthy; returns it, or the last falsy value after `ms`. */
async function until(fn, ms = 60000, step = 400) {
  const start = Date.now()
  let last
  while (Date.now() - start < ms) {
    last = await fn().catch(() => false)
    if (last) return last
    await sleep(step)
  }
  return last
}

async function ready(page, ms = 240000) {
  const ok = await until(() => page.evaluate(() => {
    const main = document.querySelector('main') || document.body
    const sk = Array.from(document.querySelectorAll('[class*="animate-pulse"], [data-slot="skeleton"], [class*="skeleton"]')).filter((el) => !el.closest('aside, nav, header')).length
    return main.innerText.trim().length > 80 && !/\bLoading\b/.test(main.innerText) && sk === 0 && document.querySelectorAll('h3[data-review-heading]').length > 0
  }), ms, 700)
  await sleep(1500)
  return Boolean(ok)
}

const seed = (...args) => execFileSync('php', [SEED, ...args], { encoding: 'utf8', env: process.env }).trim()
const reviewIds = () => {
  const found = []
  for (const line of seed('--show').split('\n')) {
    const m = line.match(/^review (\d+) cycle \d+ stage (\w+)/)
    if (m) found.push(Number(m[1]))
  }
  return found.sort((a, b) => a - b)
}

const row = (page, cycle) => page.locator('ul > li').filter({ has: page.locator('h3[data-review-heading]') }).filter({ hasText: cycle }).first()
const opener = (page, cycle) => row(page, cycle).getByRole('button', { name: /self-review/i })
const sheet = (page) => page.getByRole('dialog', { name: 'Your self-review' })
const ratingBox = (page) => sheet(page).getByRole('combobox', { name: 'Your rating' })
const commentsBox = (page) => sheet(page).getByRole('textbox', { name: 'Your comments' })
const saveButton = (page) => sheet(page).getByRole('button', { name: 'Save', exact: true })
const cancelButton = (page) => sheet(page).getByRole('button', { name: 'Cancel', exact: true })
const question = (page) => page.getByRole('alertdialog')
const sendButton = (page) => sheet(page).getByRole('button', { name: 'Send to my manager' })
const sheetIsOpen = (page) => sheet(page).isVisible().catch(() => false)

const focusInfo = (page) => page.evaluate(() => {
  const el = document.activeElement
  if (!el || el === document.body) return { tag: 'body', name: '', heading: '' }
  const name = (el.getAttribute('aria-label') || (el.labels && el.labels[0] && el.labels[0].innerText) || el.innerText || '').replace(/\s+/g, ' ').trim().slice(0, 60)
  const li = el.closest('li')
  const hd = li && li.querySelector('h3[data-review-heading]')
  const own = el.matches && el.matches('h3[data-review-heading]') ? el.innerText.trim() : ''
  const s = getComputedStyle(el)
  return { tag: el.tagName.toLowerCase(), role: el.getAttribute('role') || '', name, heading: own || (hd ? hd.innerText.trim() : ''), indicator: (s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0) || (s.boxShadow && s.boxShadow !== 'none') }
})

async function scan(page, name) {
  const entry = { name }
  await page.addScriptTag({ content: AXE }).catch(() => {})
  entry.axe = await page.evaluate(async () => {
    const r = await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] } })
    return r.violations.map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.length, sample: v.nodes.slice(0, 2).map((n) => n.target.join(' ').slice(0, 100)) }))
  })
  Object.assign(entry, await page.evaluate(() => {
    const scope = document.querySelector('[role="alertdialog"]') || document.querySelector('[role="dialog"]') || document.body
    const visible = (el) => { const s = getComputedStyle(el); const r = el.getBoundingClientRect(); return s.visibility !== 'hidden' && s.display !== 'none' && r.width > 0 && r.height > 0 }
    const nm = (el) => (el.getAttribute('aria-label') || el.innerText || el.tagName).replace(/\s+/g, ' ').trim().slice(0, 40)
    const controls = Array.from(scope.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, [role=button], [role=combobox]')).filter(visible)
    return {
      scopeIs: scope.getAttribute('role') || scope.tagName.toLowerCase(),
      overflowX: document.documentElement.scrollWidth - window.innerWidth,
      controls: controls.length,
      smallTargets: controls.filter((el) => { const r = el.getBoundingClientRect(); return r.width < 24 || r.height < 24 }).slice(0, 8).map((el) => `${el.tagName.toLowerCase()} "${nm(el)}" ${Math.round(el.getBoundingClientRect().width)}x${Math.round(el.getBoundingClientRect().height)}`),
      offscreen: controls.filter((el) => { const r = el.getBoundingClientRect(); return r.right > window.innerWidth + 1 || r.left < -1 }).slice(0, 8).map((el) => `${el.tagName.toLowerCase()} "${nm(el)}"`),
    }
  }))
  entry.seriousOrCritical = entry.axe.filter((v) => ['serious', 'critical'].includes(v.impact)).map((v) => `${v.id}x${v.nodes}`)
  const ok = entry.scopeIs !== 'body' && entry.seriousOrCritical.length === 0 && entry.smallTargets.length === 0 && entry.offscreen.length === 0 && entry.overflowX <= 0
  report.checks.push({ name: 'axe+size: ' + name, ok, detail: entry })
  console.log(`${ok ? 'PASS' : 'FAIL'}  axe+size ${name} (in the ${entry.scopeIs}): violations=${entry.axe.length} serious/critical=${JSON.stringify(entry.seriousOrCritical)} overflowX=${entry.overflowX} small=${JSON.stringify(entry.smallTargets)} offscreen=${JSON.stringify(entry.offscreen)}`)
  return entry
}

/** Runs a check; if the page was RELOADED while it ran (the shared dev server rebuilt), it is run once more from a fresh page and says so. */
async function attempt(page, name, fn) {
  for (let round = 1; round <= 2; round += 1) {
    const before = loads
    let failure = null
    try { await fn() } catch (e) { failure = String(e.message).split('\n')[0].slice(0, 220) }
    if (loads !== before && round === 1) {
      report.reloads += 1
      say(name + ': the page was reloaded while this ran (the shared dev server rebuilt): running it once more', null)
      await page.goto(ROUTE, { waitUntil: 'domcontentloaded', timeout: 240000 })
      await ready(page)
      continue
    }
    if (failure) say(name, false, 'NOT REACHED: ' + failure)
    return
  }
}

async function openSheetOf(page, cycle) {
  await opener(page, cycle).click()
  await sheet(page).waitFor({ state: 'visible', timeout: 30000 })
  await sleep(800)
}

async function chooseRating(page, wanted) {
  await ratingBox(page).click()
  await sleep(500)
  await page.getByRole('option', { name: wanted, exact: true }).click()
  await sleep(500)
}

async function main() {
  const sess = JSON.parse(fs.readFileSync(path.join(SESSION_DIR, 'session_employee.json'), 'utf8'))
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: VW, height: VH } })
  await context.addCookies([{ name: 'gtg-session', value: '1', url: ORIGIN }])
  await context.addInitScript(([u, g]) => { try { localStorage.setItem('userData', u); localStorage.setItem('gtg-session', g) } catch (e) {} }, [JSON.stringify(sess.userData), JSON.stringify(sess.gtgSession)])
  const page = await context.newPage()
  page.on('load', () => { loads += 1 })
  // every write of the self-review: the PUT of Save and the POST of "Send to my manager", in the order the page sent them
  const isWrite = (r) => (r.method() === 'PUT' && /\/performance\/reviews\/\d+$/.test(bare(r.url()))) || (r.method() === 'POST' && /\/performance\/reviews\/\d+\/send-to-manager$/.test(bare(r.url())))
  page.on('request', (r) => {
    if (!isWrite(r)) return
    let body = null
    try { body = r.postDataJSON() } catch (e) { body = '(not json)' }
    report.puts.push({ method: r.method(), url: bare(r.url()), body, status: null, rawBody: r.postData() })
  })
  page.on('response', (r) => {
    if (isWrite(r.request())) { const p = report.puts.filter((x) => x.method === r.request().method() && x.url === bare(r.url()) && x.status === null).shift(); if (p) p.status = r.status() }
    else if (r.status() >= 400 && /\/api\//.test(r.url())) report.problems.push(`${r.status()} ${r.request().method()} ${bare(r.url())}`)
  })
  page.on('console', (m) => { if (m.type() === 'error') report.problems.push('console: ' + m.text().slice(0, 140).replace(/token=[^&\s]+/g, 'token=<hidden>')) })
  page.on('pageerror', (e) => report.problems.push('pageerror: ' + String(e.message).slice(0, 140)))

  const [idTen, idThree] = reviewIds()
  say('the two seeded reviews exist', Boolean(idTen && idThree), { idTen, idThree })

  await page.goto(ROUTE, { waitUntil: 'domcontentloaded', timeout: 240000 })
  await ready(page)
  await shot(page, 'list')

  await attempt(page, 'list: who is offered a button', async () => {
    const rows = await page.locator('ul > li').filter({ has: page.locator('h3[data-review-heading]') }).evaluateAll((els) => els.map((el) => ({ heading: el.querySelector('h3').innerText.trim(), buttons: Array.from(el.querySelectorAll('button')).map((b) => b.innerText.trim()).filter(Boolean) })))
    const ten = rows.find((r) => r.heading.includes('10 points'))
    const three = rows.find((r) => r.heading.includes('3 points'))
    const others = rows.filter((r) => !r.heading.includes('E2E self-review check'))
    say('a review at the self-review stage with nothing saved says "Write your self-review"', ten && (ten.buttons.includes('Write your self-review') || ten.buttons.includes('Edit your self-review')), ten)
    say('the 3-point review with words saved says "Edit your self-review"', three && three.buttons.includes('Edit your self-review'), three)
    say('a review past the self-review stage has no button', others.length > 0 && others.every((r) => !r.buttons.some((b) => /self-review/i.test(b))), others)
    const tenText = await row(page, TEN).innerText()
    const threeText = await row(page, THREE).innerText()
    say('the pill of a review with nothing saved reads "Waiting for your self-review"', /Waiting for your self-review/.test(tenText), tenText.replace(/\s+/g, ' ').slice(0, 140))
    say('the pill of a review with words saved reads "Saved, not sent to your manager yet"', /Saved, not sent to your manager yet/.test(threeText), threeText.replace(/\s+/g, ' ').slice(0, 170))
  })

  await attempt(page, 'sheet: what it shows', async () => {
    await openSheetOf(page, TEN)
    const text = await sheet(page).innerText()
    say('title and sentence', /Your self-review/.test(text) && /Rate your own work for E2E self-review check \(10 points\)\. You can save it as you go; your manager reads it only after you send it\./.test(text), text.replace(/\s+/g, ' ').slice(0, 200))
    say('Cancel is on; Save and Send to my manager are off while there is nothing to save or send', (await cancelButton(page).isEnabled()) && (await saveButton(page).isDisabled()) && (await sendButton(page).isDisabled()))
    await ratingBox(page).click()
    await sleep(600)
    const options = await page.getByRole('option').allInnerTexts()
    say('a 10-point cycle offers ten choices, the ends worded', options.length === 10 && options[0].trim() === '1 (lowest)' && options[9].trim() === '10 (highest)', options)
    await shot(page, 'sheet-with-choices-open')
    await page.keyboard.press('Escape')
    await sleep(900)
    say('Escape on the open choices closes only the choices, the sheet stays and asks nothing', (await sheetIsOpen(page)) && (await question(page).count()) === 0)
    const expanded = await ratingBox(page).getAttribute('aria-expanded')
    say('and the choices really are closed, focus back on the rating box', expanded === 'false' && (await focusInfo(page)).name.includes('rating'), { expanded, focus: await focusInfo(page) })
    await shot(page, 'sheet')
    await scan(page, 'sheet-open')
  })

  await attempt(page, 'focus: Escape with nothing changed closes at once and gives focus back', async () => {
    if (!(await sheetIsOpen(page))) await openSheetOf(page, TEN)
    await page.keyboard.press('Escape')
    await until(async () => !(await sheetIsOpen(page)), 10000)
    const f = await focusInfo(page)
    say('the sheet is gone, no question asked', !(await sheetIsOpen(page)) && (await question(page).count()) === 0)
    say('focus is on the button that opened it, in that review\'s row', f.tag === 'button' && /self-review/i.test(f.name) && f.heading.includes('10 points'), f)
  })

  await attempt(page, 'discard flow: a change, Cancel, the question, keep, Escape, discard', async () => {
    const putsBefore = report.puts.length
    await openSheetOf(page, TEN)
    await chooseRating(page, '6')
    await commentsBox(page).fill('A sentence that will be discarded.')
    say('Save is on once something changed', await saveButton(page).isEnabled())
    say('and so is Send to my manager (a rating and words are there to send)', await sendButton(page).isEnabled())
    // Escape on the open choices must not ask anything even with words typed: it only closes the choices
    await ratingBox(page).click()
    await sleep(500)
    await page.keyboard.press('Escape')
    await sleep(800)
    say('with words typed, Escape on the open choices still only closes the choices (no question)', (await sheetIsOpen(page)) && (await question(page).count()) === 0)
    await cancelButton(page).click()
    await question(page).waitFor({ state: 'visible', timeout: 10000 })
    const qText = await question(page).innerText()
    say('the question is "Discard your changes?"', /Discard your changes\?/.test(qText), qText.replace(/\s+/g, ' ').slice(0, 140))
    await shot(page, 'discard-question')
    await scan(page, 'discard-question')
    await question(page).getByRole('button', { name: 'Cancel' }).click()
    await sleep(900)
    const f = await focusInfo(page)
    say('Cancel on the question keeps the sheet and every word', (await sheetIsOpen(page)) && (await commentsBox(page).inputValue()) === 'A sentence that will be discarded.')
    say('and puts focus back on the sheet\'s Cancel, which asked', f.name === 'Cancel', f)
    await page.keyboard.press('Escape')
    await question(page).waitFor({ state: 'visible', timeout: 10000 })
    say('Escape asks the same question', true)
    await question(page).getByRole('button', { name: 'Discard changes' }).click()
    await until(async () => !(await sheetIsOpen(page)), 10000)
    await sleep(600)
    const g = await focusInfo(page)
    say('Discard closes the sheet and focus lands on the opener, not on the Cancel that asked', !(await sheetIsOpen(page)) && g.tag === 'button' && /self-review/i.test(g.name) && g.heading.includes('10 points'), g)
    say('nothing was sent', report.puts.length === putsBefore, report.puts.length - putsBefore)
  })

  await attempt(page, 'save: a rating and comments', async () => {
    await openSheetOf(page, TEN)
    await chooseRating(page, '7')
    await commentsBox(page).fill('Delivered the self-review check on time.')
    const before = report.puts.length
    await saveButton(page).click()
    await sleep(400)
    const mid = await sheet(page).innerText().catch(() => '')
    say('while it is saved the button says Saving…', /Saving/.test(mid), mid.includes('Saving') ? 'Saving… seen' : 'not seen')
    await page.keyboard.press('Escape')
    await sleep(500)
    say('and Escape does not close the sheet while it is being saved', (await sheetIsOpen(page)) || report.puts[before]?.status != null)
    await until(async () => report.puts[before] && report.puts[before].status != null, 90000)
    await until(async () => !(await sheetIsOpen(page)), 30000)
    const put = report.puts[before]
    say('one PUT to that review with exactly self_rating and self_comments, answered 200', report.puts.length === before + 1 && put && put.status === 200 && JSON.stringify(Object.keys(put.body).sort()) === JSON.stringify(['self_comments', 'self_rating']) && put.body.self_rating === 7 && put.body.self_comments === 'Delivered the self-review check on time.', put)
    const notice = await until(async () => /Saved\. Press Send to my manager when it is ready\./.test(await page.locator('main').innerText()), 30000)
    say('a plain notice says it was saved', Boolean(notice))
    const f = await until(async () => { const x = await focusInfo(page); return x.tag === 'button' && x.name === 'Edit your self-review' ? x : false }, 20000)
    say('focus is back on the opener, which now says Edit your self-review', Boolean(f) && f.heading.includes('10 points'), f || (await focusInfo(page)))
    const rowText = await row(page, TEN).innerText()
    say('the row shows what was saved', /7/.test(rowText) && /Delivered the self-review check on time\./.test(rowText), rowText.replace(/\s+/g, ' ').slice(0, 220))
    say('and its pill now reads "Saved, not sent to your manager yet"', /Saved, not sent to your manager yet/.test(rowText))
    await shot(page, 'after-save')
  })

  await attempt(page, 'a saved rating that is not a whole point is its own choice and survives an edit of the words', async () => {
    await openSheetOf(page, THREE)
    const shown = (await ratingBox(page).innerText()).trim()
    say('the box shows the rating HR keyed, as it was', /2\.4/.test(shown), shown)
    await ratingBox(page).click()
    await sleep(600)
    const options = await page.getByRole('option').allInnerTexts()
    say('three points plus the keyed one, in order', options.length === 4 && /2\.4/.test(options[2]), options)
    await page.keyboard.press('Escape')
    await sleep(800)
    say('the sheet is still open after Escape on the choices, Save still off', (await sheetIsOpen(page)) && (await saveButton(page).isDisabled()))
    await commentsBox(page).fill('Written by HR from a paper form. Confirmed by me.')
    const before = report.puts.length
    await saveButton(page).click()
    await until(async () => report.puts[before] && report.puts[before].status != null, 90000)
    await until(async () => !(await sheetIsOpen(page)), 30000)
    const put = report.puts[before]
    say('the keyed rating goes back unchanged', put && put.status === 200 && put.body.self_rating === 2.4 && put.body.self_comments === 'Written by HR from a paper form. Confirmed by me.', put)
    await until(async () => /Saved\./.test(await page.locator('main').innerText()), 20000)
  })

  await attempt(page, 'keyboard only: Enter opens, Tab stays inside, Escape closes, focus returns', async () => {
    await until(async () => (await opener(page, TEN).count()) > 0, 30000)
    await opener(page, TEN).focus()
    await page.keyboard.press('Enter')
    await sheet(page).waitFor({ state: 'visible', timeout: 30000 })
    await sleep(900)
    const first = await focusInfo(page)
    const seen = []
    for (let i = 0; i < 8; i += 1) { await page.keyboard.press('Tab'); await sleep(150); seen.push(await focusInfo(page)) }
    const names = seen.map((f) => `${f.tag}:${f.name}`)
    say('focus moves into the sheet and Tab walks rating, comments, Cancel, Close and round again', seen.every((f) => f.tag !== 'body') && ['Your rating', 'Your comments', 'Cancel'].every((n) => names.some((x) => x.includes(n))), { first: `${first.tag}:${first.name}`, names: names.filter((v, i, a) => a.indexOf(v) === i) })
    say('every stop has a visible focus indicator', seen.every((f) => f.indicator), seen.filter((f) => !f.indicator).map((f) => f.name))
    // the rating list with the keyboard alone: open, move, choose
    await ratingBox(page).focus()
    await page.keyboard.press('Enter')
    await sleep(600)
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Enter')
    await sleep(800)
    const chosen = (await ratingBox(page).innerText()).trim()
    say('the rating can be chosen with the keyboard alone', /\d/.test(chosen) && chosen !== 'Choose a rating', chosen)
    await page.keyboard.press('Escape')
    await sleep(600)
    if (await question(page).count()) {
      await question(page).getByRole('button', { name: 'Discard changes' }).click()
    }
    await until(async () => !(await sheetIsOpen(page)), 10000)
    await sleep(600)
    const f = await focusInfo(page)
    say('Escape closes it (after the discard question, since a rating was chosen) and focus is on the opener', !(await sheetIsOpen(page)) && f.tag === 'button' && /self-review/i.test(f.name), f)
  })

  await attempt(page, 'the manager has the review now: a 403 shows what is saved, read only', async () => {
    await openSheetOf(page, TEN)
    await commentsBox(page).fill('Delivered the self-review check on time. One more sentence typed after the manager took the review.')
    seed('--stage', String(idTen), 'manager_review')
    try {
      const before = report.puts.length
      await saveButton(page).click()
      await until(async () => report.puts[before] && report.puts[before].status != null, 90000)
      await until(async () => /closed/.test(await sheet(page).innerText().catch(() => '')), 30000)
      const text = await sheet(page).innerText()
      say('the top says it is closed, in the server\'s words, and the PUT was a 403', /Your self-review is closed: your manager has your review now\./.test(text) && report.puts[before].status === 403, text.replace(/\s+/g, ' ').slice(0, 260))
      say('what was saved is shown read only, and what was typed is kept in a box that cannot be edited', /Your rating/.test(text) && /What you wrote, which was not saved/.test(text) && (await sheet(page).getByRole('textbox', { name: 'What you wrote, which was not saved' }).getAttribute('readonly')) !== null)
      say('the only action is Close', (await sheet(page).getByRole('button', { name: 'Close', exact: true }).count()) >= 1 && (await saveButton(page).count()) === 0)
      await shot(page, 'closed-403')
      await scan(page, 'closed-403')
      // the list behind has been asked again: the row stops offering the button
      // NOT getByRole here: while the sheet is open everything behind it is aria-hidden and a role query would say "no button" at once, before the list was asked again
      const gone = await until(async () => (await row(page, TEN).locator('button', { hasText: /self-review/i }).count()) === 0, 90000)
      say('the list behind was asked again: that review no longer offers the button', Boolean(gone))
      await sheet(page).getByRole('button', { name: 'Close', exact: true }).first().click()
      await until(async () => !(await sheetIsOpen(page)), 10000)
      await sleep(800)
      const f = await focusInfo(page)
      say('closing asks nothing, and focus is on that review\'s heading (its button is gone)', (await question(page).count()) === 0 && f.heading.includes('10 points'), f)
    } finally {
      seed('--stage', String(idTen), 'self_review')
    }
  })

  // the page has not heard that the review was put back at the self-review stage after the closed-review check: load it afresh HERE, outside the check, so that this own navigation is
  // not mistaken for a reload by the shared dev server
  await page.goto(ROUTE, { waitUntil: 'domcontentloaded', timeout: 240000 })
  await ready(page)
  await attempt(page, 'send: unsaved words are saved first, then the review goes to the manager', async () => {
    await openSheetOf(page, TEN)
    await commentsBox(page).fill('Delivered the self-review check on time. Edited just before sending.')
    const before = report.puts.length
    await sendButton(page).click()
    await question(page).waitFor({ state: 'visible', timeout: 10000 })
    const qText = await question(page).innerText()
    say('the question asks before anything is sent', /Send your self-review to your manager\?/.test(qText) && /Your manager can read it as soon as you send it, and you can no longer change it\./.test(qText), qText.replace(/\s+/g, ' ').slice(0, 200))
    say('and nothing was sent yet', report.puts.length === before)
    await shot(page, 'send-question')
    await scan(page, 'send-question')
    await question(page).getByRole('button', { name: 'Cancel' }).click()
    await sleep(900)
    const f1 = await focusInfo(page)
    say('Cancel keeps the sheet and every word, and focus is back on Send to my manager', (await sheetIsOpen(page)) && (await commentsBox(page).inputValue()).endsWith('Edited just before sending.') && f1.name.includes('Send to my manager'), f1)
    say('still nothing sent', report.puts.length === before)
    await sendButton(page).click()
    await question(page).waitFor({ state: 'visible', timeout: 10000 })
    await question(page).getByRole('button', { name: 'Send to my manager' }).click()
    await sleep(600)
    const mid = await sheet(page).innerText().catch(() => '')
    say('while it goes the button says Sending… and the sheet cannot be closed', /Sending/.test(mid), mid.includes('Sending') ? 'Sending… seen' : 'not seen')
    await until(async () => report.puts.slice(before).length >= 2 && report.puts.slice(before).every((p) => p.status !== null), 150000)
    await until(async () => !(await sheetIsOpen(page)), 30000)
    const sent = report.puts.slice(before)
    say('the words were saved first (PUT) and then the review was sent (POST), in that order, both answered 200', sent.length === 2 && sent[0].method === 'PUT' && sent[1].method === 'POST' && sent.every((p) => p.status === 200), sent.map((p) => `${p.method} ${p.url.replace('/api/performance/reviews/', '')} ${p.status}`))
    say('the PUT carries exactly the two fields; the POST carries no body at all', sent.length === 2 && JSON.stringify(Object.keys(sent[0].body || {}).sort()) === JSON.stringify(['self_comments', 'self_rating']) && (sent[1].rawBody === null || sent[1].rawBody === '' || sent[1].rawBody === '{}'), { putKeys: Object.keys((sent[0] || {}).body || {}), postBody: (sent[1] || {}).rawBody })
    const notice = await until(async () => /Sent\. Your manager can read your self-review now\./.test(await page.locator('main').innerText()), 30000)
    say('a plain notice says it was sent', Boolean(notice))
    const gone = await until(async () => (await row(page, TEN).locator('button', { hasText: /self-review/i }).count()) === 0, 60000)
    const rowText = await row(page, TEN).innerText()
    say('the row has no button any more and reads the manager\'s stage', Boolean(gone) && /With your manager/.test(rowText) && !/Saved, not sent/.test(rowText), rowText.replace(/\s+/g, ' ').slice(0, 200))
    const f2 = await until(async () => { const x = await focusInfo(page); return x.tag === 'h3' && x.heading.includes('10 points') ? x : false }, 15000)
    say('focus is on the review\'s heading (its button is gone)', Boolean(f2), f2 || (await focusInfo(page)))
    await shot(page, 'after-send')
  })

  await attempt(page, 'send: nothing unsaved, only the review goes', async () => {
    await openSheetOf(page, THREE)
    say('Send is on and Save is off (everything is saved)', (await sendButton(page).isEnabled()) && (await saveButton(page).isDisabled()))
    const before = report.puts.length
    await sendButton(page).click()
    await question(page).waitFor({ state: 'visible', timeout: 10000 })
    await question(page).getByRole('button', { name: 'Send to my manager' }).click()
    await until(async () => report.puts.length > before && report.puts[before].status !== null, 150000)
    await until(async () => !(await sheetIsOpen(page)), 30000)
    const sent = report.puts.slice(before)
    say('exactly one request: the POST, answered 200, and no PUT', sent.length === 1 && sent[0].method === 'POST' && sent[0].status === 200, sent.map((p) => `${p.method} ${p.status}`))
    const gone = await until(async () => (await row(page, THREE).locator('button', { hasText: /self-review/i }).count()) === 0, 60000)
    say('that row no longer offers a button either', Boolean(gone))
  })

  await attempt(page, 'requests', async () => {
    const unexpected = report.problems.filter((p) => !/^403 PUT .*performance\/reviews\//.test(p) && !/^console: Failed to load resource: the server responded with a status of 403/.test(p))
    say('no failed request other than the one refused save (403)', unexpected.length === 0, unexpected)
  })

  fs.writeFileSync(path.join(outDir, 'self-review.json'), JSON.stringify(report, null, 2))
  await browser.close()
  const failed = report.checks.filter((c) => c.ok === false)
  console.log(`\n${report.checks.length} checks, ${failed.length} failed, ${report.reloads} page reload(s) met and repeated${failed.length ? ': ' + failed.map((c) => c.name).join(' | ') : ''}`)
}

main().catch((e) => { console.error('RUN FAILED', String(e.message).slice(0, 300)); try { seed('--stage', String(reviewIds()[0]), 'self_review') } catch (x) {} process.exit(1) })
