// Pass 12c (probe): the markup of the approval step's on/off ("A reason is needed to reject"), and the shape of the API answers, so pass 12b asserts the right things.
const L = require('./wf_browser_lib.cjs')
;(async () => {
  const browser = await L.launch()
  const { page } = await L.signedIn(browser, 'a_admin', 1440)
  const dlg = () => page.locator('[role="dialog"]').last()
  await L.open(page, '/platform-services/workflow', '[role="tablist"]')
  await page.waitForFunction(() => !!document.querySelector('[data-automation]') || /No workflows|Nothing/.test(document.body.innerText), null, { timeout: 90000 })
  await page.getByRole('button', { name: /New workflow/ }).first().click(); await page.waitForSelector('[role="dialog"]'); await L.sleep(1500)
  await dlg().locator('button', { hasText: /from scratch/i }).first().click()
  await dlg().getByLabel(/^Name/).fill('probe dom')
  await dlg().locator('select').first().selectOption({ label: 'The whole organisation' }); await L.sleep(500)
  await dlg().getByRole('button', { name: /^Add a step/ }).click(); await L.sleep(700)
  await page.getByText('Ask someone to approve', { exact: false }).last().click(); await L.sleep(1500)
  const html = await page.evaluate(() => {
    const l = [...document.querySelectorAll('[role="dialog"] label')].find((x) => x.textContent.trim().startsWith('A reason is needed'))
    if (!l) return 'no label found'
    const box = l.closest('div') && l.parentElement
    return { label: l.outerHTML.slice(0, 400), parent: (box && box.outerHTML.slice(0, 900)) }
  })
  console.log(JSON.stringify(html, null, 1))
  const roles = await page.evaluate(() => [...document.querySelectorAll('[role="dialog"] [role="switch"], [role="dialog"] input[type=checkbox]')].map((e) => ({ tag: e.tagName, role: e.getAttribute('role'), id: e.id, aria: e.getAttribute('aria-label') || e.getAttribute('aria-labelledby'), name: e.getAttribute('name') })))
  console.log('switches/checkboxes in the dialog:', JSON.stringify(roles))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
