/*
 * Accessibility check of the real Talent screens with axe-core (WCAG 2.0/2.1/2.2 level A and AA rules), as the admin.
 *   node a11y.cjs <label> [route-key ...]
 * Output: OUT/<label>/a11y.json  (violations per screen: rule id, impact, number of elements, first 3 selectors, help URL).
 * axe-core is installed in D:/dev/talent-e2e-db/axe (outside both repositories).
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const AXE = fs.readFileSync('D:/dev/talent-e2e-db/axe/node_modules/axe-core/axe.min.js', 'utf8')

const SESSION_DIR = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad'
const ORIGIN = 'http://localhost:3000'
const label = process.argv[2] || 'a11y'
const outDir = path.join(__dirname, '..', '2026-12-21', label)
fs.mkdirSync(outDir, { recursive: true })
const ROUTES = {
  dashboard: '/module/talent-management/talent-dashboard',
  recruitment: '/module/talent-management/recruitment',
  onboarding: '/module/talent-management/onboarding',
  offboarding: '/module/talent-management/offboarding',
  mobility: '/module/talent-management/mobility-and-succession',
  performance: '/module/talent-management/performance-reviews-and-appraisals',
  administration: '/module/talent-management/administration',
}
const keys = process.argv.slice(3).length ? process.argv.slice(3) : Object.keys(ROUTES)
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

async function ready(page, ms = 240000) {
  const start = Date.now()
  while (Date.now() - start < ms) {
    const ok = await page.evaluate(() => {
      const main = document.querySelector('main') || document.body
      return !!main.querySelector('h1, h2, [role="tablist"]') && main.innerText.trim().length > 200 && !/\bLoading\b/.test(main.innerText)
    }).catch(() => false)
    if (ok) { await sleep(2000); return true }
    await sleep(700)
  }
  return false
}

async function main() {
  const sess = JSON.parse(fs.readFileSync(path.join(SESSION_DIR, 'session_admin.json'), 'utf8'))
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  await context.addCookies([{ name: 'gtg-session', value: '1', url: ORIGIN }])
  await context.addInitScript(([u, g]) => { try { localStorage.setItem('userData', u); localStorage.setItem('gtg-session', g) } catch (e) {} }, [JSON.stringify(sess.userData), JSON.stringify(sess.gtgSession)])
  const page = await context.newPage()
  const report = {}
  for (const k of keys) {
    await page.goto(ORIGIN + ROUTES[k], { waitUntil: 'domcontentloaded', timeout: 240000 })
    const loaded = await ready(page)
    await page.addScriptTag({ content: AXE })
    const res = await page.evaluate(async () => {
      const r = await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] } })
      return r.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.length, sample: v.nodes.slice(0, 3).map((n) => n.target.join(' ').slice(0, 110)), url: v.helpUrl }))
    })
    const bad = res.filter((v) => ['serious', 'critical'].includes(v.impact))
    report[k] = { loaded, violations: res.length, seriousOrCritical: bad.length, elementsInSeriousOrCritical: bad.reduce((a, v) => a + v.nodes, 0), items: res }
    console.log(`${k}: loaded=${loaded} violations=${res.length} serious/critical=${bad.length} (${bad.map((v) => v.id + 'x' + v.nodes).join(', ')})`)
  }
  fs.writeFileSync(path.join(outDir, 'a11y.json'), JSON.stringify(report, null, 2))
  await browser.close()
}
main().catch((e) => { console.error('ERR', e.message); process.exit(1) })
