const L = require('./wf_browser_lib.cjs')
;(async () => {
  const browser = await L.launch()
  const { page, problems } = await L.signedIn(browser, 'a_admin', 1440)
  await L.open(page, '/platform-services/workflow', '[role="tablist"]')
  await page.waitForFunction(() => !!document.querySelector('[data-automation]'), null, { timeout: 60000 })
  await page.getByRole('button', { name: /New workflow/ }).first().click(); await page.waitForSelector('[role="dialog"]'); await L.sleep(1200)
  await page.locator('[role="dialog"] button', { hasText: /from scratch/i }).first().click()
  await page.locator('[role="dialog"]').getByLabel(/^Name/).waitFor({ timeout: 15000 })
  await page.locator('[role="dialog"]').getByLabel(/^Name/).fill('Guard test')
  await L.sleep(800)
  console.log('before Escape  dialogs:', await page.locator('[role="dialog"]').count(), 'alertdialogs:', await page.locator('[role="alertdialog"]').count(), 'focus:', await page.evaluate(() => document.activeElement.id || document.activeElement.tagName))
  await page.keyboard.press('Escape'); await L.sleep(900)
  const texts = await page.evaluate(() => [...document.querySelectorAll('[role="dialog"],[role="alertdialog"]')].map((d) => d.getAttribute('role') + ': ' + d.innerText.replace(/\s+/g, ' ').slice(0, 200)))
  console.log('after Escape   :', JSON.stringify(texts))
  await L.shot(page, 'p9b-guard', 1440)
  // the Close X
  const close = page.locator('[role="dialog"]').last().getByRole('button', { name: /^Close$/ }).first()
  if (await close.count()) { await close.click(); await L.sleep(900); console.log('after the X    :', JSON.stringify(await page.evaluate(() => [...document.querySelectorAll('[role="dialog"],[role="alertdialog"]')].map((d) => d.getAttribute('role') + ': ' + d.innerText.replace(/\s+/g, ' ').slice(0, 160))))) }
  const cancel = page.locator('[role="dialog"]').last().getByRole('button', { name: /^Cancel$/ }).first()
  if (await cancel.count()) { await cancel.click(); await L.sleep(900); console.log('after Cancel   :', JSON.stringify(await page.evaluate(() => [...document.querySelectorAll('[role="dialog"],[role="alertdialog"]')].map((d) => d.getAttribute('role') + ': ' + d.innerText.replace(/\s+/g, ' ').slice(0, 160))))) }
  console.log('problems', JSON.stringify(problems))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
