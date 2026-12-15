// Exploratory: what does the Workflows page really show for a signed-in sentinel administrator? (read-only: it clicks nothing that writes)
const L = require('./wf_browser_lib.cjs')
;(async () => {
  const browser = await L.launch()
  const { page, problems } = await L.signedIn(browser, process.argv[2] || 'a_admin', 1440)
  await L.open(page, process.argv[3] || '/platform-services/workflow', '[role="tablist"]')
  await L.sleep(2500)
  const info = await page.evaluate(() => ({
    title: document.title,
    h1: [...document.querySelectorAll('h1')].map((h) => h.textContent.trim()),
    tabs: [...document.querySelectorAll('[role="tab"]')].map((t) => t.textContent.trim() + (t.getAttribute('aria-selected') === 'true' ? ' (selected)' : '')),
    buttons: [...document.querySelectorAll('button')].map((b) => (b.getAttribute('aria-label') || b.textContent || '').trim()).filter(Boolean).slice(0, 40),
    headings: [...document.querySelectorAll('h2,h3')].map((h) => h.textContent.trim()).slice(0, 20),
    text: document.body.innerText.slice(0, 1800),
  }))
  console.log(JSON.stringify(info, null, 1))
  console.log('PROBLEMS', JSON.stringify(problems, null, 1))
  console.log('shot', await L.shot(page, 'discover-workflow', 1440))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message); process.exit(1) })
