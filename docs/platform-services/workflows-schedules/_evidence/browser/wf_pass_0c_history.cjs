const L = require('./wf_browser_lib.cjs')
;(async () => {
  const browser = await L.launch()
  const { page, problems } = await L.signedIn(browser, 'a_admin', 1440)
  await L.open(page, '/platform-services/workflow?tab=history', '[role="tablist"]')
  await page.waitForFunction(() => !document.querySelector('[role="status"][aria-label*="Reading"]'), null, { timeout: 40000 }).catch(() => {})
  await L.sleep(2500)
  const info = await page.evaluate(() => {
    const panel = [...document.querySelectorAll('[role="tabpanel"]')].find((p) => p.offsetParent !== null) || document.body
    return { panelCount: document.querySelectorAll('[role="tabpanel"]').length, text: panel.innerText.replace(/\s+/g, ' ').slice(0, 900), buttons: [...panel.querySelectorAll('button')].map((b) => (b.getAttribute('aria-label') || b.innerText).replace(/\s+/g, ' ').slice(0, 80)).slice(0, 25), html: panel.innerHTML.slice(0, 1200) }
  })
  console.log(JSON.stringify(info, null, 1))
  console.log('shot', await L.shot(page, 'p0c-history', 1440))
  console.log('PROBLEMS', JSON.stringify(problems))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
