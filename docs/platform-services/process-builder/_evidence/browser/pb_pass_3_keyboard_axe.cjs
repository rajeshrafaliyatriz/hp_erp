/* Phase 5, pass 3: the keyboard and the machine checks (15 Dec 2026). Real Chromium, real front end, real back end, sentinel organisation 99401, sentinel administrator.
 *
 *   K1  the hub by keyboard alone: Tab order reaches "New process", Enter opens the sheet, focus is INSIDE it, Escape closes it and focus comes back to the button
 *   K2  the New process sheet by keyboard alone: a name, the "Where it belongs" chips by arrow keys, "Create and edit steps" reachable without the mouse
 *   K3  the workspace by keyboard alone: a step opens with Enter, the drawer holds focus, Escape closes it, the up/down buttons move a step, Save is reachable
 *   K4  every focused control shows a visible focus indicator (outline or ring), and no screen traps the keyboard
 *   A1  axe-core (WCAG 2.2 A and AA rules) on every main state at 1440 and 390: hub, New process sheet, workspace Steps / Map / Runs / History, a step drawer, the Publish dialog, the run page
 *   A2  the page's own measurements: horizontal scroll at 390, controls under 40 px (a finding when the control is primary, a note otherwise)
 *
 * It only READS and opens dialogs (it never presses Create, Save, Publish or Start), so it can run against the process and run the journeys left behind.
 *
 *   node pb_pass_3_keyboard_axe.cjs        results: results-pass3-keyboard-axe.json, screenshots D:/dev/pb-browser-2026-12-15/a11y-*.png
 */
const L = require('./pb_browser_lib.cjs')

const prior = JSON.parse(L.fs.readFileSync(L.path.join(__dirname, 'results-pass2-journeys.json'), 'utf-8'))
const processId = prior.processId
const runId = prior.runId
const out = { started: new Date().toISOString(), processId, runId, steps: [], keyboard: {}, axe: {}, measure: {} }

const note = (key, ok, detail) => {
  const text = typeof detail === 'string' ? detail : JSON.stringify(detail)
  out.steps.push({ key, ok, detail: (text || '').slice(0, 600) })
  console.log((ok ? 'OK   ' : 'FAIL ') + key + (text ? '  ' + text.slice(0, 260) : ''))
}
const settle = async (page, ms = 1200) => {
  await page.waitForFunction(() => !document.querySelector('[role=status][aria-label^="Loading"]'), null, { timeout: 90000 }).catch(() => {})
  await page.waitForTimeout(ms)
}
/** What has the keyboard focus right now, in words a person would use, and whether it shows a focus indicator. */
const focused = (page) => page.evaluate(() => {
  const el = document.activeElement
  if (!el || el === document.body) return { what: 'nothing', visible: false, inDialog: false }
  const style = getComputedStyle(el)
  const ring = (style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0) || /rgb/.test(style.boxShadow || '')
  const name = (el.getAttribute('aria-label') || el.textContent || el.getAttribute('placeholder') || el.getAttribute('name') || '').trim().replace(/\s+/g, ' ').slice(0, 50)
  return { what: `${el.tagName.toLowerCase()}${el.getAttribute('role') ? '[' + el.getAttribute('role') + ']' : ''} "${name}"`, visible: ring, inDialog: !!el.closest('[role=dialog]') }
})
/** Press Tab up to `max` times until the focused thing matches; returns how many presses it took (or -1) and the path. */
const tabTo = async (page, matcher, max = 60) => {
  const path = []
  for (let i = 1; i <= max; i++) {
    await page.keyboard.press('Tab')
    const f = await focused(page)
    path.push(f)
    if (matcher.test(f.what)) return { presses: i, path }
  }
  return { presses: -1, path }
}
const withAxe = async (page, key, width) => {
  const found = await L.axe(page)
  out.axe[`${key}@${width}`] = found
  const serious = found.filter((v) => ['serious', 'critical'].includes(v.impact))
  note(`A1 axe ${key} at ${width}: no serious or critical violation`, serious.length === 0, found.length === 0 ? 'none' : found.map((v) => `${v.impact} ${v.id} x${v.nodes} (${v.first})`).join('; '))
  out.measure[`${key}@${width}`] = await L.measure(page)
}

;(async () => {
  const browser = await L.launch()

  // ---------- K1-K4 at 1440
  {
    const { page, problems, context } = await L.signedIn(browser, 'a_admin', 1440, 900)
    try {
      await L.open(page, '/platform-services/add-process', 'text=Process builder', 170000)
      await settle(page)
      const hub = await tabTo(page, /New process/)
      out.keyboard.hubTabsToNewProcess = hub
      note('K1 Tab reaches "New process" on the hub within 12 presses', hub.presses > 0 && hub.presses <= 12, `${hub.presses} presses; ${hub.path.map((p) => p.what).join(' > ').slice(0, 300)}`)
      await page.keyboard.press('Enter')
      await page.waitForSelector('[role=dialog]', { timeout: 20000 })
      await page.waitForTimeout(500)
      const inside = await focused(page)
      note('K1 Enter opens the New process sheet and the focus is inside it', inside.inDialog, JSON.stringify(inside))

      // K2: a name, then the chips by arrow keys, then the primary button
      await page.keyboard.type('Keyboard only process')
      const nameFocus = await focused(page)
      note('K2 the first field of the sheet takes typing at once', /input/.test(nameFocus.what), JSON.stringify(nameFocus))
      const reach = await tabTo(page, /Create and edit steps/, 40)
      out.keyboard.sheetTabsToCreate = reach
      note('K2 "Create and edit steps" is reachable by Tab inside the sheet', reach.presses > 0, `${reach.presses} presses`)
      note('K4 every control passed on the way shows a visible focus indicator', reach.path.every((p) => p.visible), JSON.stringify(reach.path.filter((p) => !p.visible).slice(0, 5)))
      note('K4 the sheet keeps the focus inside it (no escape to the page behind)', reach.path.every((p) => p.inDialog), JSON.stringify(reach.path.filter((p) => !p.inDialog).slice(0, 3)))
      await L.shot(page, 'a11y-sheet-focus', 1440)
      await withAxe(page, 'new-process-sheet', 1440)
      await page.keyboard.press('Escape')
      await page.waitForTimeout(800)
      // an unsaved name may ask before it closes: accept it
      await page.getByRole('button', { name: /discard|leave|close without/i }).first().click({ timeout: 1500 }).catch(() => {})
      await page.waitForTimeout(500)
      const back = await focused(page)
      note('K1 closing the sheet puts the focus back on the button that opened it', /New process/.test(back.what), JSON.stringify(back))

      await withAxe(page, 'hub', 1440)

      // K3: the workspace
      await L.open(page, `/platform-services/add-process/${processId}`, 'text=Steps', 170000)
      await settle(page)
      await withAxe(page, 'workspace-steps', 1440)
      const edit = await tabTo(page, /Edit step 2/, 80)
      out.keyboard.workspaceTabsToStep2 = edit
      note('K3 a step is reachable by Tab', edit.presses > 0, `${edit.presses} presses`)
      await page.keyboard.press('Enter')
      await page.waitForSelector('[role=dialog]', { timeout: 20000 })
      await page.waitForTimeout(500)
      const drawer = await focused(page)
      note('K3 Enter opens the step drawer and the focus is inside it', drawer.inDialog, JSON.stringify(drawer))
      await withAxe(page, 'step-drawer', 1440)
      await page.keyboard.press('Escape')
      await page.waitForTimeout(600)
      const closed = await focused(page)
      note('K3 Escape closes the drawer and the focus returns to the step', /Edit step 2/.test(closed.what), JSON.stringify(closed))
      const move = await tabTo(page, /Move step 2 down/, 8)
      note('K3 the move buttons are one or two Tabs from the step', move.presses > 0 && move.presses <= 3, `${move.presses} presses`)

      for (const tab of ['Map', 'Runs', 'History']) {
        await page.getByRole('tab', { name: tab }).click().catch(async () => { await page.getByText(tab, { exact: true }).first().click() })
        await settle(page, 1500)
        await withAxe(page, `workspace-${tab.toLowerCase()}`, 1440)
      }
      await L.open(page, `/platform-services/add-process/${processId}`, 'text=Steps', 170000)
      await settle(page)
      const publish = page.getByRole('button', { name: 'Publish', exact: true })
      if ((await publish.count()) > 0 && (await publish.isEnabled())) {
        await publish.click()
        await page.waitForTimeout(1200)
        if ((await page.locator('[role=dialog]').count()) > 0) await withAxe(page, 'publish-dialog', 1440)
        await page.keyboard.press('Escape')
      }
      if (runId) {
        await L.open(page, `/platform-services/add-process/runs/${runId}`, 'text=Waiting on', 170000).catch(() => {})
        await settle(page)
        await withAxe(page, 'run', 1440)
        const doing = await tabTo(page, /Complete/, 40)
        note('K3 the run page puts "Complete" within reach of the keyboard', doing.presses > 0, `${doing.presses} presses`)
      }
    } catch (error) {
      note('K1-K4 ran to their end without an exception', false, String(error).slice(0, 500))
      await L.shot(page, 'a11y-error', 1440).catch(() => null)
    }
    out.problems1440 = problems
    await context.close()
  }

  // ---------- A1/A2 at 390
  {
    const { page, problems, context } = await L.signedIn(browser, 'a_admin', 390, 844)
    try {
      for (const [key, route, ready] of [
        ['hub', '/platform-services/add-process', 'text=Process builder'],
        ['workspace-steps', `/platform-services/add-process/${processId}`, 'text=Steps'],
        ['run', `/platform-services/add-process/runs/${runId}`, 'text=Waiting on'],
      ]) {
        if (!route.match(/\/(undefined|null)$/)) {
          await L.open(page, route, ready, 170000).catch(() => {})
          await settle(page, 1800)
          await L.shot(page, `a11y-${key}`, 390)
          await withAxe(page, key, 390)
          const m = out.measure[`${key}@390`]
          note(`A2 ${key} at 390 does not scroll sideways`, m && !m.horizontalScroll, m ? `scrollWidth ${m.scrollWidth} / ${m.clientWidth}` : 'no measure')
        }
      }
    } catch (error) {
      note('A1/A2 at 390 ran to their end without an exception', false, String(error).slice(0, 500))
    }
    out.problems390 = problems
    await context.close()
  }

  await browser.close()
  out.finished = new Date().toISOString()
  out.ok = out.steps.filter((s) => s.ok).length
  out.failed = out.steps.filter((s) => !s.ok).length
  L.fs.writeFileSync(L.path.join(__dirname, 'results-pass3-keyboard-axe.json'), JSON.stringify(out, null, 2))
  console.log(`${out.ok} ok, ${out.failed} failed`)
})().catch((e) => { console.error(e); process.exit(1) })
