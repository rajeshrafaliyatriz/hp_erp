/* axe-core over the new screens, scoped to what Track B wrote (the open tab panel, or the open dialog/sheet), at 1440 and 390.
 *   node ss_b_axe.cjs         read-only: opens dialogs, never saves.
 */
const L = require('./ss_b_lib.cjs')

const desk = '/module/hrit-solutions/attendance-management/manage-employee-attendance'

async function run(page, label, selector) {
  await page.addScriptTag({ path: '../../../../../../g2gv0/node_modules/axe-core/axe.min.js' }).catch(() => page.addScriptTag({ path: 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js' }))
  const result = await page.evaluate(async (sel) => {
    const r = await window.axe.run({ include: [[sel]] }, { resultTypes: ['violations'] })
    return r.violations.map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.length, first: (v.nodes[0] && v.nodes[0].target && v.nodes[0].target.join(' ')) || '', html: ((v.nodes[0] && v.nodes[0].html) || '').slice(0, 140) }))
  }, selector)
  console.log(label.padEnd(34), result.length === 0 ? 'no violations' : JSON.stringify(result))
  return result
}

;(async () => {
  const browser = await L.launch()
  const out = {}
  for (const width of [1440, 390]) {
    const { page } = await L.signedIn(browser, 'b_admin', width, width < 600 ? 844 : 900)
    for (const tab of ['attendance', 'shifts', 'schedules', 'history']) {
      await L.open(page, `${desk}?tab=${tab}`, `[role=tab][aria-selected=true]`)
      await L.sleep(2500)
      out[`${width} ${tab}`] = await run(page, `${width} tab ${tab}`, '[role=tabpanel]:not([hidden])')
    }
    await L.open(page, `${desk}?tab=shifts`, 'text=Add shift')
    await L.sleep(1500)
    await page.locator('button:has-text("Add shift")').first().click()
    await page.waitForSelector('#shift-name')
    await L.sleep(1500)
    out[`${width} editor`] = await run(page, `${width} shift editor`, '[role=dialog]')
    await page.keyboard.press('Escape')
    await L.open(page, `${desk}?tab=schedules`, 'tbody tr')
    await L.sleep(1000)
    await page.locator('input[aria-label="Select Una Unset"]').check({ force: true })
    await page.locator('button:has-text("Put on a shift")').first().click()
    await page.waitForSelector('[role=dialog] [aria-label="Shift"]')
    await L.sleep(1500)
    out[`${width} assign`] = await run(page, `${width} assign dialog`, '[role=dialog]')
    await page.close()
  }
  require('fs').writeFileSync(require('path').join(__dirname, 'ss_b_axe_results.json'), JSON.stringify(out, null, 2))
  await browser.close()
})().catch((error) => { console.error(error); process.exit(1) })
