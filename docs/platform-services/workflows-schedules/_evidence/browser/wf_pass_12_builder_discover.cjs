// Pass 12 (discovery): what the builder shows for a new workflow from scratch, and how a step is added, before the approval step's own fields are checked (pass 12b).
const L = require('./wf_browser_lib.cjs')
;(async () => {
  const browser = await L.launch()
  const { page, problems } = await L.signedIn(browser, 'a_admin', 1440)
  await L.open(page, '/platform-services/workflow', '[role="tablist"]')
  await page.waitForFunction(() => !!document.querySelector('[data-automation]') || /No workflows|Nothing/.test(document.body.innerText), null, { timeout: 90000 })
  await page.getByRole('button', { name: /New workflow/ }).first().click(); await page.waitForSelector('[role="dialog"]'); await L.sleep(1500)
  await page.locator('[role="dialog"] button', { hasText: /from scratch/i }).first().click()
  const dlg = page.locator('[role="dialog"]').last()
  await dlg.getByLabel(/^Name/).waitFor({ timeout: 15000 })
  await dlg.getByLabel(/^Name/).fill('Approval step look')
  await dlg.locator('select').first().selectOption({ label: 'The whole organisation' }); await L.sleep(800)
  const dump = async (tag) => {
    console.log('--', tag)
    console.log('buttons:', JSON.stringify(await page.evaluate(() => [...document.querySelectorAll('[role="dialog"] button')].map((b) => (b.getAttribute('aria-label') || b.innerText).replace(/\s+/g, ' ').trim().slice(0, 70)).filter(Boolean))))
    console.log('labels:', JSON.stringify(await page.evaluate(() => [...document.querySelectorAll('[role="dialog"] label, [role="dialog"] legend, [role="dialog"] h2, [role="dialog"] h3')].map((l) => l.textContent.replace(/\s+/g, ' ').trim().slice(0, 60)))))
  }
  await dump('after scope')
  await L.shot(page, 'p12-builder-scratch', 1440)
  console.log('PROBLEMS', JSON.stringify(problems).slice(0, 400))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
