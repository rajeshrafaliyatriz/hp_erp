/*
 * Which elements exactly does axe object to on the Recruitment candidates table (with three synthetic candidates ticked)?  Prints each failing node's HTML.
 *   node axe_nodes.cjs [vw] [vh]
 * LOCAL clone session only; nothing is saved.
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const AXE = fs.readFileSync('D:/dev/talent-e2e-db/axe/node_modules/axe-core/axe.min.js', 'utf8')
const SESSION_DIR = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad'
const ORIGIN = 'http://localhost:3000'
const VW = Number(process.argv[2] || 1280)
const VH = Number(process.argv[3] || 900)
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

async function main() {
  const sess = JSON.parse(fs.readFileSync(path.join(SESSION_DIR, 'session_admin.json'), 'utf8'))
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: VW, height: VH } })
  await context.addCookies([{ name: 'gtg-session', value: '1', url: ORIGIN }])
  await context.addInitScript(([u, g]) => { try { localStorage.setItem('userData', u); localStorage.setItem('gtg-session', g) } catch (e) {} }, [JSON.stringify(sess.userData), JSON.stringify(sess.gtgSession)])
  const page = await context.newPage()
  await page.goto(ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 240000 })
  for (let i = 0; i < 120; i += 1) { const ok = await page.evaluate(() => (document.querySelector('main') || document.body).innerText.length > 300).catch(() => false); if (ok) break; await sleep(1000) }
  await sleep(3000)
  const tab = page.getByRole('tab', { name: /candidates/i }).or(page.getByRole('button', { name: /^candidates$/i })).first()
  if (await tab.count()) { await tab.click(); await sleep(3000) }
  const tbl = page.getByRole('button', { name: /table/i }).first()
  if (await tbl.count()) { await tbl.click().catch(() => {}); await sleep(2500) }
  await page.getByPlaceholder(/search/i).first().fill("O'Neil"); await sleep(3500)
  const rows = page.locator('tbody tr')
  const texts = await rows.allInnerTexts()
  if (!texts.length || texts.some((t) => !/O'Neil/.test(t))) throw new Error('safety stop: not a synthetic candidate')
  for (let i = 0; i < Math.min(3, texts.length); i += 1) await rows.nth(i).getByRole('checkbox').check()
  await sleep(800)
  await page.addScriptTag({ content: AXE })
  const out = await page.evaluate(async () => {
    const r = await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] } })
    return r.violations.map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.map((n) => ({ html: n.html.slice(0, 260), target: n.target.join(' ').slice(0, 100), why: (n.any[0] && n.any[0].message || n.all[0] && n.all[0].message || '').slice(0, 170), parent: (document.querySelector(n.target[0]) && document.querySelector(n.target[0]).closest('thead,tbody,[class*=card],header,[role=tablist],[data-slot]') || {}).tagName || '' })) }))
  })
  for (const v of out) {
    console.log(`\n### ${v.id} (${v.impact}) x${v.nodes.length}`)
    v.nodes.forEach((n) => console.log(`  - ${n.html}\n      why: ${n.why}`))
  }
  await browser.close()
}
main().catch((e) => { console.error('ERR', e.message); process.exit(1) })
