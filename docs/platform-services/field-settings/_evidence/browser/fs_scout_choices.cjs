/* A LOOK-ONLY scout (15 Dec 2026): as the sentinel platform owner, opens the Add field panel, picks "Pick one" and lists what the choices part offers. Nothing is saved. */
const lib = require('./fs_browser_lib.cjs')
async function run() {
  const browser = await lib.launch()
  try {
    const { page } = await lib.signedIn(browser, 'a_po', 1440, 900)
    await lib.open(page, '/platform-services/fields-configuration', 'text=Add your own questions to a form')
    await page.getByRole('button', { name: 'Add field to Personal details' }).click()
    const panel = page.getByRole('dialog')
    await panel.waitFor({ timeout: 30000 })
    await panel.getByLabel(/^Name/).fill('Scout only')
    await panel.locator('label', { hasText: 'Pick one' }).first().click()
    await page.waitForTimeout(1200)
    console.log('shot', await lib.shot(page, 'scout-choices', 1440))
    console.log(JSON.stringify(await panel.evaluate((root) => ({
      inputs: [...root.querySelectorAll('input:not([type=radio]):not([type=checkbox]), textarea')].map((e) => ({ id: e.id, placeholder: e.placeholder, aria: e.getAttribute('aria-label') || '', label: (e.labels && e.labels[0] && e.labels[0].textContent.trim().slice(0, 40)) || '' })),
      buttons: [...root.querySelectorAll('button')].map((b) => (b.getAttribute('aria-label') || b.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 50)),
      radios: [...root.querySelectorAll('input[type=radio]')].map((r) => (r.labels && r.labels[0] && r.labels[0].textContent.trim().replace(/\s+/g, ' ').slice(0, 60)) || ''),
    })), null, 1))
  } catch (e) { console.error('FATAL', String(e).slice(0, 300)) } finally { await browser.close() }
}
run()
