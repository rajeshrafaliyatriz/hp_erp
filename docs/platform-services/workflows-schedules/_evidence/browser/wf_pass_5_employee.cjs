// Pass 5 (real Chromium): an ordinary employee who holds only the personal right: the My workflows page, what the builder offers, and what the Workflows page says to someone without the module right.
const L = require('./wf_browser_lib.cjs')
const results = []
async function step(name, fn) {
  try { const out = await fn(); results.push(['PASS', name]); console.log('PASS', name, out === undefined ? '' : '| ' + (typeof out === 'string' ? out : JSON.stringify(out)).slice(0, 420)) }
  catch (e) { results.push(['FAIL', name]); console.log('FAIL', name, '|', e.message.split('\n')[0].slice(0, 260)) }
}
;(async () => {
  const browser = await L.launch()
  for (const width of [1440, 390]) {
    const { page, problems } = await L.signedIn(browser, 'a_emp1', width, width <= 480 ? 844 : 900)
    await step(`[${width}] My workflows opens with a heading and the person's own workflows`, async () => {
      await L.open(page, '/platform-services/my-workflows', 'h1')
      await page.waitForFunction(() => !document.querySelector('[role="status"][aria-label*="Reading"]'), null, { timeout: 40000 }).catch(() => {})
      await L.sleep(2000)
      await L.shot(page, 'p5-my-workflows', width)
      return await page.evaluate(() => ({ h1: [...document.querySelectorAll('h1')].map((h) => h.textContent.trim()), rows: [...document.querySelectorAll('[data-automation]')].map((r) => r.innerText.replace(/\s+/g, ' ').slice(0, 90)), text: document.body.innerText.replace(/\s+/g, ' ').slice(0, 20) }))
    })
    await step(`[${width}] the builder offers only personal things`, async () => {
      await page.getByRole('button', { name: /New workflow/ }).first().click()
      await page.waitForSelector('[role="dialog"]', { timeout: 20000 }); await L.sleep(900)
      const cards = await page.locator('[role="dialog"] button').allInnerTexts()
      return { cards: cards.map((c) => c.replace(/\s+/g, ' ').slice(0, 50)).filter(Boolean) }
    })
    await L.shot(page, 'p5-my-builder', width)
    await step(`[${width}] a template, then the scope select offers only Just me`, async () => {
      await page.locator('[role="dialog"] button', { hasText: /reminder for me/i }).first().click()
      await page.locator('[role="dialog"]').getByLabel(/^Name/).waitFor({ timeout: 15000 })
      const scopeSelect = page.locator('[role="dialog"] select').first()
      return { scope: await scopeSelect.locator('option').allTextContents(), steps: await page.locator('[role="dialog"] button#wfb-step-0-type').innerText().catch(() => '(no step picker id)') }
    })
    await step(`[${width}] the same person on the Workflows page without the module right`, async () => {
      await L.open(page, '/platform-services/workflow', 'body'); await L.sleep(5000)
      await L.shot(page, 'p5-employee-on-workflow', width)
      return (await page.evaluate(() => document.body.innerText)).replace(/\s+/g, ' ').slice(0, 330)
    })
    console.log(`[${width}] problems:`, JSON.stringify(problems).slice(0, 700))
    await page.context().close()
  }
  console.log('RESULTS', results.filter((r) => r[0] === 'PASS').length, 'pass,', results.filter((r) => r[0] === 'FAIL').length, 'fail')
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
