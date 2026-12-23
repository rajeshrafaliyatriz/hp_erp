/*
 * Keyboard-only check of the NEW Talent dialogs and sheets: can they be opened with Enter, does focus move into them and stay inside (no escape to the page behind), does
 * Tab reach every action, does Escape close them, does focus come back to the button that opened them, is there a visible focus indicator, do controls have names,
 * can the date and the reason of "My exit" be chosen without a mouse.
 *   node keyboard_states.cjs <label>
 * Same safety as a11y_states.cjs: sessions minted on the LOCAL clone, synthetic ".invalid" candidates only, every confirm is cancelled, nothing is saved or sent.
 * Output: ../2026-12-23/<label>/keyboard-states.json and one line per check on the console.
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const SESSION_DIR = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad'
const ORIGIN = process.env.ORIGIN || 'http://localhost:3000'
const label = process.argv[2] || 'keyboard-states'
const outDir = path.join(__dirname, '..', '2026-12-23', label)
fs.mkdirSync(outDir, { recursive: true })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const R = (route) => ORIGIN + '/module/talent-management/' + route
const report = { label, checks: [] }

async function ready(page, ms = 240000) {
  const start = Date.now()
  while (Date.now() - start < ms) {
    const ok = await page.evaluate(() => {
      const main = document.querySelector('main') || document.body
      const sk = Array.from(document.querySelectorAll('[class*="animate-pulse"], [data-slot="skeleton"], [class*="skeleton"]')).filter((el) => !el.closest('aside, nav, header')).length
      return main.innerText.trim().length > 80 && !/\bLoading\b/.test(main.innerText) && sk === 0
    }).catch(() => false)
    if (ok) { await sleep(2000); return true }
    await sleep(700)
  }
  return false
}

async function newPage(browser, who) {
  const sess = JSON.parse(fs.readFileSync(path.join(SESSION_DIR, `session_${who}.json`), 'utf8'))
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  await context.addCookies([{ name: 'gtg-session', value: '1', url: ORIGIN }])
  await context.addInitScript(([u, g]) => { try { localStorage.setItem('userData', u); localStorage.setItem('gtg-session', g) } catch (e) {} }, [JSON.stringify(sess.userData), JSON.stringify(sess.gtgSession)])
  return context.newPage()
}

/** What has the keyboard focus right now, and is it inside the open dialog? */
const focusInfo = (page) => page.evaluate(() => {
  const el = document.activeElement
  if (!el || el === document.body) return { tag: 'body', name: '', inside: false, indicator: false, topLayer: !!document.querySelector('[role="alertdialog"],[role="dialog"]') }
  const dlg = document.querySelector('[role="alertdialog"]') || document.querySelector('[role="dialog"]')
  const s = getComputedStyle(el)
  const name = (el.getAttribute('aria-label') || (el.labels && el.labels[0] && el.labels[0].innerText) || el.innerText || el.getAttribute('title') || el.getAttribute('placeholder') || '').replace(/\s+/g, ' ').trim().slice(0, 50)
  const indicator = (s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0) || (s.boxShadow && s.boxShadow !== 'none')
  return { tag: el.tagName.toLowerCase(), role: el.getAttribute('role') || '', name, inside: !!(dlg && dlg.contains(el)), indicator: !!indicator, topLayer: !!dlg }
})

// ONE marked trigger at a time: the check asks "is focus back on the marked element", and an earlier walk's mark left on its button made every later walk answer about the wrong button
const mark = (loc) => loc.evaluate((el) => { document.querySelectorAll('[data-kbd-trigger]').forEach((node) => node.removeAttribute('data-kbd-trigger')); el.setAttribute('data-kbd-trigger', '1') })
const isTrigger = (page) => page.evaluate(() => { const t = document.querySelector('[data-kbd-trigger="1"]'); return !!t && (document.activeElement === t || t.contains(document.activeElement)) })
const dialogCount = (page) => page.locator('[role="dialog"], [role="alertdialog"]').count()

/** Opens a dialog from its trigger with the keyboard, then walks Tab and Shift+Tab around it. */
async function walk(page, name, trigger, expectActions, opts = {}) {
  const c = { name }
  try {
    await mark(trigger)
    await trigger.focus()
    await page.keyboard.press(opts.key || 'Enter')
    await sleep(2500)
    c.opened = (await dialogCount(page)) > 0
    const first = await focusInfo(page)
    c.focusMovesIntoDialog = first.inside
    const seen = []
    const total = opts.tabs || 22
    for (let i = 0; i < total; i += 1) { await page.keyboard.press('Tab'); await sleep(120); seen.push(await focusInfo(page)) }
    c.sequence = seen.map((f) => `${f.tag}${f.role ? '[' + f.role + ']' : ''}:${f.name}`).filter((v, i, a) => a.indexOf(v) === i)
    c.staysInside = seen.every((f) => f.inside)
    c.noIndicator = seen.filter((f) => !f.indicator).map((f) => `${f.tag}:${f.name}`).filter((v, i, a) => a.indexOf(v) === i)
    c.noName = seen.filter((f) => ['button', 'a', 'input', 'select', 'textarea'].includes(f.tag) && !f.name).length
    const reached = (re) => seen.some((f) => re.test(`${f.tag}:${f.name}`))
    c.actionsReached = Object.fromEntries(expectActions.map((re) => [String(re), reached(re)]))
    const back = []
    for (let i = 0; i < 6; i += 1) { await page.keyboard.press('Shift+Tab'); await sleep(120); back.push(await focusInfo(page)) }
    c.shiftTabStaysInside = back.every((f) => f.inside)
    if (opts.beforeEscape) await opts.beforeEscape(c)
    // Escape closes the TOP layer: a question (alertdialog) laid over a dialog closes first and leaves the dialog under it, which is correct. So "closed" means the top layer
    // that was open is gone; how many layers are left is recorded, and a second Escape clears them so the next check starts clean.
    const topSelector = (await page.locator('[role="alertdialog"]').count()) > 0 ? '[role="alertdialog"]' : '[role="dialog"]'
    c.topLayer = topSelector.slice(7, -2)
    await page.keyboard.press('Escape'); await sleep(1500)
    const discard = page.getByRole('alertdialog').getByRole('button', { name: /discard|yes|leave/i })
    if (await discard.count()) { await discard.last().click(); await sleep(800) }
    c.escapeClosed = (await page.locator(topSelector).count()) === 0
    c.layersLeft = await dialogCount(page)
    c.focusReturnedToTrigger = await isTrigger(page)
    if (c.layersLeft > 0) { await page.keyboard.press('Escape'); await sleep(800); c.secondEscapeClearedTheRest = (await dialogCount(page)) === 0 }
  } catch (e) { c.error = String(e.message).split('\n')[0].slice(0, 200) }
  report.checks.push(c)
  const bad = ['focusMovesIntoDialog', 'staysInside', 'shiftTabStaysInside', 'escapeClosed', 'focusReturnedToTrigger'].filter((k) => c[k] === false)
  console.log(`${name.padEnd(28)} opened=${c.opened} problems=${JSON.stringify(bad)} actions=${JSON.stringify(c.actionsReached)} noIndicator=${JSON.stringify(c.noIndicator)} unnamed=${c.noName}${c.error ? ' ERR ' + c.error : ''}`)
  return c
}

async function main() {
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })

  // ---------------- admin
  const admin = await newPage(browser, 'admin')
  await admin.goto(R('administration'), { waitUntil: 'domcontentloaded', timeout: 240000 }); await ready(admin)
  await admin.getByRole('tab', { name: /templates/i }).or(admin.getByRole('button', { name: /^templates$/i })).first().click(); await sleep(3500); await ready(admin)
  await walk(admin, 'templates: new-template sheet', admin.getByRole('button', { name: /new template/i }), [/save template/i, /cancel/i, /bold/i, /textarea|letter text/i], { tabs: 30 })

  await admin.goto(R('recruitment'), { waitUntil: 'domcontentloaded', timeout: 240000 }); await ready(admin)
  const tab = admin.getByRole('tab', { name: /candidates/i }).or(admin.getByRole('button', { name: /^candidates$/i })).first()
  if (await tab.count()) { await tab.click(); await sleep(3000) }
  const tbl = admin.getByRole('button', { name: /table/i }).first()
  if (await tbl.count()) { await tbl.click().catch(() => {}); await sleep(2500) }
  await admin.getByPlaceholder(/search/i).first().fill("O'Neil"); await sleep(3500)
  const rows = admin.locator('tbody tr')
  const texts = await rows.allInnerTexts()
  if (!texts.length || texts.some((t) => !/O'Neil/.test(t))) throw new Error('safety stop: the search shows a row that is not a synthetic candidate')
  // keyboard selection of rows: focus the first row checkbox and press Space
  const firstBox = rows.nth(0).getByRole('checkbox')
  await firstBox.focus(); await admin.keyboard.press('Space'); await sleep(500)
  report.checks.push({ name: 'candidates: row checkbox ticked with Space', ticked: await firstBox.isChecked().catch(() => null) })
  console.log(`row checkbox ticked with Space: ${report.checks[report.checks.length - 1].ticked}`)
  await rows.nth(1).getByRole('checkbox').check(); await rows.nth(2).getByRole('checkbox').check()

  await walk(admin, 'bulk: assign recruiter', admin.getByRole('button', { name: /assign recruiter/i }), [/assign recruiter/i, /cancel/i])
  await walk(admin, 'bulk: add tag', admin.getByRole('button', { name: /add tag/i }), [/apply tags/i, /cancel/i, /add/i])
  await walk(admin, 'bulk: send e-mail (compose)', admin.getByRole('button', { name: /send email|send e-mail/i }), [/review and send/i, /cancel/i], {
    beforeEscape: async () => {},
  })
  // the confirm of the e-mail: fill, open with the keyboard, walk it
  await admin.getByRole('button', { name: /send email|send e-mail/i }).focus(); await admin.keyboard.press('Enter'); await sleep(2500)
  await admin.getByLabel(/^subject/i).fill('About your application, {candidate_name}')
  await admin.getByLabel(/^message/i).fill('Dear {candidate_name}, thank you for applying.')
  await walk(admin, 'bulk: e-mail confirm', admin.getByRole('button', { name: /review and send/i }), [/send e-mail/i, /cancel/i], { tabs: 8 })
  await admin.keyboard.press('Escape'); await sleep(800)
  await admin.context().close()

  // ---------------- employee: My exit with the keyboard only
  const emp = await newPage(browser, 'employee')
  await emp.goto(R('offboarding'), { waitUntil: 'domcontentloaded', timeout: 240000 }); await ready(emp)
  const c = { name: 'my exit: form by keyboard' }
  try {
    const date = emp.getByLabel('Last working day')
    await date.focus(); await emp.keyboard.press('Enter'); await sleep(900)
    c.calendarOpens = (await emp.locator('[role="grid"], [role="dialog"] [role="grid"], .rdp').count()) > 0
    for (let i = 0; i < 14; i += 1) { await emp.keyboard.press('ArrowRight'); await sleep(60) }
    await emp.keyboard.press('Enter'); await sleep(900)
    c.dateChosen = !/Choose a date/i.test(await date.innerText().catch(() => 'Choose a date'))
    const reason = emp.getByRole('combobox', { name: /reason for leaving/i })
    await reason.focus(); await emp.keyboard.press('Enter'); await sleep(700)
    await emp.keyboard.press('ArrowDown'); await emp.keyboard.press('Enter'); await sleep(700)
    c.reasonChosen = !/Choose a reason/i.test(await reason.innerText().catch(() => 'Choose a reason'))
    await emp.keyboard.press('Tab')
    report.checks.push(c)
    console.log(`my exit: calendar opens=${c.calendarOpens} date chosen=${c.dateChosen} reason chosen=${c.reasonChosen}`)
    await walk(emp, 'my exit: submit confirm', emp.getByRole('button', { name: /review and submit/i }), [/submit resignation/i, /cancel/i], { tabs: 8 })
  } catch (e) { c.error = String(e.message).split('\n')[0].slice(0, 200); report.checks.push(c); console.log('my exit ERR', c.error) }
  await emp.context().close()

  fs.writeFileSync(path.join(outDir, 'keyboard-states.json'), JSON.stringify(report, null, 2))
  await browser.close()
}
main().catch((e) => { console.error('ERR', e.message); fs.writeFileSync(path.join(outDir, 'keyboard-states.json'), JSON.stringify(report, null, 2)); process.exit(1) })
