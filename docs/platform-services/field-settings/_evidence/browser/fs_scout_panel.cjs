/* A LOOK-ONLY scout of the "Add field" panel as sentinel administrator A: opens the panel (nothing is saved) and lists its inputs, labels and buttons. 15 Dec 2026.
 *   node Docs/platform-services/field-settings/_evidence/browser/fs_scout_panel.cjs
 */
const lib = require('./fs_browser_lib.cjs')

async function run() {
  const browser = await lib.launch()
  try {
    const { page } = await lib.signedIn(browser, 'a_admin', 1440, 900)
    await lib.open(page, '/platform-services/fields-configuration', 'text=Add your own questions to a form')
    await page.getByRole('button', { name: 'Add field to Additional details' }).click()
    const panel = page.getByRole('dialog')
    await panel.waitFor({ timeout: 30000 })
    await page.waitForTimeout(1500)
    console.log('shot', await lib.shot(page, 'scout-panel', 1440))
    const facts = await panel.evaluate((root) => ({
      role: root.getAttribute('role'),
      label: root.getAttribute('aria-label') || root.getAttribute('aria-labelledby'),
      inputs: [...root.querySelectorAll('input, textarea, select')].map((e) => ({
        tag: e.tagName.toLowerCase(), type: e.getAttribute('type'), id: e.id, name: e.getAttribute('name'),
        labelText: (e.labels && e.labels[0] && e.labels[0].textContent.trim().replace(/\s+/g, ' ').slice(0, 60)) || '',
        aria: e.getAttribute('aria-label') || e.getAttribute('aria-labelledby') || '',
      })),
      buttons: [...root.querySelectorAll('button')].map((b) => (b.getAttribute('aria-label') || b.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 60)),
      legends: [...root.querySelectorAll('legend, [role=radiogroup], [role=group]')].map((l) => (l.getAttribute('aria-label') || l.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 60)),
    }))
    console.log(JSON.stringify(facts, null, 1))
  } catch (e) {
    console.error('FATAL', String(e).slice(0, 400))
  } finally {
    await browser.close()
  }
}
run()
