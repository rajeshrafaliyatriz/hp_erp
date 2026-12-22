// Pass 4 (real Chromium, administrator A): the same screens at 1440, 1024 and 390 px, with a screenshot, an accessibility scan (axe-core), the controls smaller than 40 px and any sideways scroll.
const L = require('./wf_browser_lib.cjs')
const out = { at: new Date().toISOString(), screens: [] }
;(async () => {
  const browser = await L.launch()
  for (const width of (process.argv[2] ? process.argv[2].split(',').map(Number) : [1440, 1024, 390])) {
    const { page, problems } = await L.signedIn(browser, 'a_admin', width, width <= 480 ? 844 : 900)
    const settle = () => page.waitForFunction(() => !document.querySelector('[role="status"][aria-label*="Reading"]'), null, { timeout: 40000 }).catch(() => {})
    const record = async (name, extra) => {
      await L.sleep(900)
      const shot = await L.shot(page, name, width)
      const violations = await L.axe(page)
      const m = await L.measure(page)
      out.screens.push({ width, name, axe: violations, smallTargets: m.smallCount, sample: m.smallTargets.slice(0, 6), horizontalScroll: m.horizontalScroll, scrollWidth: m.scrollWidth, clientWidth: m.clientWidth, ...(extra || {}) })
      console.log(String(width).padEnd(5), name.padEnd(16), 'axe:', violations.length ? violations.map((v) => `${v.id}(${v.impact},${v.nodes})`).join(' ') : 'clean', '| <40px controls:', m.smallCount, '| sideways scroll:', m.horizontalScroll ? `YES ${m.scrollWidth}>${m.clientWidth}` : 'no')
    }
    await L.open(page, '/platform-services/workflow', '[role="tablist"]'); await settle(); await record('list')
    await page.getByRole('button', { name: /New workflow/ }).first().click()
    await page.waitForSelector('[role="dialog"]', { timeout: 20000 }); await L.sleep(800); await record('builder-start')
    await page.locator('[role="dialog"] button', { hasText: /reminder for me/i }).first().click()
    await page.waitForFunction(() => /This will run at[\s\S]{0,400}(AM|PM)/.test(document.querySelector('[role="dialog"]').innerText), null, { timeout: 30000 }).catch(() => {})
    await record('builder-form')
    await page.keyboard.press('Escape'); await L.sleep(600)
    const leave = page.locator('[role="alertdialog"]'); if (await leave.count()) await leave.getByRole('button', { name: /Leave|Discard|Yes/ }).first().click().catch(() => {})
    await L.open(page, '/platform-services/workflow?tab=history', '[role="tablist"]'); await settle(); await record('history')
    await page.getByRole('button', { name: /Open this run of/ }).first().click().catch(() => {}); await L.sleep(1200); await record('run-drawer')
    await L.open(page, '/platform-services/workflow?tab=system', '[role="tablist"]'); await settle(); await L.sleep(1500); await record('system-jobs')
    await L.open(page, '/platform-services/workflow?module=hrms', '[role="tablist"]'); await settle(); await record('module-view')
    console.log(String(width).padEnd(5), 'console/page/requests:', problems.console.length, problems.page.length, problems.requests.length, problems.requests.slice(0, 3).join(' | '))
    out.screens.push({ width, name: 'problems', console: problems.console, page: problems.page, requests: problems.requests })
    await page.context().close()
  }
  require('fs').writeFileSync(L.path.join(__dirname, 'results-pass4-' + new Date().toISOString().slice(0, 10) + '.json'), JSON.stringify(out, null, 1))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
