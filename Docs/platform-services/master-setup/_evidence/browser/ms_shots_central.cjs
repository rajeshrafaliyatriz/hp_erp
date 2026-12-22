/* First real look: Org A's administrator opens the central Master Setup page, then the Leave policy screen, at 1440 and 390 px. Screenshots + the page's own API calls. */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')

const OUT = path.join(__dirname, 'shots')
require('fs').mkdirSync(OUT, { recursive: true })

;(async () => {
  for (const [w, h] of (process.env.MS_SIZES ? JSON.parse(process.env.MS_SIZES) : [[1440, 900], [390, 844]])) {
    const { browser, page, log } = await open('a_admin', w, h)
    try {
      await page.goto(WEB + '/platform-services/master-setup', { waitUntil: 'domcontentloaded', timeout: 120000 })
      const ok = await waitText(page, 'Leave policy', 150000)
      await settle(page)
      console.log(`[${w}] central page shows "Leave policy": ${ok}`)
      await page.screenshot({ path: path.join(OUT, `central-${w}.png`) })
      console.log((await text(page, 1200)).split('\n').slice(0, 30).join(' | '))

      if (ok) {
        await page.getByText('Leave policy').first().click()
        await waitText(page, 'Days arrive', 120000)
        await settle(page)
        await page.screenshot({ path: path.join(OUT, `area-${w}.png`) })
        console.log(`[${w}] area: ` + (await text(page, 1800)).split('\n').slice(0, 40).join(' | '))
      }
    } catch (e) {
      console.log(`[${w}] ERROR ` + String(e).slice(0, 300))
    }
    console.log(`[${w}] api:`, log.api.slice(0, 14).join(' ; '))
    console.log(`[${w}] errors:`, log.errors.slice(0, 8).join(' ; ') || 'none')
    await browser.close()
  }
})()
