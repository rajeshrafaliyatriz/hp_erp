/* axe-core on the real Master Setup screens at three widths (Master Setup proof, 21 Dec 2026).
 *   MS_WEB=http://localhost:3080 node ms_ui_axe.cjs [org letter, default a]
 * Runs WCAG 2.0/2.1/2.2 A and AA rules plus axe's best-practice rules on: the list, the Leave policy form, and the History drawer, at 1440, 1024 and 390 px. Prints each rule that fails
 * (id, impact, how many elements, the first element's selector); it does NOT filter anything out. Also prints whether the page scrolls sideways at 390 px. */
const fs = require('fs')
const path = require('path')
const { open, waitText, settle, WEB } = require('./ms_browser_lib.cjs')
const AXE = fs.readFileSync('C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js', 'utf8')
const org = (process.argv[2] || 'a').toLowerCase()
const OUT = path.join(__dirname, 'shots')

async function axe(page, label) {
  await page.evaluate(AXE)
  const result = await page.evaluate(async () => {
    // eslint-disable-next-line no-undef
    const r = await axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] }, resultTypes: ['violations'] })
    return r.violations.map((v) => ({ id: v.id, impact: v.impact, count: v.nodes.length, help: v.help, first: (v.nodes[0].target || []).join(' ').slice(0, 110), html: (v.nodes[0].html || '').slice(0, 110) }))
  })
  console.log(`  ${label}: ${result.length} rule(s) fail`)
  for (const v of result) console.log(`    - ${v.id} [${v.impact}] x${v.count}: ${v.help} | ${v.first}`)
  return result
}

;(async () => {
  for (const width of [1440, 1024, 390]) {
    const { browser, page, log } = await open(`${org}_admin`, width, width < 600 ? 844 : 900)
    console.log(`== ${width} px`)
    try {
      await page.goto(WEB + '/platform-services/master-setup', { waitUntil: 'domcontentloaded', timeout: 180000 })
      await waitText(page, 'Leave policy', 150000); await settle(page)
      await axe(page, 'the list')
      await page.screenshot({ path: path.join(OUT, `ui-axe-${org}-list-${width}.png`) })
      await page.getByText('Leave policy').first().click()
      await waitText(page, 'Days arrive', 150000); await settle(page)
      await page.waitForTimeout(1500)
      await axe(page, 'the Leave policy form')
      await page.screenshot({ path: path.join(OUT, `ui-axe-${org}-form-${width}.png`) })
      const sideways = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
      console.log(`  horizontal overflow of the page: ${sideways} px`)
      await page.getByRole('button', { name: 'History' }).first().click()
      await page.waitForTimeout(2500)
      await axe(page, 'the History drawer')
      await page.screenshot({ path: path.join(OUT, `ui-axe-${org}-history-${width}.png`) })
    } catch (e) {
      console.log('  ERROR ' + String(e).slice(0, 300))
    }
    if (log.errors.length) console.log('  page errors: ' + log.errors.slice(0, 3).join(' ; '))
    await browser.close()
  }
})()
