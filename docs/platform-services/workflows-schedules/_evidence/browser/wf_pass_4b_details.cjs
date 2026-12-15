// Pass 4b: (a) exactly what axe flags on the builder's step picker; (b) the controls smaller than 40 px that are OURS (inside the open tab panel or the open drawer), at 1440 and 390 px.
const L = require('./wf_browser_lib.cjs')
;(async () => {
  const browser = await L.launch()
  for (const width of [1440, 390]) {
    const { page } = await L.signedIn(browser, 'a_admin', width, width <= 480 ? 844 : 900)
    const ours = (scope) => page.evaluate((sel) => {
      const root = document.querySelector(sel)
      if (!root) return null
      const small = []
      for (const el of root.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, [role=tab], [role=menuitem], [role=switch], [role=checkbox], [role=radio]')) {
        const r = el.getBoundingClientRect()
        if (!r.width || !r.height) continue
        if (r.height < 40 || r.width < 40) small.push(`${Math.round(r.width)}x${Math.round(r.height)} ${el.tagName.toLowerCase()} "${(el.getAttribute('aria-label') || el.innerText || el.getAttribute('placeholder') || '').trim().replace(/\s+/g, ' ').slice(0, 36)}"`)
      }
      return small
    }, scope)
    await L.open(page, '/platform-services/workflow', '[role="tablist"]')
    await page.waitForFunction(() => !document.querySelector('[role="status"][aria-label*="Reading"]') && !!document.querySelector('[data-automation]'), null, { timeout: 40000 })
    const list = await ours('[role="tabpanel"]:not([hidden])')
    console.log(width, 'LIST small controls:', list && list.length, JSON.stringify((list || []).slice(0, 14)))
    await page.getByRole('button', { name: /New workflow/ }).first().click()
    await page.waitForSelector('[role="dialog"]'); await L.sleep(700)
    await page.locator('[role="dialog"] button', { hasText: /reminder for me/i }).first().click()
    await page.waitForFunction(() => /This will run at/.test(document.querySelector('[role="dialog"]').innerText), null, { timeout: 30000 }).catch(() => {})
    await L.sleep(1500)
    const form = await ours('[role="dialog"]')
    console.log(width, 'BUILDER small controls:', form && form.length, JSON.stringify((form || []).slice(0, 14)))
    if (width === 1440) {
      await page.addScriptTag({ path: 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js' })
      const detail = await page.evaluate(async () => {
        const r = await window.axe.run(document.querySelector('[role="dialog"]'), { runOnly: ['aria-allowed-attr'] })
        return r.violations.map((v) => v.nodes.map((n) => ({ html: n.html.slice(0, 300), why: n.failureSummary.replace(/\s+/g, ' ').slice(0, 260) })))
      })
      console.log('AXE aria-allowed-attr:', JSON.stringify(detail, null, 1))
    }
    await page.context().close()
  }
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
