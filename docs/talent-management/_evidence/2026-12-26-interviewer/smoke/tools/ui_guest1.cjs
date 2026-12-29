/* An outside guest interviewer in a real browser, signed in as NOBODY: the public page /interview. Id prefilled from ?id=, nothing asked of the server until Open, the one refusal sentence,
 * the brief and the scorecard, the headers of the page, where the session is kept, and a reload. Secrets are masked in the log. */
const L = require('./ui_lib.cjs')

const mask = (s) => String(s).replace(/IV-[A-Z2-9]{8}/g, 'IV-********').replace(/\b[A-Z2-9]{4}-[A-Z2-9]{4}\b/g, '****-****').replace(/(token|session|id)=[^&\s]+/g, '$1=***')

;(async () => {
  const st = L.state()
  const { browser, context, page, inflight, log } = await L.open('guest', { width: 1100, height: 900 })
  const docHeaders = {}
  page.on('response', async (res) => {
    try {
      const u = new URL(res.url())
      if (u.pathname === '/interview' && res.request().resourceType() === 'document') {
        const h = res.headers()
        for (const k of ['cache-control', 'referrer-policy', 'x-robots-tag', 'x-frame-options', 'content-security-policy', 'x-content-type-options']) docHeaders[k] = h[k]
        docHeaders.status = res.status()
      }
    } catch (e) { /* ignore */ }
  })
  try {
    const url = `${L.ORIGIN}/interview?id=${encodeURIComponent(st.guest2_id)}`
    const apiBefore = log.api.length
    await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 120000 })
    await L.sleep(4000)
    console.log('page loaded; API calls made before pressing Open:', log.api.length - apiBefore, '(0 expected)')
    console.log('document headers:', JSON.stringify(docHeaders))
    const t0 = (await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean)
    console.log('--- the page before Open ---\n' + mask(t0.slice(0, 25).join('\n')))
    const idValue = await page.locator('input').first().inputValue().catch(() => '')
    console.log('Interview ID box is prefilled:', idValue === st.guest2_id)
    console.log('app shell / sidebar present (should be none):', (await page.locator('aside, nav').count()) > 0)
    console.log('AI assistant buttons on the page (should be 0):', await page.getByRole('button', { name: /with AI/i }).count())
    await L.shot(page, 'guest-1-open')

    // a wrong passcode
    const inputs = page.locator('input')
    console.log('inputs:', await inputs.count(), (await inputs.evaluateAll((els) => els.map((e) => `${e.type}:${e.getAttribute('name') || e.getAttribute('aria-label') || e.getAttribute('placeholder') || ''}`))).join(' | '))
    const pass = page.getByLabel(/passcode/i).first()
    await pass.fill('AAAA-BBBB')
    await page.getByRole('button', { name: 'Open', exact: true }).click()
    await L.sleep(2500)
    console.log('after a wrong passcode:', mask((await L.text(page)).split('\n').filter((x) => /did not work|ended|Ask the hiring/i.test(x)).join(' | ')))
    await L.shot(page, 'guest-2-refused')

    // the right one
    await pass.fill(st.guest2_pass)
    await page.getByRole('button', { name: 'Open', exact: true }).click()
    console.log('brief:', await L.settle(page, inflight, 90000))
    await L.sleep(1500)
    await L.shot(page, 'guest-3-brief', true)
    const lines = (await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean)
    console.log('--- the brief (first 70 lines, masked) ---\n' + mask(lines.slice(0, 70).join('\n')))
    const store = await page.evaluate(() => ({ local: Object.keys(window.localStorage), session: Object.keys(window.sessionStorage), cookie: document.cookie }))
    console.log('browser storage after Open: localStorage keys', JSON.stringify(store.local), '| sessionStorage keys', JSON.stringify(store.session), '| cookies:', JSON.stringify(store.cookie))
    console.log('AI assistant buttons on the brief (should be 0):', await page.getByRole('button', { name: /with AI/i }).count())
  } catch (e) {
    console.log('ERROR', mask(String(e)).slice(0, 600))
    await L.shot(page, 'guest-error', true).catch(() => {})
  } finally {
    L.report('guest page', log)
    await browser.close()
  }
})()
