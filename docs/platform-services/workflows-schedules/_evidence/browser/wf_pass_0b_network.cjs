// Diagnostic: which requests does the Workflows page make, and what comes back?
const L = require('./wf_browser_lib.cjs')
;(async () => {
  const browser = await L.launch()
  const { page, problems } = await L.signedIn(browser, 'a_admin', 1440)
  const seen = []
  page.on('request', (r) => { if (/127\.0\.0\.1:8\d{3}|\/api\//.test(r.url())) seen.push('> ' + r.method() + ' ' + r.url().replace(/token=[^&\s]+/g, 'token=***').slice(0, 130)) })
  page.on('response', (r) => { if (/127\.0\.0\.1:8\d{3}|\/api\//.test(r.url())) seen.push('< ' + r.status() + ' ' + r.url().replace(/token=[^&\s]+/g, 'token=***').slice(0, 110)) })
  await L.open(page, '/platform-services/workflow', '[role="tablist"]')
  await L.sleep(15000)
  console.log(seen.slice(0, 40).join('\n'))
  console.log('PROBLEMS', JSON.stringify(problems))
  console.log('body has skeleton:', await page.evaluate(() => !!document.querySelector('[role="status"]')), '| text sample:', (await page.evaluate(() => document.body.innerText)).replace(/\s+/g, ' ').slice(300, 700))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
