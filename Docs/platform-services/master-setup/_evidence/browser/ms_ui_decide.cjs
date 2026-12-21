/* An approver decides a leave request THROUGH THE REAL SCREEN (Leave Requests: the row, its details, Approve / Reject). Master Setup proof, 21 Dec 2026.
 *   MS_WEB=http://localhost:3080 node ms_ui_decide.cjs <who e.g. a_admin> <employee name as shown, e.g. "Priya Patel"> <approve|reject> [explore]
 * `explore` only prints the controls of the row and the details drawer. Never prints a token or a URL query. */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')
const [who = 'a_admin', name = 'Priya Patel', action = 'approve', mode = ''] = process.argv.slice(2)
const OUT = path.join(__dirname, 'shots')
const WIDTH = Number(process.env.MS_WIDTH || 1440)
;(async () => {
  const { browser, page, log } = await open(who, WIDTH, 900)
  let step = 'start'
  try {
    step = 'open the page'
    await page.goto(WEB + '/module/hrit-solutions/leave-management/leave-requests', { waitUntil: 'domcontentloaded', timeout: 180000 })
    if (!(await waitText(page, 'Apply Leave', 150000))) throw new Error('the Leave Requests page never loaded')
    await settle(page)
    step = 'find the row'
    const row = page.locator('tr', { hasText: name }).filter({ hasText: /Pending|Approved|Rejected/ }).first()
    await row.waitFor({ state: 'visible', timeout: 60000 })
    console.log('ROW: ' + (await row.innerText()).replace(/\s+/g, ' ').slice(0, 300))
    await page.screenshot({ path: path.join(OUT, `ui-decide-${who}-list-${WIDTH}.png`) })
    const rowButtons = await row.locator('button, a, [role=menuitem]').evaluateAll((els) => els.map((e) => (e.getAttribute('aria-label') || e.textContent || '').trim().slice(0, 30)))
    console.log('ROW CONTROLS: ' + rowButtons.join(' ; '))
    step = 'open the details'
    await row.getByRole('button', { name: /^View .* details/ }).click()
    await page.waitForTimeout(1500)
    await settle(page)
    await page.screenshot({ path: path.join(OUT, `ui-decide-${who}-details-${WIDTH}.png`) })
    const drawer = page.locator('[role="dialog"]').first()
    console.log('DETAILS: ' + (await drawer.innerText()).replace(/\n+/g, ' | ').slice(0, 900))
    console.log('DETAIL CONTROLS: ' + (await drawer.locator('button, textarea, input').evaluateAll((els) => els.map((e) => (e.getAttribute('aria-label') || e.getAttribute('placeholder') || e.textContent || '').trim().slice(0, 30)))).join(' ; '))
    if (mode === 'explore') { await browser.close(); return }
    step = action
    await drawer.getByRole('button', { name: new RegExp('^' + (action === 'approve' ? 'Approve' : 'Reject')) }).first().click()
    // The screen decides on the click itself (POST .../decision); there is no confirm step to press.
    await page.waitForTimeout(4000)
    await settle(page)
    await page.screenshot({ path: path.join(OUT, `ui-decide-${who}-done-${WIDTH}.png`) })
    console.log('AFTER: ' + (await text(page, 5000)).split('\n').filter((l) => new RegExp(name).test(l) || /success|approved|rejected|error/i.test(l)).slice(0, 8).join(' | '))
  } catch (e) {
    console.log(`ERROR at "${step}": ` + String(e).slice(0, 500))
    try { await page.screenshot({ path: path.join(OUT, `ui-decide-${who}-error-${WIDTH}.png`) }) } catch (e2) { /* ignore */ }
    console.log('SCREEN: ' + (await text(page, 2500)).split('\n').slice(0, 30).join(' | ').slice(0, 1500))
  }
  console.log('api:', log.api.filter((x) => x.includes('/api/leave')).join(' ; '))
  console.log('errors:', log.errors.slice(0, 6).join(' ; ') || 'none')
  await browser.close()
})()
