const fs = require('fs')
const L = require('C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke/ui_lib.cjs')
const W4 = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/w4/lead'
const st = JSON.parse(fs.readFileSync(W4 + '/w4_state.json', 'utf8'))
;(async () => {
  const { browser, page, inflight, log } = await L.open('guest', { width: 1100, height: 900 })
  try {
    await page.addInitScript(() => {
      window.__said = []
      const iv = setInterval(() => {
        const el = document.querySelector('[data-testid="time-announcer"]')
        if (!el) return
        clearInterval(iv)
        new MutationObserver(() => { const t = el.textContent.trim(); if (t) window.__said.push(t) }).observe(el, { childList: true, characterData: true, subtree: true })
      }, 100)
    })
    await page.goto(`${L.ORIGIN}/assessment/${st.foxtrot_token}`, { waitUntil: 'domcontentloaded', timeout: 120000 })
    const t0 = Date.now(); let done = false
    while (Date.now() - t0 < 90000) {
      const t = await L.text(page)
      if (t.includes('The link will not open again.') && !t.includes('Submit assessment')) { done = true; break }
      await L.sleep(1000)
    }
    console.log('handed in by itself:', done, 'after', Math.round((Date.now() - t0) / 1000), 's')
    const lines = (await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean)
    console.log(lines.slice(0, 14).join('\n'))
    console.log('announcer said:', JSON.stringify(await page.evaluate(() => window.__said || [])))
    console.log('API:', log.api.map((l) => l.replace(/[A-Za-z0-9]{64}/, '<token>')).join(' | '))
    await L.shot(page, 'w4-cand-5-handed-in')
  } catch (e) { console.log('ERROR', String(e).slice(0, 400)) } finally { L.report('probe2', log); await browser.close() }
})()
