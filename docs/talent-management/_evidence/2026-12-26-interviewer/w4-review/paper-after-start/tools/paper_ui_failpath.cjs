/* The one new way for Start to go wrong, in a real browser (28 Dec 2026): the clock starts, and the connection fails on the request that brings the paper. LOCAL clone only. Smoke Juliet, a 20-minute test.
 * The first GET of the paper AFTER Start is dropped by the browser (Playwright route); the Start screen must stay with its sentence, and the next press must bring the paper WITHOUT restarting the clock. Never prints a token. */
const fs = require('fs')
const L = require('C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke/ui_lib.cjs')
const W = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/w4/lead/paper'
const st = JSON.parse(fs.readFileSync(W + '/paper_state.json', 'utf8'))

;(async () => {
  const { browser, page, inflight, log } = await L.open('guest', { width: 1100, height: 900 })
  let dropNextPaper = false
  let dropped = 0
  await page.route(/\/api\/candidate-assessment\/[A-Za-z0-9]{64}(\?.*)?$/, (route) => {
    if (route.request().method() === 'GET' && dropNextPaper) {
      dropNextPaper = false
      dropped += 1
      return route.abort('connectionfailed')
    }
    return route.continue()
  })
  try {
    await page.goto(`${L.ORIGIN}/assessment/${st.juliet.token}`, { waitUntil: 'domcontentloaded', timeout: 180000 })
    await L.settle(page, inflight, 180000)
    console.log('Start screen drawn:', (await page.locator('[data-testid="start-screen"]').count()) > 0)

    dropNextPaper = true
    await page.getByRole('button', { name: 'Start' }).click()
    await L.sleep(4000)
    const afterFail = await page.evaluate(() => ({
      startScreen: Boolean(document.querySelector('[data-testid="start-screen"]')),
      error: (document.querySelector('[data-testid="start-error"]') || {}).textContent || null,
      role: (document.querySelector('[data-testid="start-error"]') || { getAttribute: () => null }).getAttribute('role'),
      buttonEnabled: (() => { const b = document.querySelector('[data-testid="start-button"]'); return b ? !b.disabled : null })(),
      questionsDrawn: document.querySelectorAll('input[type="radio"], textarea').length,
    }))
    console.log('=== AFTER THE DROPPED REQUEST ===')
    console.log(JSON.stringify(afterFail))
    console.log('requests dropped by the browser:', dropped)
    await L.shot(page, 'paper-4-failpath-error')

    await page.getByRole('button', { name: 'Start' }).click()
    await page.waitForSelector('[data-testid="start-screen"]', { state: 'detached', timeout: 30000 }).catch(() => {})
    await L.settle(page, inflight, 60000)
    const text = await L.text(page)
    console.log('=== AFTER THE SECOND PRESS ===')
    console.log('Start screen gone:', (await page.locator('[data-testid="start-screen"]').count()) === 0, '; questions drawn:', await page.locator('input[type="radio"]').count() > 0, '; countdown:', (text.match(/\b\d{1,2}:\d{2}\b/) || [''])[0], '(it must be under 20:00: the clock was started by the FIRST press and not restarted)')
    await L.shot(page, 'paper-5-failpath-recovered')
    console.log('API calls (no query):', log.api.map((l) => l.replace(/candidate-assessment\/[A-Za-z0-9]{64}/, 'candidate-assessment/<token>')).join('\n  '))
    console.log('requests that failed in the browser:', [...new Set(log.bad.map((l) => l.replace(/candidate-assessment\/[A-Za-z0-9]{64}/, 'candidate-assessment/<token>')))].join(' | '))
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 600))
    await L.shot(page, 'paper-failpath-error', true).catch(() => {})
  } finally {
    await browser.close()
  }
})()
