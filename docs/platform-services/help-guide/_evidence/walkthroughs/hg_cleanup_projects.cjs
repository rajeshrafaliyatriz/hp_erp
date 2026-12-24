#!/usr/bin/env node
/* Archive every project with the given name in a demo organisation through the project card's menu (what the task-projects walk leaves behind when its own cleanup does not manage it).
 *   node hg_cleanup_projects.cjs <who> "<Project name>" */
'use strict'
const lib = require('./hg_browser_lib.cjs')
async function main() {
  const [who, name] = process.argv.slice(2)
  const browser = await lib.launch()
  try {
    const { context, page, flight } = await lib.signedIn(browser, who, { width: 1100, height: 1200 })
    page.on('dialog', (d) => { console.log('confirm: ' + d.message().slice(0, 80)); void d.accept() })
    await lib.open(page, flight, '/module/task-management/projects-and-workstreams')
    await page.getByRole('button', { name: /New Project/i }).first().waitFor({ state: 'visible', timeout: 420000 })
    for (let n = 0; n < 8; n++) {
      await lib.settle(page, flight, { quietMs: 1500 })
      const cards = page.locator('h3', { hasText: name })
      const count = await cards.count()
      console.log(`cards named "${name}": ${count}`)
      if (!count) break
      const card = cards.first().locator('xpath=ancestor::div[contains(@class,"cursor-pointer")][1]')
      await card.locator('button').last().click()
      const items = await page.getByRole('menuitem').allInnerTexts()
      console.log('menu: ' + JSON.stringify(items))
      const archive = page.getByRole('menuitem', { name: /Archive/i }).first()
      if (!(await archive.count())) { console.log('no Archive item in the menu; stopping'); break }
      await archive.click()
      await page.waitForTimeout(2500)
    }
    await context.close()
  } finally {
    await browser.close()
  }
}
main().catch((e) => { console.error(String(e.stack || e).replace(/token=[^&\s]+/g, 'token=***')); process.exit(1) })
