/* axe-core on screens of Master Setup, at three widths (22 Dec 2026; the choice of areas added 23 Dec 2026).
 *   MS_WEB=http://localhost:3080 node ms_ui_axe_areas.cjs [who, default c_admin] [area names ..., default: task capability; also: hiring outreach documents loss terms]
 * Prints every failing rule (id, impact, count, first element) and the page's sideways overflow. Nothing is filtered out. */
const fs = require('fs')
const path = require('path')
const { open, waitText, settle, WEB } = require('./ms_browser_lib.cjs')
const AXE = fs.readFileSync('C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js', 'utf8')
const who = process.argv[2] || 'c_admin'
const ALL = [
  { name: 'task', module: 'task', title: 'Task priorities and deadlines', ready: 'Time to finish' },
  { name: 'capability', module: 'competency', title: 'Capability scale and scoring', ready: 'Score to level' },
  { name: 'hiring', module: 'talent', title: 'Hiring stages', ready: 'Words for each step' },
  { name: 'outreach', module: 'crm', title: 'Outreach limits', ready: 'Sending limits' },
  { name: 'documents', module: 'crm', title: 'Document numbers', ready: process.env.MS_DOCS_READY || 'Invoices' },
  { name: 'loss', module: 'crm', title: 'Loss reasons', ready: 'Reasons a deal can be lost' },
  { name: 'terms', module: 'crm', title: 'Quote and invoice terms', ready: 'Quotes are valid for' },
  { name: 'grades', module: 'talent', title: 'Designations and grades', ready: 'Grades, in order' },
  { name: 'outcomes', module: 'crm', title: 'Won and lost stages', ready: 'Counts as won' },
]
const wanted = process.argv.slice(3)
const AREAS = ALL.filter((a) => (wanted.length ? wanted : ['task', 'capability']).includes(a.name))

;(async () => {
  for (const area of AREAS) {
    for (const width of [1440, 1024, 390]) {
      const { browser, page } = await open(who, width, width < 600 ? 844 : 900)
      console.log(`== ${area.name} at ${width} px`)
      try {
        await page.goto(WEB + '/platform-services/master-setup?module=' + area.module, { waitUntil: 'domcontentloaded', timeout: 180000 })
        await waitText(page, area.title, 150000); await settle(page)
        await page.getByText(area.title).first().click()
        await waitText(page, area.ready, 120000); await settle(page)
        await page.waitForTimeout(1500)
        await page.evaluate(AXE)
        const violations = await page.evaluate(async () => {
          // eslint-disable-next-line no-undef
          const r = await axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] }, resultTypes: ['violations'] })
          return r.violations.map((v) => ({ id: v.id, impact: v.impact, count: v.nodes.length, help: v.help, first: (v.nodes[0].target || []).join(' ').slice(0, 100) }))
        })
        console.log(`  ${violations.length} rule(s) fail`)
        for (const v of violations) console.log(`    - ${v.id} [${v.impact}] x${v.count}: ${v.help} | ${v.first}`)
        console.log('  horizontal overflow: ' + (await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)) + ' px')
        await page.screenshot({ path: path.join(__dirname, 'shots', `ui-axe-${area.name}-${who}-${width}.png`) })
      } catch (e) {
        console.log('  ERROR ' + String(e).slice(0, 300))
      }
      await browser.close()
    }
  }
})()
