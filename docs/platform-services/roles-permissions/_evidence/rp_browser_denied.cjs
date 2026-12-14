/* What a person WITHOUT the right sees when they type the screen's address (14 Dec 2026): the HR person after the administrator revoked View, and the employee who never had it.
 * Waits up to 40 s for the screen to settle, then records the visible text and takes a screenshot. Read only; nothing is changed.
 *
 *   node rp_browser_denied.cjs <session-file.json> [fresh|cached]
 *
 * `fresh` = a brand new browser context (no sidebar cache); `cached` = a context that has seen the screen while allowed is not possible here, so it is the same context reloaded.
 */
const { launch, signedIn, sleep, WEB, SCREEN, fs, path } = require('./rp_browser_lib.cjs')

const S = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'))
const OUT = path.join(__dirname, 'screens')
const LOOK = { a_hr: ['HR', 'hr_manager'], a_employee: ['Employee', 'employee'] }
for (const [k, v] of Object.entries(LOOK)) { S[k].profile_name = v[0]; S[k].role_key = v[1] }

/** Waits for real content (not the blank page before hydration), then until the text has not changed and no skeleton is on screen for 4 s in a row, or `ms` is up. */
async function settle(page, ms) {
  const end = Date.now() + ms
  let last = ''
  let stableFor = 0
  while (Date.now() < end) {
    const text = (await page.evaluate(() => document.body.innerText)) || ''
    const pulses = await page.locator('[class*="animate-pulse"]').count()
    stableFor = text.length > 200 && text === last && pulses === 0 && !/Loading roles/.test(text) ? stableFor + 1 : 0
    last = text
    if (stableFor >= 4) break
    await sleep(1000)
  }
  return last
}

;(async () => {
  const browser = await launch()
  try {
    for (const who of ['a_hr', 'a_employee']) {
      const s = await signedIn(browser, S[who])
      const calls = []
      s.page.on('response', (r) => { try { const u = new URL(r.url()); if (/\/user\//.test(u.pathname)) calls.push(r.request().method() + ' ' + u.pathname.replace(/^.*\/user\//, '/user/') + ' ' + r.status()) } catch { /* ignore */ } })
      await s.page.goto(WEB + SCREEN, { waitUntil: 'domcontentloaded', timeout: 120000 })
      const text = await settle(s.page, 40000)
      const file = path.join(OUT, `17-denied-${who}.png`)
      await s.page.screenshot({ path: file })
      const pulses = await s.page.locator('[class*="animate-pulse"]').count()
      console.log(`== ${who}: still loading after 40 s: ${/Loading roles/.test(text) || pulses > 0} (pulse blocks ${pulses})`)
      console.log('   visible text:', text.replace(/\s+/g, ' ').slice(0, 420))
      console.log('   screen calls:', [...new Set(calls)].join(' | ').slice(0, 300))
      await s.context.close()
    }
  } finally {
    await browser.close().catch(() => {})
  }
})().catch((e) => { console.error('ERROR', String(e).replace(/token=[^&\s]+/g, 'token=***').slice(0, 800)); process.exit(1) })
