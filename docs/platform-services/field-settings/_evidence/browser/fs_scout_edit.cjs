/* A LOOK-ONLY scout of Edit Employee save (15 Dec 2026): as A's HR person, opens the employee the pass made, presses Save Changes with NOTHING changed, and prints the PUT the browser sent
 * (keys and the `status` value) and what the server answered. Used to tell a problem in the form from a problem in the custom-field guard. Sentinel data only.
 *   node Docs/platform-services/field-settings/_evidence/browser/fs_scout_edit.cjs [save a custom-field change too: "withcf"]
 */
const lib = require('./fs_browser_lib.cjs')
const DIRECTORY = ['/module/organizational-management/user-management/employee-directory', '/organization/employees']

async function run() {
  const withCf = process.argv[2] === 'withcf'
  const browser = await lib.launch()
  try {
    const { page } = await lib.signedIn(browser, 'a_hr', 1440, 900)
    page.on('request', (r) => {
      if (r.method() === 'PUT' && /employees-management\/\d+/.test(r.url())) {
        let body = {}
        try { body = JSON.parse(r.postData() || '{}') } catch { /* not json */ }
        console.log('PUT keys:', Object.keys(body).join(','), '| status =', JSON.stringify(body.status), '| custom_fields =', JSON.stringify(body.custom_fields))
      }
    })
    page.on('response', async (r) => {
      if (r.request().method() === 'PUT' && /employees-management\/\d+/.test(r.url())) console.log('PUT answered', r.status(), (await r.text().catch(() => '')).slice(0, 260))
    })
    for (const route of DIRECTORY) { try { await lib.open(page, route, 'button:has-text("Add Employee")', 120000); break } catch { /* next */ } }
    await page.locator('table tbody tr', { hasText: 'Meera Shah a' }).first().click({ timeout: 30000 })
    await page.waitForSelector('text=Personal Information', { timeout: 60000 })
    await page.locator('text=Personal Information').first().click()
    await lib.sleep(2500)
    await lib.settle(page, 30000)
    if (withCf) {
      await page.getByRole('button', { name: 'Additional Details' }).click()
      await lib.sleep(800)
      await page.getByLabel('Employee Identification').fill('EMP-0044')
    }
    await page.getByRole('button', { name: /save changes/i }).click()
    await lib.sleep(4000)
    console.log('error text on screen:', (await page.locator('.text-destructive, [role=alert]').allInnerTexts()).join(' | ').slice(0, 300))
  } catch (e) {
    console.error('FATAL', String(e).slice(0, 400))
  } finally {
    await browser.close()
  }
}
run()
