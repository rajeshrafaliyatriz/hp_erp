/* Master Setup > Interview rules in a real browser (wave 4, S8a): open the form, change the edit window to 48 hours, save, read the preview. LOCAL clone only. */
const L = require('C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke/ui_lib.cjs')

;(async () => {
  const { browser, page, inflight, log } = await L.open('admin', { width: 1440, height: 1000 })
  try {
    await page.goto(L.ORIGIN + '/platform-services/master-setup', { waitUntil: 'domcontentloaded', timeout: 120000 })
    await L.settle(page, inflight, 150000)
    await page.getByRole('button', { name: /Interview rules/ }).first().click()
    console.log('form opened:', await L.settle(page, inflight, 120000))
    await L.sleep(1500)
    await L.shot(page, 'w4-ms-2-form', true)
    const lines = (await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean)
    const i = lines.findIndex((x) => /^Interview rules$/.test(x))
    console.log('=== FORM ===\n' + lines.slice(Math.max(i, 0), Math.max(i, 0) + 80).join('\n'))
    const fields = await page.evaluate(() => Array.from(document.querySelectorAll('main input, main textarea, main select')).map((el) => `${el.tagName.toLowerCase()}[${el.getAttribute('type') || ''}] name=${el.getAttribute('name') || ''} aria=${el.getAttribute('aria-label') || ''} value=${el.value}`))
    console.log('=== fields ===\n' + fields.join('\n'))
    const buttons = await page.evaluate(() => Array.from(document.querySelectorAll('main button')).map((el) => (el.getAttribute('aria-label') || el.innerText || '').trim().replace(/\s+/g, ' ').slice(0, 50)).filter(Boolean))
    console.log('=== buttons ===\n' + [...new Set(buttons)].join(' | '))
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 600))
    await L.shot(page, 'w4-ms-error2', true).catch(() => {})
  } finally {
    L.report('master setup form', log)
    await browser.close()
  }
})()
