/* Pass 1: first look. A real person (the administrator of a brand-new organisation) opens the Onboarding page in real Chromium.
 * Records: what the page shows, every console error, every refused API request, a screenshot at 1440 and 390, axe, touch targets and horizontal scroll. */
const L = require('./onb_browser_lib.cjs')

;(async () => {
  const who = process.argv[2] || 'b_admin'
  const browser = await L.launch()
  const out = { who, widths: {} }
  for (const width of [1440, 390]) {
    const { context, page, problems } = await L.signedIn(browser, who, width, width === 1440 ? 900 : 844)
    const t0 = Date.now()
    await L.open(page, '/platform-services/onboarding', 'main, [role=main], h1', 180000)
    // wait for the guide to finish loading (a skeleton or the real list), not just the shell
    await page.waitForFunction(() => !document.body.innerText.match(/Loading|loading/) || document.body.innerText.length > 400, null, { timeout: 60000 }).catch(() => {})
    await L.sleep(1500)
    const text = (await page.evaluate(() => document.body.innerText)).replace(/\n{2,}/g, '\n').slice(0, 3500)
    const shot = await L.shot(page, `${who}-onboarding`, width)
    const axe = await L.axe(page)
    const measure = await L.measure(page)
    out.widths[width] = { ms: Date.now() - t0, shot, axe, measure, problems, text }
    await context.close()
  }
  await browser.close()
  console.log(JSON.stringify(out, null, 2))
})().catch((e) => { console.error('PASS 1 FAILED', e); process.exit(1) })
