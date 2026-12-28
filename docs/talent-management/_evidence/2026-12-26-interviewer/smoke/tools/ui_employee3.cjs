/* Employee in a real browser: resume link, draft autosave, a full scorecard through the real form, submit, and what the page says afterwards. */
const L = require('./ui_lib.cjs')

;(async () => {
  const { browser, context, page, inflight, log } = await L.open('employee')
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/my-interviews', { waitUntil: 'domcontentloaded', timeout: 90000 })
    await L.settle(page, inflight, 120000)
    await page.getByText('Smoke Echo', { exact: false }).first().click()
    console.log('brief:', await L.settle(page, inflight, 120000))

    // 1) the resume: a signed address in a new tab. Only the host and the path are printed.
    const popupPromise = context.waitForEvent('page', { timeout: 15000 }).catch(() => null)
    await page.getByRole('button', { name: 'Open resume' }).click()
    const popup = await popupPromise
    await L.sleep(1500)
    const body1 = await L.text(page)
    if (popup) {
      const u = new URL(popup.url())
      console.log('resume opened a new tab at:', u.host + u.pathname, '| has a signature in its query:', /signature|expires|X-Amz|token/i.test(u.search))
      await popup.close().catch(() => {})
    } else {
      console.log('resume: no new tab opened. Page text near the button:', body1.split('\n').filter((x) => /resume|link|could not|not available|try again/i.test(x)).slice(0, 5).join(' | '))
    }

    // 2) a rating and a comment, then wait to see the draft saved by itself
    const selects = page.locator('main select')
    console.log('rating boxes:', await selects.count())
    await selects.nth(0).selectOption({ label: '4. Advanced Practice' })
    await selects.nth(1).selectOption({ label: '3. Applied Expertise' })
    await selects.nth(2).selectOption({ label: '4. Advanced Practice' })
    await page.locator('main textarea').first().fill('Draft comment typed in the browser to see the autosave.')
    await L.sleep(4000)
    const puts = log.api.filter((l) => /^PUT .*scorecard/.test(l))
    console.log('autosave calls so far (PUT scorecard):', puts.length, puts.slice(-2).join(' | '))
    await L.shot(page, 'emp-3-draft', true)

    // 3) finish and submit
    await selects.nth(3).selectOption({ label: '3. Applied Expertise' })
    await selects.nth(4).selectOption({ label: '4. Advanced Practice' })
    await page.getByLabel('Yes', { exact: true }).check().catch(async () => { await page.getByText('Yes', { exact: true }).first().click() })
    await page.locator('main textarea').first().fill('Clear structured answers, good questions about the team, a few gaps in estimation but learns fast.')
    await page.locator('main textarea').nth(1).fill('Structured thinking and calm communication')
    await page.locator('main textarea').nth(2).fill('Estimation depth')
    await L.sleep(1500)
    await page.getByRole('button', { name: 'Submit scorecard' }).click()
    await L.sleep(2500)
    console.log('after submit:', await L.settle(page, inflight, 60000))
    await L.shot(page, 'emp-3-submitted', true)
    const t = await L.text(page)
    const lines = t.split('\n').map((x) => x.trim()).filter(Boolean)
    const i = lines.findIndex((x) => x === 'Your scorecard')
    console.log('--- from "Your scorecard" on ---')
    console.log(lines.slice(i, i + 70).join('\n'))
    console.log('submit calls:', log.api.filter((l) => /submit/.test(l)).join(' | '))
  } catch (e) {
    console.log('ERROR', String(e).slice(0, 500))
    await L.shot(page, 'emp-3-error', true).catch(() => {})
  } finally {
    L.report('employee scorecard', log)
    await browser.close()
  }
})()
