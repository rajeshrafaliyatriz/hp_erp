/* axe-core on the Leave encashment page at three widths (Master Setup proof, 22 Dec 2026).  MS_WEB=http://localhost:3080 node ms_ui_axe_encash.cjs [who, default c_priya]
 * Prints every failing rule (id, impact, count, first element) and the page's sideways overflow. Nothing is filtered out. */
const fs = require('fs')
const path = require('path')
const { open, waitText, settle, WEB } = require('./ms_browser_lib.cjs')
const AXE = fs.readFileSync('C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js', 'utf8')
const who = process.argv[2] || 'c_priya'

;(async () => {
  for (const width of [1440, 1024, 390]) {
    const { browser, page } = await open(who, width, width < 600 ? 844 : 900)
    console.log(`== ${width} px`)
    try {
      await page.goto(WEB + '/module/hrit-solutions/leave-management/leave-encashment', { waitUntil: 'domcontentloaded', timeout: 180000 })
      await waitText(page, 'Leave encashment', 150000); await settle(page)
      await page.waitForFunction(() => /Cash in leave|Nothing to cash in yet/.test(document.body.innerText), null, { timeout: 120000 }).catch(() => {})
      await page.waitForTimeout(1000)
      await page.evaluate(AXE)
      const violations = await page.evaluate(async () => {
        // eslint-disable-next-line no-undef
        const r = await axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] }, resultTypes: ['violations'] })
        return r.violations.map((v) => ({ id: v.id, impact: v.impact, count: v.nodes.length, help: v.help, first: (v.nodes[0].target || []).join(' ').slice(0, 100) }))
      })
      console.log(`  ${violations.length} rule(s) fail`)
      for (const v of violations) console.log(`    - ${v.id} [${v.impact}] x${v.count}: ${v.help} | ${v.first}`)
      console.log('  horizontal overflow: ' + (await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)) + ' px')
      await page.screenshot({ path: path.join(__dirname, 'shots', `ui-encash-axe-${who}-${width}.png`) })
    } catch (e) {
      console.log('  ERROR ' + String(e).slice(0, 300))
    }
    await browser.close()
  }
})()
