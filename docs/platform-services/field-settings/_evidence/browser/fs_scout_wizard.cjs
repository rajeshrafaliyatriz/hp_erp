/* A LOOK-ONLY scout (15 Dec 2026): opens Add Employee as a sentinel person, waits, and prints the Field settings calls the sheet made and the words on its first step. Nothing is saved.
 *   node Docs/platform-services/field-settings/_evidence/browser/fs_scout_wizard.cjs [who]
 */
const lib = require('./fs_browser_lib.cjs')
const DIRECTORY = ['/module/organizational-management/user-management/employee-directory', '/organization/employees']
async function run() {
  const who = process.argv[2] || 'b_admin'
  const browser = await lib.launch()
  try {
    const { page, problems } = await lib.signedIn(browser, who, 1440, 900)
    for (const route of DIRECTORY) { try { await lib.open(page, route, 'button:has-text("Add Employee")', 120000); break } catch { /* next */ } }
    await page.getByRole('button', { name: /add employee/i }).first().click()
    await page.waitForSelector('#add-first_name', { timeout: 60000 })
    await lib.sleep(6000)
    const sheet = await page.getByRole('dialog').first().innerText().catch(() => '')
    console.log('field-settings calls:', problems.calls.filter((c) => /field-settings/.test(c)))
    console.log('failed calls:', problems.requests.slice(0, 6), '| console errors:', problems.console.slice(0, 4))
    console.log('sheet words (first step):', sheet.replace(/\s+/g, ' ').slice(0, 520))
    console.log('mentions Blood group:', /Blood group/.test(sheet), '| shot', await lib.shot(page, 'scout-wizard-' + who, 1440))
  } catch (e) { console.error('FATAL', String(e).slice(0, 300)) } finally { await browser.close() }
}
run()
