/* The candidate's page in a real browser (wave 4, S7b): Start screen, the server clock, the hints, the automatic hand-in. LOCAL clone only. Foxtrot's Test 1 has a ONE-minute limit.
 * Never prints a token. */
const fs = require('fs')
const L = require('C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke/ui_lib.cjs')
const W4 = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/w4/lead'
const st = JSON.parse(fs.readFileSync(W4 + '/w4_state.json', 'utf8'))

;(async () => {
  const { browser, page, inflight, log } = await L.open('guest', { width: 1100, height: 900 })
  try {
    // watch the announcer region from the first paint
    await page.addInitScript(() => {
      window.__said = []
      const start = () => {
        const watch = () => {
          const el = document.querySelector('[data-testid="time-announcer"]')
          if (!el) return false
          new MutationObserver(() => { const t = el.textContent.trim(); if (t) window.__said.push(t) }).observe(el, { childList: true, characterData: true, subtree: true })
          return true
        }
        if (!watch()) { const iv = setInterval(() => { if (watch()) clearInterval(iv) }, 200) }
      }
      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start()
    })

    await page.goto(`${L.ORIGIN}/assessment/${st.foxtrot_token}`, { waitUntil: 'domcontentloaded', timeout: 120000 })
    await L.settle(page, inflight, 120000)
    const startText = await L.text(page)
    console.log('=== START SCREEN ===')
    console.log(startText.split('\n').map((x) => x.trim()).filter(Boolean).slice(0, 22).join('\n'))
    console.log('question text drawn on the start screen?', /15% of 240|train covers 60 km/.test(startText))
    await L.shot(page, 'w4-cand-1-start')

    // the questions travel in the JSON before Start (known): say so from the real wire
    const showCalls = log.api.filter((l) => /GET .*\/candidate-assessment\//.test(l))
    console.log('GET show calls so far:', showCalls.length)

    await page.getByRole('button', { name: 'Start' }).click()
    await page.waitForSelector('[data-testid="start-screen"]', { state: 'detached', timeout: 20000 }).catch(() => {})
    console.log('start pressed;', await L.settle(page, inflight, 60000))
    const paperText = await L.text(page)
    console.log('=== PAPER AFTER START (first lines) ===')
    console.log(paperText.split('\n').map((x) => x.trim()).filter(Boolean).slice(0, 16).join('\n'))
    await L.shot(page, 'w4-cand-2-paper')

    // an answer, a departure and a paste
    const firstOption = page.locator('input[type="radio"]').first()
    if (await firstOption.count()) await firstOption.check().catch(() => {})
    await L.sleep(1200)
    await page.evaluate(() => window.dispatchEvent(new Event('blur')))
    await L.sleep(500)
    await page.evaluate(() => {
      const target = document.querySelector('fieldset, form, main, [role="radiogroup"]') || document.body
      target.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true }))
    })
    await L.sleep(2500)
    console.log('signal calls so far:', log.api.filter((l) => /\/signal /.test(l)).join(' | ') || 'none')
    console.log('badge text now:', (await page.evaluate(() => (document.body.innerText.match(/\b\d{1,2}:\d{2}\b/) || [''])[0])))

    // wait for the clock to run out; the page must hand in by itself
    const t0 = Date.now()
    let done = ''
    while (Date.now() - t0 < 100000) {
      done = (await L.text(page)).includes('submitted') || (await L.text(page)).includes('You can close this page') ? 'handed in' : ''
      if (done) break
      await L.sleep(1500)
    }
    console.log('after', Math.round((Date.now() - t0) / 1000), 's:', done || 'NOT handed in')
    await L.shot(page, 'w4-cand-3-after')
    console.log('=== END TEXT ===')
    console.log((await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean).slice(0, 12).join('\n'))
    console.log('announcer said:', JSON.stringify(await page.evaluate(() => window.__said || [])))
    console.log('API calls (no query):', log.api.map((l) => l.replace(/\/assessment\/[A-Za-z0-9]{64}/, '/assessment/<token>').replace(/candidate-assessment\/[A-Za-z0-9]{64}/, 'candidate-assessment/<token>')).join('\n  '))
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 600))
    await L.shot(page, 'w4-cand-error', true).catch(() => {})
  } finally {
    L.report('candidate page', log)
    await browser.close()
  }
})()
