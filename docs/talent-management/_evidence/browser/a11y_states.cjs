/*
 * Accessibility and small-screen check of the NEW Talent screens in their real states (a dialog open, a sheet open, a confirm open), with axe-core (WCAG 2.0/2.1/2.2 A and AA)
 * plus three checks axe does not do: sideways overflow of the page, controls that run off the screen, and touch targets under 24 x 24 CSS px (WCAG 2.5.8).
 *   node a11y_states.cjs <label> [vw] [vh]          default 1280 x 900;  phone: node a11y_states.cjs a11y-phone 390 844
 * It uses the sessions minted on the LOCAL clone (mint_session.php: admin and employee), never a password, and opens dialogs only to look: nothing is saved or sent
 * (every confirm is cancelled). Output: ../2026-12-23/<label>/ a11y-states.json + one screenshot per state.
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const AXE = fs.readFileSync('D:/dev/talent-e2e-db/axe/node_modules/axe-core/axe.min.js', 'utf8')

const SESSION_DIR = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad'
const ORIGIN = process.env.ORIGIN || 'http://localhost:3000'
const label = process.argv[2] || 'a11y-states'
const VW = Number(process.argv[3] || 1280)
const VH = Number(process.argv[4] || 900)
const outDir = path.join(__dirname, '..', '2026-12-23', label)
fs.mkdirSync(outDir, { recursive: true })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const R = (route) => ORIGIN + '/module/talent-management/' + route
const report = { label, viewport: `${VW}x${VH}`, states: [] }
let shotNo = 1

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

/** axe + small-screen metrics for whatever is on the screen right now (the open dialog when there is one). */
async function scan(page, name) {
  const entry = { name }
  try {
    await page.addScriptTag({ content: AXE }).catch(() => {})
    entry.axe = await page.evaluate(async () => {
      const r = await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] } })
      return r.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.length, sample: v.nodes.slice(0, 3).map((n) => n.target.join(' ').slice(0, 120)) }))
    })
    entry.seriousOrCritical = entry.axe.filter((v) => ['serious', 'critical'].includes(v.impact)).map((v) => `${v.id}x${v.nodes}`)
    Object.assign(entry, await page.evaluate(() => {
      const scope = document.querySelector('[role="alertdialog"]') || document.querySelector('[role="dialog"]') || document.querySelector('main') || document.body
      const visible = (el) => { const s = getComputedStyle(el); const r = el.getBoundingClientRect(); return s.visibility !== 'hidden' && s.display !== 'none' && r.width > 0 && r.height > 0 }
      const name = (el) => (el.getAttribute('aria-label') || el.innerText || el.getAttribute('title') || el.getAttribute('placeholder') || el.tagName).replace(/\s+/g, ' ').trim().slice(0, 40)
      const controls = Array.from(scope.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, [role=button], [role=tab], [role=checkbox], [role=combobox], [role=option], [role=switch]')).filter(visible)
      const small = controls.filter((el) => { const r = el.getBoundingClientRect(); return (r.width < 24 || r.height < 24) && !(el.tagName === 'A' && el.closest('p, li, span')) }).slice(0, 12).map((el) => `${el.tagName.toLowerCase()} "${name(el)}" ${Math.round(el.getBoundingClientRect().width)}x${Math.round(el.getBoundingClientRect().height)}`)
      const off = controls.filter((el) => { const r = el.getBoundingClientRect(); return r.right > window.innerWidth + 1 || r.left < -1 }).slice(0, 8).map((el) => `${el.tagName.toLowerCase()} "${name(el)}" right=${Math.round(el.getBoundingClientRect().right)}`)
      return { overflowX: document.documentElement.scrollWidth - window.innerWidth, controls: controls.length, smallTargets: small, offscreen: off, scopeIs: scope.getAttribute('role') || scope.tagName.toLowerCase() }
    }))
    await page.screenshot({ path: path.join(outDir, String(shotNo++).padStart(2, '0') + '-' + name + '.png') })
  } catch (e) { entry.error = String(e.message).slice(0, 200) }
  report.states.push(entry)
  console.log(`${name.padEnd(30)} axe=${entry.axe ? entry.axe.length : '?'} serious/critical=${JSON.stringify(entry.seriousOrCritical || [])} overflowX=${entry.overflowX} controls=${entry.controls} small=${(entry.smallTargets || []).length} offscreen=${(entry.offscreen || []).length}${entry.error ? ' ERR ' + entry.error : ''}`)
  return entry
}

async function attempt(name, fn) {
  try { await fn() } catch (e) { report.states.push({ name, error: String(e.message).slice(0, 240) }); console.log(`${name.padEnd(30)} NOT REACHED: ${String(e.message).split('\n')[0].slice(0, 150)}`) }
}

async function newPage(browser, who) {
  const sess = JSON.parse(fs.readFileSync(path.join(SESSION_DIR, `session_${who}.json`), 'utf8'))
  const context = await browser.newContext({ viewport: { width: VW, height: VH } })
  await context.addCookies([{ name: 'gtg-session', value: '1', url: ORIGIN }])
  await context.addInitScript(([u, g]) => { try { localStorage.setItem('userData', u); localStorage.setItem('gtg-session', g) } catch (e) {} }, [JSON.stringify(sess.userData), JSON.stringify(sess.gtgSession)])
  return context.newPage()
}

const closeAny = async (page) => {
  for (let i = 0; i < 3; i += 1) {
    await page.keyboard.press('Escape'); await sleep(600)
    const discard = page.getByRole('alertdialog').getByRole('button', { name: /discard|yes|leave/i })
    if (await discard.count()) { await discard.last().click(); await sleep(600) }
  }
}

async function adminStates(browser) {
  const page = await newPage(browser, 'admin')
  await attempt('templates-list', async () => {
    await page.goto(R('administration'), { waitUntil: 'domcontentloaded', timeout: 240000 }); await ready(page)
    await page.getByRole('tab', { name: /templates/i }).or(page.getByRole('button', { name: /^templates$/i })).first().click(); await sleep(3500); await ready(page)
    await scan(page, 'admin-templates-list')
  })
  await attempt('templates-sheet', async () => {
    await page.getByRole('button', { name: /new template/i }).click(); await sleep(3000)
    await page.getByLabel('Title').fill('Accessibility check template')
    await page.getByRole('textbox', { name: 'Letter text' }).fill('Dear {candidate_name},\n\nWe are pleased to offer you the role of {position}.\n\n- Salary: {salary}\n\nWarm regards')
    await sleep(6000)
    await scan(page, 'admin-templates-sheet')
    await closeAny(page)
  })
  await attempt('recruitment-bulk', async () => {
    await page.goto(R('recruitment'), { waitUntil: 'domcontentloaded', timeout: 240000 }); await ready(page)
    const tab = page.getByRole('tab', { name: /candidates/i }).or(page.getByRole('button', { name: /^candidates$/i })).first()
    if (await tab.count()) { await tab.click(); await sleep(3000) }
    const tbl = page.getByRole('button', { name: /table/i }).first()
    if (await tbl.count()) { await tbl.click().catch(() => {}); await sleep(2500) }
    await page.getByPlaceholder(/search/i).first().fill("O'Neil"); await sleep(3500)
    const rows = page.locator('tbody tr')
    const n = await rows.count()
    const texts = await rows.allInnerTexts()
    if (n === 0 || texts.some((t) => !/O'Neil/.test(t))) throw new Error('safety stop: the search shows a row that is not a synthetic candidate')
    for (let i = 0; i < Math.min(3, n); i += 1) await rows.nth(i).getByRole('checkbox').check()
    await sleep(800)
    await scan(page, 'admin-candidates-bulk-bar')
    await page.getByRole('button', { name: /assign recruiter/i }).click(); await sleep(3000)
    await scan(page, 'admin-bulk-assign-dialog')
    await page.getByRole('combobox', { name: /recruiter/i }).or(page.getByLabel(/^recruiter$/i)).first().click(); await sleep(800)
    await page.getByRole('option', { name: /Vivek Gajera/i }).click()
    await page.getByRole('button', { name: /^assign recruiter$/i }).last().click(); await sleep(1500)
    await scan(page, 'admin-bulk-assign-confirm')
    await closeAny(page)
    await page.getByRole('button', { name: /add tag/i }).click(); await sleep(2500)
    await page.getByLabel(/add a tag/i).fill('Priority'); await page.getByRole('button', { name: /^add$/i }).click(); await sleep(600)
    await scan(page, 'admin-bulk-tag-dialog')
    await closeAny(page)
    await page.getByRole('button', { name: /send email|send e-mail/i }).click(); await sleep(2500)
    await page.getByLabel(/^subject/i).fill('About your application, {candidate_name}')
    await page.getByLabel(/^message/i).fill('Dear {candidate_name},\n\nThank you for applying for {position} at {company_name}.')
    await scan(page, 'admin-bulk-email-dialog')
    await page.getByRole('button', { name: /review and send/i }).click(); await sleep(1500)
    await scan(page, 'admin-bulk-email-confirm')
    await closeAny(page)
  })
  await page.context().close()
}

async function employeeStates(browser) {
  const page = await newPage(browser, 'employee')
  const open = async (route, name) => { await page.goto(R(route), { waitUntil: 'domcontentloaded', timeout: 240000 }); await ready(page); await scan(page, name) }
  await attempt('my-talent', () => open('talent-dashboard', 'emp-my-talent'))
  await attempt('my-onboarding', () => open('onboarding', 'emp-my-onboarding'))
  await attempt('my-exit', async () => {
    await open('offboarding', 'emp-my-exit-form')
    await page.getByLabel('Last working day').click(); await sleep(800)
    const days = page.locator('[role="gridcell"] button:not([disabled]), button[name="day"]:not([disabled])')
    await days.nth((await days.count()) - 1).click(); await sleep(800)
    await page.getByRole('combobox', { name: /reason for leaving/i }).click().catch(async () => { await page.getByText('Choose a reason').click() }); await sleep(600)
    await page.getByRole('option', { name: 'Relocation' }).click()
    await page.getByRole('button', { name: /review and submit/i }).click(); await sleep(1500)
    await scan(page, 'emp-my-exit-confirm')
    await closeAny(page)
  })
  await attempt('internal-jobs', async () => {
    await open('mobility-and-succession', 'emp-internal-jobs')
    const job = page.getByText('Senior Developer (E2E)').first()
    if (await job.count()) { await job.click(); await sleep(2500); await scan(page, 'emp-internal-job-panel'); await closeAny(page) }
  })
  await attempt('my-performance', () => open('performance-reviews-and-appraisals', 'emp-my-performance'))
  await attempt('my-compensation', () => open('compensation', 'emp-my-compensation'))
  await page.context().close()
}

async function main() {
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  await adminStates(browser)
  await employeeStates(browser)
  fs.writeFileSync(path.join(outDir, 'a11y-states.json'), JSON.stringify(report, null, 2))
  await browser.close()
}
main().catch((e) => { console.error('ERR', e.message); fs.writeFileSync(path.join(outDir, 'a11y-states.json'), JSON.stringify(report, null, 2)); process.exit(1) })
