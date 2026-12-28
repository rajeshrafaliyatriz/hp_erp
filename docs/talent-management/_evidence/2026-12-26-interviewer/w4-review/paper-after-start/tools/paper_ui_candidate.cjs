/* The candidate's page in a real browser (28 Dec 2026): "the paper comes with Start". LOCAL clone only. A TIMED test (Smoke India, 20 minutes).
 * Watches the real JSON of every GET of the paper, so the answer to "can the questions be read in the network tab before Start?" is read off the wire, not guessed. Never prints a token. */
const fs = require('fs')
const L = require('C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke/ui_lib.cjs')
const W = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/w4/lead/paper'
const st = JSON.parse(fs.readFileSync(W + '/paper_state.json', 'utf8'))
const QUESTION_TEXTS = ['15% of 240', 'train covers 60 km', 'next number: 2, 6, 12', 'Asha is taller', '3/4 + 1/8']

;(async () => {
  const { browser, page, inflight, log } = await L.open('guest', { width: 1100, height: 900 })
  const wire = []
  page.on('response', async (res) => {
    const url = res.url().split('?')[0]
    if (res.request().method() === 'GET' && /\/candidate-assessment\/[A-Za-z0-9]{64}$/.test(url)) {
      const body = await res.text().catch(() => '')
      let json = null
      try { json = JSON.parse(body) } catch (e) { /* not json */ }
      wire.push({ n: wire.length + 1, status: res.status(), started: json && json.data ? json.data.started : null, questions: json && json.data ? (json.data.questions || []).length : null, question_count: json && json.data ? json.data.question_count : null, texts_found: QUESTION_TEXTS.filter((t) => body.includes(t)).length })
    }
  })
  try {
    await page.goto(`${L.ORIGIN}/assessment/${st.india.token}`, { waitUntil: 'domcontentloaded', timeout: 180000 })
    await L.settle(page, inflight, 180000)
    const startText = await L.text(page)
    console.log('=== START SCREEN ===')
    console.log(startText.split('\n').map((x) => x.trim()).filter(Boolean).slice(0, 14).join('\n'))
    console.log('question text drawn on the Start screen?', QUESTION_TEXTS.some((t) => startText.includes(t)))
    console.log('"5 questions" on the Start screen?', /5 questions/.test(startText))
    console.log('WIRE before Start:', JSON.stringify(wire))
    await L.shot(page, 'paper-1-start')

    await page.getByRole('button', { name: 'Start' }).click()
    await page.waitForSelector('[data-testid="start-screen"]', { state: 'detached', timeout: 30000 }).catch(() => {})
    console.log('start pressed;', await L.settle(page, inflight, 60000))
    const paperText = await L.text(page)
    console.log('=== PAPER AFTER START (first lines) ===')
    console.log(paperText.split('\n').map((x) => x.trim()).filter(Boolean).slice(0, 12).join('\n'))
    console.log('question texts drawn after Start:', QUESTION_TEXTS.filter((t) => paperText.includes(t)).length, 'of', QUESTION_TEXTS.length)
    console.log('WIRE after Start:', JSON.stringify(wire.slice(1)))
    console.log('focus is on:', await page.evaluate(() => { const a = document.activeElement; return a ? a.tagName + (a.getAttribute('type') ? '[' + a.getAttribute('type') + ']' : '') : 'none' }))
    await L.shot(page, 'paper-2-paper')

    // an answer, then a reload in the middle: the paper and the saved answer come back with no Start screen
    const firstOption = page.locator('input[type="radio"]').first()
    if (await firstOption.count()) await firstOption.check().catch(() => {})
    await L.sleep(1500)
    await page.reload({ waitUntil: 'domcontentloaded' })
    await L.settle(page, inflight, 120000)
    const reloaded = await L.text(page)
    console.log('=== AFTER A RELOAD ===')
    console.log('Start screen again?', /Start\b/.test(reloaded) && (await page.locator('[data-testid="start-screen"]').count()) > 0)
    console.log('question texts drawn:', QUESTION_TEXTS.filter((t) => reloaded.includes(t)).length, 'of', QUESTION_TEXTS.length, '; "Previously answered" shown:', /Previously answered/.test(reloaded), '; countdown:', (reloaded.match(/\b\d{1,2}:\d{2}\b/) || [''])[0])
    console.log('WIRE all:', JSON.stringify(wire))
    await L.shot(page, 'paper-3-reloaded')
    console.log('API calls (no query):', log.api.map((l) => l.replace(/candidate-assessment\/[A-Za-z0-9]{64}/, 'candidate-assessment/<token>')).join('\n  '))
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 600))
    await L.shot(page, 'paper-error', true).catch(() => {})
  } finally {
    L.report('candidate page (the paper comes with Start)', log)
    await browser.close()
  }
})()
