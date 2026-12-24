const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')
;(async () => {
  const { browser, page, log } = await open(process.argv[2] || 'a_priya', 1440, 900)
  try {
    await page.goto(WEB + '/module/hrit-solutions/leave-management/leave-requests?apply=1', { waitUntil: 'domcontentloaded', timeout: 180000 })
    await waitText(page, 'Leave Type', 150000); await settle(page)
    await page.screenshot({ path: path.join(__dirname, 'shots', 'ui-apply-explore-1440.png') })
    const controls = await page.evaluate(() => Array.from(document.querySelectorAll('[role=dialog] input, [role=dialog] select, [role=dialog] button, [role=dialog] textarea, [role=dialog] [role=combobox]')).map((e) => (e.getAttribute('aria-label') || e.getAttribute('id') || e.getAttribute('placeholder') || e.textContent || '').trim().slice(0, 40) + ' <' + e.tagName.toLowerCase() + (e.type ? ':' + e.type : '') + '>'))
    console.log('CONTROLS: ' + controls.join(' ; '))
    console.log((await text(page, 1500)).split('\n').slice(0, 40).join(' | '))
  } catch (e) { console.log('ERROR ' + String(e).slice(0, 400)) }
  console.log('errors:', log.errors.slice(0, 5).join(' ; ') || 'none')
  await browser.close()
})()
