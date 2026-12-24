/* Change a policy that is already on, THROUGH THE REAL SCREEN, from the next leave year (Master Setup proof, 21 Dec 2026).
 *   MS_WEB=http://localhost:3080 node ms_ui_change.cjs <org letter> <leave type tab> <new days>
 * Example: node ms_ui_change.cjs a "Casual Leave" 24
 * Opens Leave policy, types the new number into "Everyone gets ... days", keeps "From when" on its default (Next leave year), presses Save, confirms, and prints what the screen says, then
 * opens History and prints its first lines. Prints no token and no URL query. */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')
const [org = 'a', typeTab = 'Casual Leave', days = '24'] = process.argv.slice(2)
const OUT = path.join(__dirname, 'shots')
const lines = async (page, a, b) => (await text(page, 6000)).split(String.fromCharCode(10)).slice(a, b).join(' | ')

;(async () => {
  const { browser, page, log } = await open(`${org}_admin`, 1440, 900)
  let step = 'start'
  try {
    step = 'open Leave policy'
    await page.goto(WEB + '/platform-services/master-setup', { waitUntil: 'domcontentloaded', timeout: 180000 })
    await waitText(page, 'Leave policy', 150000); await settle(page)
    await page.getByText('Leave policy').first().click()
    await waitText(page, 'Days arrive', 150000); await settle(page)
    await page.locator('[role="tab"], button').filter({ hasText: new RegExp('^' + typeTab) }).first().click()
    await settle(page)

    step = 'type the new number'
    const box = page.getByLabel('Days', { exact: true })
    console.log('BEFORE: days box = ' + (await box.inputValue()))
    await box.fill(days)
    await page.waitForTimeout(1500); await settle(page)
    const preview = (await lines(page, 0, 80))
    const at = preview.indexOf('What this does')
    console.log('PREVIEW: ' + preview.slice(at, at + 520))
    console.log('FROM WHEN: ' + (await page.getByLabel('From when').inputValue()) + ' | options: ' + (await page.getByLabel('From when').locator('option').allInnerTexts()).join(' / '))
    await page.screenshot({ path: path.join(OUT, `ui-change-${org}-typed.png`) })

    step = 'save'
    await page.getByRole('button', { name: 'Save', exact: true }).last().click()
    await page.waitForTimeout(1500)
    const dialog = page.locator('[role="dialog"]')
    if (await dialog.count()) {
      console.log('CONFIRM: ' + (await dialog.first().innerText()).replace(/\n+/g, ' | ').slice(0, 300))
      await dialog.first().getByRole('button', { name: 'Save', exact: true }).click()
    }
    if (!(await waitText(page, 'Saved.', 60000))) throw new Error('no "Saved." line; screen: ' + (await lines(page, 0, 30)))
    await settle(page)
    console.log('SAVED: ' + (await lines(page, 0, 80)).split(' | ').filter((l) => /Saved\./.test(l)).join(' | '))
    await page.screenshot({ path: path.join(OUT, `ui-change-${org}-saved.png`) })

    step = 'history'
    await page.getByRole('button', { name: 'History' }).first().click()
    await page.waitForTimeout(2500)
    const drawer = page.locator('[role="dialog"]').first()
    console.log('HISTORY: ' + (await drawer.innerText()).replace(/\n+/g, ' | ').slice(0, 900))
    await page.screenshot({ path: path.join(OUT, `ui-change-${org}-history.png`) })
  } catch (e) {
    console.log(`ERROR at "${step}": ` + String(e).slice(0, 400))
    try { await page.screenshot({ path: path.join(OUT, `ui-change-${org}-error.png`) }) } catch (e2) { /* ignore */ }
  }
  console.log('api:', log.api.filter((x) => x.includes('master-setup') && /POST|history/.test(x)).join(' ; '))
  console.log('errors:', log.errors.slice(0, 4).join(' ; ') || 'none')
  await browser.close()
})()
