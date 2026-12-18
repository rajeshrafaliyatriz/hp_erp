/* Phase 5, pass 1: the NEW screens as a real person sees them (15 Dec 2026). Real Chromium, real front end (:3050), real back end (:8050), sentinel organisation 99401.
 * Read-only: it opens each screen as the right person, waits for the real content, saves a screenshot at 1440 and at 390 px, runs axe-core, measures targets under 40 px and
 * horizontal scroll, and records every console error and failed request. Screenshots go OUTSIDE the repository (D:/dev/pb-browser-2026-12-15/after-*.png).
 *
 *   PB_PROCESS=15 PB_RUN=9 node pb_pass_1_screens.cjs       (the ids of a published sentinel process and a running run; defaults below)
 */
const L = require('./pb_browser_lib.cjs')

const PROCESS = process.env.PB_PROCESS || '15'
const RUN = process.env.PB_RUN || '9'
const out = { started: new Date().toISOString(), process: PROCESS, run: RUN, screens: {} }

const text = async (page, selector = 'main') => ((await page.locator(selector).first().innerText().catch(() => '')) || '').replace(/\s+/g, ' ').trim()

async function screen(browser, key, who, width, route, ready, extra) {
  const { page, problems, context } = await L.signedIn(browser, who, width, width >= 1024 ? 900 : 844)
  const r = { who, width, route, problems }
  try {
    await L.open(page, route, ready, 170000)
    // the real content, not the skeleton: wait until nothing on the page says "Loading" (a fixed wait showed skeleton rows on the 390 px hub)
    await page.waitForFunction(() => !document.querySelector('[role=status][aria-label^="Loading"]'), null, { timeout: 90000 }).catch(() => {})
    await page.waitForTimeout(1500)
    r.title = (await page.title()) || null
    r.text = (await text(page)).slice(0, 1400)
    if (extra) r.extra = await extra(page)
    r.shot = await L.shot(page, `after-${key}`, width)
    r.axe = await L.axe(page)
    r.measure = await L.measure(page)
  } catch (e) {
    r.error = String(e).slice(0, 300)
    r.shot = await L.shot(page, `after-${key}-error`, width).catch(() => null)
  }
  out.screens[`${key}@${width}`] = r
  await context.close()
  return r
}

;(async () => {
  const browser = await L.launch()
  const jobs = [
    ['hub-admin', 'a_admin', '/platform-services/add-process', 'text=Process builder', async (p) => ({ rows: await p.locator('table tbody tr').count(), newButton: await p.getByRole('button', { name: 'New process' }).count() })],
    ['workspace-admin', 'a_admin', `/platform-services/add-process/${PROCESS}`, 'text=Steps', async (p) => ({ tabs: await p.locator('[role=tab]').allInnerTexts() })],
    ['workspace-map', 'a_admin', `/platform-services/add-process/${PROCESS}?tab=map`, 'text=Map', null],
    ['workspace-history', 'a_admin', `/platform-services/add-process/${PROCESS}?tab=history`, 'text=History', null],
    ['run-admin', 'a_admin', `/platform-services/add-process/runs/${RUN}`, 'text=Waiting', null],
    ['run-assignee', 'a_emp1', `/platform-services/add-process/runs/${RUN}`, 'text=Waiting', async (p) => ({ buttons: await p.locator('main button').allInnerTexts() })],
    ['hub-viewer', 'a_viewer', '/platform-services/add-process', 'text=Process builder', async (p) => ({ newButton: await p.getByRole('button', { name: 'New process' }).count(), rows: await p.locator('table tbody tr').count() })],
    ['hub-no-right', 'a_plain', '/platform-services/add-process', 'text=access', null],
    ['hub-tenant-b', 'b_admin', '/platform-services/add-process', 'text=Process builder', null],
    ['my-tasks-assignee', 'a_emp1', '/module/task-management/my-tasks', 'text=Prepare workstation', async (p) => ({ mentionsStep: /Prepare workstation/.test(await p.locator('body').innerText().catch(() => '')) })],
  ]
  const widths = (process.env.PB_WIDTHS || '1440,390').split(',').map(Number)
  for (const w of widths) {
    for (const [key, who, route, ready, extra] of jobs) {
      const r = await screen(browser, key, who, w, route, ready, extra)
      console.log(`${key}@${w}`, JSON.stringify({ error: r.error, shot: r.shot && r.shot.split('/').pop(), axe: (r.axe || []).map((a) => `${a.id}:${a.impact}:${a.nodes}`), small: r.measure && r.measure.smallCount, hscroll: r.measure && r.measure.horizontalScroll, console: r.problems.console.length, requests: r.problems.requests.slice(0, 3) }))
    }
  }
  await browser.close()
  out.finished = new Date().toISOString()
  L.fs.writeFileSync(L.path.join(__dirname, 'results-pass1-screens.json'), JSON.stringify(out, null, 2))
})().catch((e) => { console.error(e); process.exit(1) })
