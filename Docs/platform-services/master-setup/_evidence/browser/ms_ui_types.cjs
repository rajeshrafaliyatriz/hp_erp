/* Leave Types as the old screen shows it: while the policy is ON the quota and carry forward are read-only with one line, OFF they are as before (Master Setup proof, 21 Dec 2026).
 *   MS_WEB=http://localhost:3080 node ms_ui_types.cjs <a|d> */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')
const org = (process.argv[2] || 'a').toLowerCase()
;(async () => {
  const { browser, page, log } = await open(`${org}_admin`, 1440, 900)
  try {
    await page.goto(WEB + '/module/hrit-solutions/leave-management/leave-configuration', { waitUntil: 'domcontentloaded', timeout: 180000 })
    await waitText(page, 'Add Leave Type', 150000); await settle(page)
    const banner = (await text(page, 4000)).split('\n').filter((l) => /set in Leave policy/i.test(l))
    console.log(`[${org}] banner over the table: ` + (banner.join(' | ') || 'none'))
    await page.screenshot({ path: path.join(__dirname, 'shots', `ui-types-${org}-table.png`) })
    await page.getByRole('button', { name: 'Actions for Casual Leave' }).click()
    await page.getByRole('menuitem', { name: 'Edit Leave Type' }).click()
    await page.waitForTimeout(1500)
    const dialog = page.locator('[role="dialog"]').first()
    const quota = dialog.locator('#annualQuota')
    const carry = dialog.locator('#carryForward')
    console.log(`[${org}] dialog: quota disabled=${await quota.isDisabled()} carry-forward disabled=${await carry.isDisabled()} lines="${(await dialog.innerText()).split('\n').filter((l) => /Set in Leave policy|Saved as this leave year/.test(l)).join(' | ')}"`)
    await page.screenshot({ path: path.join(__dirname, 'shots', `ui-types-${org}-dialog.png`) })
  } catch (e) { console.log('ERROR ' + String(e).slice(0, 400)) }
  console.log('errors:', log.errors.slice(0, 3).join(' ; ') || 'none')
  await browser.close()
})()
