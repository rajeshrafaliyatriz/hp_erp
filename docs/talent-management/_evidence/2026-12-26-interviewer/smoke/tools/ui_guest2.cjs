/* The guest in a real browser, part 2: file a scorecard through the public page, see what it says afterwards, reload (the session lives in the tab), then "Close this page" and see the session go. Secrets masked. */
const L = require('./ui_lib.cjs')

const mask = (s) => String(s).replace(/IV-[A-Z2-9]{8}/g, 'IV-********').replace(/\b[A-Z2-9]{4}-[A-Z2-9]{4}\b/g, '****-****').replace(/(token|session|id)=[^&\s]+/g, '$1=***')

;(async () => {
  const st = L.state()
  const { browser, page, inflight, log } = await L.open('guest', { width: 1100, height: 900 })
  try {
    await page.goto(`${L.ORIGIN}/interview?id=${encodeURIComponent(st.guest2_id)}`, { waitUntil: 'domcontentloaded', timeout: 120000 })
    await L.sleep(3000)
    await page.getByLabel(/passcode/i).first().fill(st.guest2_pass)
    await page.getByRole('button', { name: 'Open', exact: true }).click()
    console.log('brief:', await L.settle(page, inflight, 90000))

    const selects = page.locator('select')
    const n = await selects.count()
    console.log('rating boxes:', n)
    const words = ['3. Applied Expertise', '4. Advanced Practice', '3. Applied Expertise', '3. Applied Expertise', '4. Advanced Practice']
    for (let i = 0; i < n; i++) await selects.nth(i).selectOption({ label: words[i % words.length] })
    await page.getByText('Yes', { exact: true }).first().click()
    const areas = page.locator('textarea')
    await areas.nth(0).fill('Friendly, clear and honest about what they do not know yet; a good fit for a first job in the team.')
    await areas.nth(1).fill('Communication')
    await areas.nth(2).fill('Needs more hands-on practice')
    await L.sleep(3000)
    console.log('autosave calls (guest scorecard):', log.api.filter((x) => /interview-guest\/scorecard$/.test(x)).length)
    await page.getByRole('button', { name: 'Submit scorecard' }).click()
    await L.sleep(2500)
    console.log('after submit:', await L.settle(page, inflight, 60000))
    await L.shot(page, 'guest-4-submitted', true)
    const lines = (await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean)
    const i = lines.findIndex((x) => /Your scorecard is in|scorecard is in/i.test(x))
    console.log('message after submit:', i >= 0 ? lines[i] : '(not found)')
    const j = lines.findIndex((x) => x === 'The other interviewers')
    console.log('the others block:', mask(lines.slice(j, j + 5).join(' | ')))
    console.log('submit calls:', log.api.filter((x) => /submit/.test(x)).join(' | '))

    // a reload: the session lives in this tab only
    await page.reload({ waitUntil: 'domcontentloaded' })
    await L.sleep(3500)
    await L.settle(page, inflight, 60000)
    const after = await L.text(page)
    console.log('after a reload the brief is still open (no passcode asked):', /Your scorecard/.test(after) && !/Type the Interview ID and the passcode/.test(after))

    // close this page: the session goes
    await page.getByRole('button', { name: /Close this page/i }).click().catch(() => {})
    await L.sleep(1500)
    const store = await page.evaluate(() => ({ session: Object.keys(window.sessionStorage), local: Object.keys(window.localStorage) }))
    console.log('after "Close this page": sessionStorage keys', JSON.stringify(store.session), '| localStorage keys', JSON.stringify(store.local))
    console.log('the page asks for the passcode again:', /Type the Interview ID and the passcode/.test(await L.text(page)))
  } catch (e) {
    console.log('ERROR', mask(String(e)).slice(0, 700))
    await L.shot(page, 'guest-2-error', true).catch(() => {})
  } finally {
    L.report('guest scorecard', log)
    await browser.close()
  }
})()
