/* HR (admin) in a real browser, wave 4: Candidate assessments > Ranking, Compare and the CSV file. LOCAL clone only (the smoke people of posting 383). */
const fs = require('fs')
const L = require('C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/smoke/ui_lib.cjs')
const W4 = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad/w4/lead'

;(async () => {
  const { browser, context, page, inflight, log } = await L.open('admin', { width: 1500, height: 950 })
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 90000 })
    await L.settle(page, inflight, 150000)
    await page.getByRole('tab', { name: 'Candidate assessments' }).click()
    await L.settle(page, inflight, 120000)
    await page.getByRole('button', { name: /^Ranking/ }).click()
    console.log('ranking view:', await L.settle(page, inflight, 60000))
    console.log('before choosing a posting:', (await L.text(page)).split('\n').map((x) => x.trim()).filter((x) => /Choose a job posting/.test(x)).slice(0, 3).join(' | '))

    // choose the posting (the control may be a native select or a custom one)
    const picker = page.getByLabel('Job posting').first()
    const tag = await picker.evaluate((el) => el.tagName).catch(() => '?')
    console.log('picker element:', tag)
    {
      let found = false
      for (let i = 0; i < 4 && !found; i++) {
        await picker.click()
        await L.sleep(500)
        const mine = page.getByRole('option', { name: /E2E-CLOSURE delete hired/ })
        if (i === 0) console.log('the four that read "E2E-CLOSURE delete hired":', JSON.stringify(await mine.allInnerTexts()))
        await mine.nth(i).click()
        await L.settle(page, inflight, 60000)
        const n = await page.locator('main tbody tr').count()
        console.log('option', i, '->', n, 'ranking rows')
        found = n > 0
      }
    }
    console.log('ranking loaded:', await L.settle(page, inflight, 90000))
    await L.shot(page, 'w4-hr-4-ranking', true)

    const rows = await page.evaluate(() => Array.from(document.querySelectorAll('main tbody tr')).map((tr) => Array.from(tr.querySelectorAll('td')).map((td) => td.innerText.trim().replace(/\s+/g, ' ')).join(' | ')))
    console.log('=== RANKING ROWS ===\n' + rows.join('\n'))
    console.log('headers:', await page.evaluate(() => Array.from(document.querySelectorAll('main thead th')).map((th) => th.innerText.trim().replace(/\s+/g, ' ')).join(' | ')))
    console.log('footer notes:', (await L.text(page)).split('\n').map((x) => x.trim()).filter((x) => /composite is|not ranked/i.test(x)).join(' || '))

    // press a composite: the server's formula
    const compositeButton = page.locator('main tbody tr').first().locator('button[aria-pressed]').first()
    if (await compositeButton.count()) {
      await compositeButton.click()
      await L.sleep(500)
      console.log('formula line:', (await L.text(page)).split('\n').map((x) => x.trim()).filter((x) => /\) \/ .* = /.test(x)).join(' || '))
    }

    // tick two, compare
    await page.getByLabel('Select Smoke Alpha to compare').check()
    await page.getByLabel('Select Smoke Delta to compare').check()
    await L.sleep(400)
    await page.getByRole('button', { name: 'Compare' }).click()
    console.log('compare loaded:', await L.settle(page, inflight, 60000))
    const dialog = page.getByRole('dialog')
    console.log('=== COMPARE DIALOG ===\n' + (await dialog.innerText()).split('\n').map((x) => x.trim()).filter(Boolean).slice(0, 46).join('\n'))
    await L.shot(page, 'w4-hr-5-compare')
    await page.keyboard.press('Escape')
    await L.sleep(600)

    // CSV
    const [download] = await Promise.all([page.waitForEvent('download', { timeout: 20000 }), page.getByRole('button', { name: /Export CSV/ }).click()])
    const file = W4 + '/' + download.suggestedFilename()
    await download.saveAs(file)
    console.log('=== CSV ' + download.suggestedFilename() + ' ===\n' + fs.readFileSync(file, 'utf8'))
    console.log('saved note:', (await L.text(page)).split('\n').map((x) => x.trim()).filter((x) => /was saved as/.test(x)).join(' | '))
    console.log('ranking/compare calls:', log.api.filter((x) => /assessment\/(ranking|compare)/.test(x)).map((x) => x.replace(/^.*\/api\//, '')).join(' | '))
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 700))
    await L.shot(page, 'w4-hr-error2', true).catch(() => {})
  } finally {
    L.report('hr ranking', log)
    await browser.close()
  }
})()
