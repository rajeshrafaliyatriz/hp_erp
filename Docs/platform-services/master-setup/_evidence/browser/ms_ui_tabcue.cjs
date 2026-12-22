/* F3 (design review 21 Dec): the leave-type tabs show a fade and an arrow on the side that has more. Opens Leave policy of an organisation at a narrow width and prints whether each cue is drawn,
 * then scrolls the strip to its end and prints again.
 *   MS_WIDTH=700 MS_WEB=http://localhost:3080 node ms_ui_tabcue.cjs c_admin */
const path = require('path')
const { open, waitText, settle, WEB } = require('./ms_browser_lib.cjs')

const who = process.argv[2] || 'c_admin'
const WIDTH = Number(process.env.MS_WIDTH || 700)

;(async () => {
  const { browser, page, log } = await open(who, WIDTH, 900)
  let step = 'open'
  try {
    await page.goto(WEB + '/platform-services/master-setup', { waitUntil: 'domcontentloaded', timeout: 180000 })
    if (!(await waitText(page, 'Leave policy', 150000))) throw new Error('no Leave policy row')
    await settle(page)
    step = 'open Leave policy'
    await page.getByText('Leave policy').first().click()
    await page.locator('[role="tablist"]').first().waitFor({ timeout: 120000 })
    await settle(page)
    await page.waitForTimeout(800)
    const cues = () => page.evaluate(() => ({
      before: !!document.querySelector('[data-scroll-cue="before"]'),
      after: !!document.querySelector('[data-scroll-cue="after"]'),
      strip: (() => { const s = document.querySelector('[role="tablist"]'); return s ? { scrollWidth: s.scrollWidth, clientWidth: s.clientWidth, scrollLeft: s.scrollLeft } : null })(),
    }))
    console.log('AT START: ' + JSON.stringify(await cues()))
    await page.screenshot({ path: path.join(__dirname, 'shots', `ui-tabcue-start-${who}-${WIDTH}.png`) })
    await page.evaluate(() => { const s = document.querySelector('[role="tablist"]'); s.scrollLeft = s.scrollWidth })
    await page.waitForTimeout(600)
    console.log('AT END:   ' + JSON.stringify(await cues()))
    await page.screenshot({ path: path.join(__dirname, 'shots', `ui-tabcue-end-${who}-${WIDTH}.png`) })
  } catch (e) {
    console.log(`ERROR at "${step}": ` + String(e).slice(0, 400))
  }
  console.log('errors:', log.errors.slice(0, 4).join(' ; ') || 'none')
  await browser.close()
})()
