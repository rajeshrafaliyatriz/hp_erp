/* The SECOND screen that touches roles: Settings > Roles and access (`/settings?s=roles`), and the audit section, as the administrator of organisation A (14 Dec 2026).
 * Read only: opens each section, waits for it to settle, records the visible text and takes a screenshot.
 *
 *   node rp_browser_settings.cjs <session-file.json> [roles audit ...]
 */
const { launch, signedIn, sleep, WEB, fs, path } = require('./rp_browser_lib.cjs')

const S = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'))
const SECTIONS = process.argv.slice(3).length ? process.argv.slice(3) : ['roles']
const OUT = path.join(__dirname, 'screens')
S.a_admin.profile_name = 'Admin'
S.a_admin.role_key = 'administrator'

async function settle(page, ms) {
  const end = Date.now() + ms
  let last = ''
  let stableFor = 0
  while (Date.now() < end) {
    const text = (await page.evaluate(() => document.body.innerText)) || ''
    const pulses = await page.locator('[class*="animate-pulse"]').count()
    stableFor = text.length > 200 && text === last && pulses === 0 && !/Loading/.test(text) ? stableFor + 1 : 0
    last = text
    if (stableFor >= 3) break
    await sleep(1000)
  }
  return last
}

;(async () => {
  const browser = await launch()
  try {
    const s = await signedIn(browser, S.a_admin)
    const calls = []
    s.page.on('response', (r) => { try { const u = new URL(r.url()); if (/\/(organization|user)\//.test(u.pathname)) calls.push(r.request().method() + ' ' + u.pathname.replace(/^.*\/(organization|user)\//, '/$1/') + ' ' + r.status()) } catch { /* ignore */ } })
    for (const id of SECTIONS) {
      await s.page.goto(`${WEB}/settings?s=${id}`, { waitUntil: 'domcontentloaded', timeout: 120000 })
      const text = await settle(s.page, 60000)
      await s.page.screenshot({ path: path.join(OUT, `19-settings-${id}.png`) })
      console.log(`== settings ?s=${id}: ${text.replace(/\s+/g, ' ').slice(0, 700)}`)
    }
    console.log('calls:', [...new Set(calls)].join(' | ').slice(0, 400))
    console.log('page errors:', s.errors.length, s.errors.slice(0, 3).join(' || ').slice(0, 300))
    await s.context.close()
  } finally {
    await browser.close().catch(() => {})
  }
})().catch((e) => { console.error('ERROR', String(e).replace(/token=[^&\s]+/g, 'token=***').slice(0, 800)); process.exit(1) })
