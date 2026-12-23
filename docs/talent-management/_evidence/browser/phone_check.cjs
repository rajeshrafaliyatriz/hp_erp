/*
 * Does the Templates sheet, and the Recruitment bulk bar, fit a 390 x 844 phone? Measures the right edge of every control (a control past the screen edge is a defect)
 * and takes a screenshot of each.   node phone_check.cjs [label] [vw] [vh]
 * LOCAL clone session only; nothing is saved or sent (the sheet is opened and closed again with Escape; candidates are the synthetic O'Neil rows, ticked, never acted on).
 * Output: ../2026-12-23/<label>/phone-check.json + two screenshots.
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const SESSION_DIR = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad'
const ORIGIN = process.env.ORIGIN || 'http://localhost:3000'
const label = process.argv[2] || 'phone-after'
const VW = Number(process.argv[3] || 390)
const VH = Number(process.argv[4] || 844)
const outDir = path.join(__dirname, '..', '2026-12-23', label)
fs.mkdirSync(outDir, { recursive: true })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const report = { label, viewport: `${VW}x${VH}`, checks: [] }

async function settle(page, ms = 240000) {
  const start = Date.now()
  while (Date.now() - start < ms) {
    const ok = await page.evaluate(() => (document.querySelector('main') || document.body).innerText.length > 300).catch(() => false)
    if (ok) break
    await sleep(1000)
  }
  await sleep(3000)
}

/** Every visible control inside `root` whose right edge is past the screen, with how far. */
const overflowing = (page, rootSelector) => page.evaluate(([sel, vw]) => {
  const root = document.querySelector(sel) || document.body
  const out = []
  for (const el of root.querySelectorAll('button, input, textarea, select, [role="combobox"], [role="toolbar"], iframe, label, h1, h2, h3, p')) {
    const r = el.getBoundingClientRect()
    if (r.width === 0 || r.height === 0) continue
    const style = getComputedStyle(el)
    if (style.visibility === 'hidden' || style.display === 'none') continue
    if (r.right > vw + 1 || r.left < -1) out.push({ tag: el.tagName.toLowerCase(), name: (el.getAttribute('aria-label') || el.innerText || el.id || '').replace(/\s+/g, ' ').trim().slice(0, 40), left: Math.round(r.left), right: Math.round(r.right) })
  }
  return { count: out.length, items: out.slice(0, 12), scrollW: document.documentElement.scrollWidth, innerW: window.innerWidth }
}, [rootSelector, VW])

async function main() {
  const sess = JSON.parse(fs.readFileSync(path.join(SESSION_DIR, 'session_admin.json'), 'utf8'))
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: VW, height: VH } })
  await context.addCookies([{ name: 'gtg-session', value: '1', url: ORIGIN }])
  await context.addInitScript(([u, g]) => { try { localStorage.setItem('userData', u); localStorage.setItem('gtg-session', g) } catch (e) {} }, [JSON.stringify(sess.userData), JSON.stringify(sess.gtgSession)])
  const page = await context.newPage()

  // 1. the Templates sheet
  await page.goto(ORIGIN + '/module/talent-management/administration', { waitUntil: 'domcontentloaded', timeout: 240000 })
  await settle(page)
  await page.getByRole('tab', { name: /templates/i }).or(page.getByRole('button', { name: /^templates$/i })).first().click()
  await sleep(4000)
  await page.getByRole('button', { name: /new template/i }).click()
  await sleep(4000)
  await page.getByRole('textbox', { name: 'Title' }).fill('Phone width check')
  await page.getByRole('textbox', { name: 'Letter text' }).fill('Dear {candidate_name},\n\nWe are pleased to offer you the position of {position}.')
  // the preview is asked for a moment after the typing stops: wait for its frame (up to 20 s) before measuring
  for (let i = 0; i < 20; i += 1) { if (await page.locator('[role="dialog"] iframe').count()) break; await sleep(1000) }
  await sleep(1500)
  const sheet = await overflowing(page, '[role="dialog"]')
  const frame = await page.evaluate(() => { const f = document.querySelector('[role="dialog"] iframe'); if (!f) return null; const pane = f.parentElement.getBoundingClientRect(); const fr = f.getBoundingClientRect(); return { paneWidth: Math.round(pane.width), frameVisibleWidth: Math.round(fr.width), transform: getComputedStyle(f).transform } })
  report.checks.push({ name: 'Templates sheet', ...sheet, preview: frame, ok: sheet.count === 0 && sheet.scrollW <= sheet.innerW })
  await page.screenshot({ path: path.join(outDir, '01-templates-sheet.png'), fullPage: false })
  await page.keyboard.press('Escape'); await sleep(800)
  // there is something typed: the question appears; leave it with Discard (nothing was saved)
  const discard = page.getByRole('alertdialog').getByRole('button', { name: /discard/i })
  if (await discard.count()) { await discard.click(); await sleep(800) }

  // 2. the Recruitment bulk bar
  await page.goto(ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 240000 })
  await settle(page)
  const tab = page.getByRole('tab', { name: /candidates/i }).or(page.getByRole('button', { name: /^candidates$/i })).first()
  if (await tab.count()) { await tab.click(); await sleep(3000) }
  const tbl = page.getByRole('button', { name: /table/i }).first()
  if (await tbl.count()) { await tbl.click().catch(() => {}); await sleep(2500) }
  await page.getByPlaceholder(/search/i).first().fill("O'Neil"); await sleep(3500)
  const rows = page.locator('tbody tr')
  const texts = await rows.allInnerTexts()
  if (!texts.length || texts.some((t) => !/O'Neil/.test(t))) throw new Error('safety stop: not a synthetic candidate')
  await rows.nth(0).getByRole('checkbox').check(); await sleep(800)
  const barButtons = await page.evaluate((vw) => {
    const names = ['Move Stage', 'Assign Recruiter', 'Send Email', 'Add Tag', 'More']
    const found = names.map((n) => { const b = Array.from(document.querySelectorAll('button')).find((x) => (x.innerText || '').replace(/\s+/g, ' ').trim() === n); if (!b) return { name: n, missing: true }; const r = b.getBoundingClientRect(); return { name: n, left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top), height: Math.round(r.height), insideScreen: r.right <= vw && r.left >= 0 } })
    const tops = new Set(found.filter((f) => !f.missing).map((f) => f.top))
    return { found, rows: tops.size }
  }, VW)
  report.checks.push({ name: 'Recruitment bulk bar', ...barButtons, ok: barButtons.found.every((f) => !f.missing && f.insideScreen) })
  await page.screenshot({ path: path.join(outDir, '02-bulk-bar.png'), fullPage: false })

  fs.writeFileSync(path.join(outDir, 'phone-check.json'), JSON.stringify(report, null, 1))
  for (const c of report.checks) console.log(`${c.name.padEnd(24)} ok=${c.ok} ${c.items ? 'overflowing=' + c.count : 'barRows=' + c.rows}`, JSON.stringify(c.items || c.found).slice(0, 700))
  await browser.close()
}
main().catch((e) => { console.error('ERR', e.message); process.exit(1) })
