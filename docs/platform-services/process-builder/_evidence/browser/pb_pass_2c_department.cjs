/* Phase 5, pass 2c: the Department tab AFTER (15 Dec 2026): Department Management > a department > Process is the same workspace as the central screen, pre-filtered to that department.
 * Read-only: it opens screens and a sheet, and writes nothing. Sentinel organisation 99401, department "PB Dept A1" (id 2336), as the administrator and as the department head (a_head).
 *
 *   D1  the department's Process tab lists the SAME processes the server holds for that department (checked through the API)
 *   D2  "New process" inside the tab does not ask where it belongs: the department is fixed ("This department")
 *   D3  the department head, who holds no menu right of her own, still sees and can work her department's processes
 *   D4  the same tab at 390 px
 *
 *   node pb_pass_2c_department.cjs
 */
const L = require('./pb_browser_lib.cjs')

const API = process.env.PB_API || 'http://127.0.0.1:8050/api/platform/process-builder'
const DEPT = Number(require('../e2e/sentinel_manifest.json').departments['PB Dept A1'])
const out = { started: new Date().toISOString(), steps: [] }
const note = (key, ok, detail) => {
  const text = typeof detail === 'string' ? detail : JSON.stringify(detail)
  out.steps.push({ key, ok, detail: (text || '').slice(0, 600) })
  console.log((ok ? 'OK   ' : 'FAIL ') + key + (text ? '  ' + text.slice(0, 280) : ''))
}
const settle = async (page, ms = 1500) => {
  await page.waitForFunction(() => !document.querySelector('[role=status][aria-label^="Loading"]'), null, { timeout: 120000 }).catch(() => {})
  await page.waitForTimeout(ms)
}
const bodyText = async (page) => ((await page.locator('body').innerText().catch(() => '')) || '').replace(/\s+/g, ' ').trim()
const api = async (who, path) => (await fetch(API + path, { headers: { Authorization: 'Bearer ' + L.session()[who].token, Accept: 'application/json' } })).json()

async function open(browser, who, width) {
  const s = await L.signedIn(browser, who, width, 900)
  await L.open(s.page, '/module/organizational-management/organization-setup/department-management', null, 180000)
  // the words "Department" are also in the sidebar, where they are never visible: wait for the sentinel department's own row (the list takes a while on the dev server)
  await s.page.getByText('PB Dept A1').first().waitFor({ state: 'visible', timeout: 280000 })
  await settle(s.page, 2000)
  const eye = s.page.getByRole('row', { name: /PB Dept A1/ }).getByRole('button').first()
  const row = s.page.getByText('PB Dept A1').first()
  if ((await eye.count()) > 0) await eye.click().catch(async () => { await row.click() })
  else await row.click()
  await settle(s.page, 2500)
  await s.page.getByRole('button', { name: /^process$/i }).or(s.page.getByRole('tab', { name: /^process$/i })).first().click()
  await settle(s.page, 3000)
  return s
}

;(async () => {
  const browser = await L.launch()
  for (const [who, width] of [['a_admin', 1440], ['a_head', 1440], ['a_admin', 390]]) {
    let s
    try {
      s = await open(browser, who, width)
      const text = await bodyText(s.page)
      await L.shot(s.page, `department-tab-${who}`, width)
      const served = ((await api(who, `/processes?scope=department&department=${DEPT}&limit=100`)).data || {}).rows || []
      const missing = served.filter((p) => !text.includes(p.name)).map((p) => p.name)
      note(`D1 ${who} at ${width}: the tab lists every process the server holds for the department`, served.length > 0 && missing.length === 0, `${served.length} on the server; missing on screen: ${JSON.stringify(missing)}`)
      if (width === 1440 && who === 'a_admin') {
        const add = s.page.getByRole('button', { name: 'New process' }).first()
        if ((await add.count()) > 0) {
          await add.click()
          await s.page.waitForSelector('[role=dialog]', { timeout: 20000 })
          await s.page.waitForTimeout(800)
          const sheet = (await s.page.locator('[role=dialog]').first().innerText()).replace(/\s+/g, ' ')
          await L.shot(s.page, 'department-tab-new-process', width)
          note('D2 the sheet inside a department fixes where it belongs and does not ask', /This department|Where it belongs/.test(sheet) && !/Whole organisation/.test(sheet), sheet.slice(0, 300))
        } else {
          note('D2 the tab has a New process button for the administrator', false, text.slice(0, 200))
        }
      }
      note(`D3/D4 ${who} at ${width}: the page has no console error and no refused request`, s.problems.console.length === 0 && s.problems.requests.length === 0, JSON.stringify({ console: s.problems.console.slice(0, 3), requests: s.problems.requests.slice(0, 4) }))
    } catch (error) {
      note(`${who} at ${width} ran to its end without an exception`, false, String(error).slice(0, 500))
      if (s) await L.shot(s.page, `department-tab-${who}-error`, width).catch(() => null)
    }
    if (s) await s.context.close()
  }
  await browser.close()
  out.finished = new Date().toISOString()
  out.ok = out.steps.filter((s) => s.ok).length
  out.failed = out.steps.filter((s) => !s.ok).length
  L.fs.writeFileSync(L.path.join(__dirname, 'results-pass2c-department.json'), JSON.stringify(out, null, 2))
  console.log(`${out.ok} ok, ${out.failed} failed`)
})().catch((e) => { console.error(e); process.exit(1) })
