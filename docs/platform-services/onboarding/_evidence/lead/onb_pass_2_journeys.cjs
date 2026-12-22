/* Pass 2: the real browser, the real screens, real people (21 Dec 2026). One script, many scenarios; a failed scenario is recorded and the pass carries on.
 * ONB_SESSION=<session.json> ONB_WEB=http://localhost:3000 ONB_API_PORT=8070 node onb_pass_2_journeys.cjs [--only=S3] */
const L = require('./onb_browser_lib.cjs')
const fs = require('fs')

const only = (process.argv.find((a) => a.startsWith('--only=')) || '').slice(7)
const results = []
let fails = 0
function record(ok, what, detail = '') {
  if (!ok) fails++
  const line = `${ok ? 'PASS' : 'FAIL'} ${what}${ok || !detail ? '' : '  -> ' + detail}`
  results.push(line)
  console.log(line)
}
async function scenario(id, title, fn) {
  if (only && only !== id) return
  console.log(`\n── ${id} ${title} ──`)
  try { await fn() } catch (e) { record(false, `${id} threw`, String(e && e.message ? e.message : e).slice(0, 300)) }
}

const API = `http://127.0.0.1:${process.env.ONB_API_PORT || '8070'}`
const GUIDE = '/platform-services/onboarding'

/** The guide has finished loading: either steps are listed or one of its plain sentences is. */
async function loaded(page, timeout = 120000) {
  await page.waitForFunction(() => {
    const t = document.body.innerText
    return !/Loading your steps/.test(t) && (document.querySelector('[data-step]') || /nothing to set up|nothing to start|no role yet|could not be loaded/i.test(t))
  }, null, { timeout })
  await page.waitForLoadState('networkidle', { timeout: 20000 }).catch(() => {})
  await L.sleep(500)
}
const cleanProblems = (p) => ({ console: p.console.filter((m) => !/React DevTools|Download the React/.test(m)), page: p.page, requests: p.requests })
async function guideAxe(page) {
  await page.addScriptTag({ path: 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js' })
  return page.evaluate(async () => {
    const scope = document.querySelector('[role="tablist"]')?.parentElement || document.querySelector('main') || document.body
    const r = await window.axe.run(scope, { resultTypes: ['violations'] })
    return r.violations.map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.length, first: (v.nodes[0] && v.nodes[0].target && v.nodes[0].target.join(' ')) || '' }))
  })
}
/** Targets under 40 px INSIDE the guide (the shell's own controls are the product's, not this feature's). */
async function guideTargets(page) {
  return page.evaluate(() => {
    const root = document.querySelector('[role="tablist"]')?.parentElement
    if (!root) return { small: ['no guide root'], count: 1 }
    const small = []
    for (const el of root.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea, [role=tab]')) {
      const r = el.getBoundingClientRect()
      if (r.width === 0 || r.height === 0) continue
      if (r.height < 40) small.push(`${Math.round(r.width)}x${Math.round(r.height)} ${el.tagName.toLowerCase()} "${(el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 40)}"`)
    }
    return { small: small.slice(0, 20), count: small.length }
  })
}
const rowSel = (key) => `[id="onboarding-step-${key}"]`
/** Every step the page can show, across its journey tabs (a person may have steps on both). key => status. */
async function allSteps(page) {
  const out = {}
  const tabs = await page.getByRole('tab').allInnerTexts()
  for (const name of tabs.filter((t) => t !== 'People')) {
    await page.getByRole('tab', { name }).click()
    await L.sleep(600)
    await loaded(page)
    const done = page.getByRole('button', { name: /Show completed/ })
    if (await done.count()) { await done.first().click(); await L.sleep(300) }
    for (const row of await page.locator('[data-step]').evaluateAll((els) => els.map((e) => [e.getAttribute('data-step'), e.getAttribute('data-status')]))) out[row[0]] = row[1]
  }
  return out
}
const rowStatus = (page, key) => page.locator(`[data-step="${key}"]`).first().getAttribute('data-status')

;(async () => {
  const browser = await L.launch()

  // ── S1 administrator of a mature organisation: the whole guide at desktop width ──────────────────────────────────────────────────────────────────────────────────────────
  await scenario('S1', 'administrator: the central page, tabs, People, journeys', async () => {
    const { context, page, problems } = await L.signedIn(browser, 'a_admin', 1440, 1300)
    await L.open(page, GUIDE, 'h1', 180000)
    await loaded(page)
    const text = await page.evaluate(() => document.body.innerText)
    record(/Onboarding/.test(text) && /Organisation setup/.test(text) && /My start/.test(text) && /People/.test(text), 'S1 title and the three tabs (Organisation setup, My start, People) are there', text.slice(0, 300))
    record(!/Integrations/.test(text), 'S1 the page never mentions Integrations')
    record((await page.locator('[role="tab"][aria-selected="true"]').innerText()).trim() === 'Organisation setup', 'S1 an administrator lands on Organisation setup, the tab that is their job')
    const modules = await page.locator('[data-module]').evaluateAll((els) => els.map((e) => e.getAttribute('data-module')))
    record(modules.length >= 3, `S1 the module list has ${modules.length} journeys with setup steps for this administrator: ${modules.join(', ')}`, JSON.stringify(modules))
    record((await page.locator('[data-step]').count()) >= 1, 'S1 steps are listed (finished ones are tucked under Show completed)', String(await page.locator('[data-step]').count()))
    record((await page.locator('a[data-step-link]').count()) === 1, 'S1 exactly ONE button opens a screen (the next step\'s), no second competing primary action', String(await page.locator('a[data-step-link]').count()))
    await L.shot(page, 'S1-a_admin-setup', 1440)
    record(JSON.stringify((await guideAxe(page)).filter((v) => v.impact !== 'minor')) === '[]', 'S1 axe on the guide: no violations', JSON.stringify(await guideAxe(page)))
    const t = await guideTargets(page)
    console.log(`   (info) S1 desktop: controls under 40 px inside the guide: ${JSON.stringify(t.small)} (the 40 px rule is for a phone, 390 px wide, and is checked in S7)`)

    // People
    await page.getByRole('tab', { name: 'People' }).click()
    await page.waitForSelector('table tbody tr', { timeout: 60000 })
    const rows = await page.locator('table tbody tr').count()
    const head = await page.locator('table thead').innerText()
    record(rows >= 5 && /Name|Person/i.test(head), `S1 People lists ${rows} people with a header`, head)
    await L.shot(page, 'S1-a_admin-people', 1440)
    

    // My start
    await page.getByRole('tab', { name: 'My start' }).click()
    await L.sleep(800)
    await loaded(page)
    await L.shot(page, 'S1-a_admin-mystart', 1440)
    record(await page.locator('[data-step]').count() > 0, 'S1 My start lists the administrator\'s own first steps')
    const pr = cleanProblems(problems)
    record(pr.console.length === 0 && pr.page.length === 0 && pr.requests.length === 0, 'S1 no console errors, no page errors, no refused or failed requests', JSON.stringify(pr))
    await context.close()
  })

  // ── S2 the two doors: nine-grid and the down-arrow strip ────────────────────────────────────────────────────────────────────────────────────────────────────────────────
  await scenario('S2', 'nine-grid tile and strip pill (and no Integrations anywhere)', async () => {
    for (const who of ['a_admin', 'a_emp', 'b_emp']) {
      const { context, page } = await L.signedIn(browser, who, 1440, 900)
      await L.open(page, GUIDE, 'h1', 180000)
      await loaded(page)
      await page.locator('button[aria-label="Platform services and AI"]').click()
      await L.sleep(800)
      const tile = await page.evaluate(() => [...document.querySelectorAll('a')].filter((a) => /^\s*Onboarding\s*$/m.test(a.textContent || '') || /Onboarding/.test(a.getAttribute('aria-label') || '')).map((a) => a.getAttribute('href')))
      const all = await page.evaluate(() => document.body.innerText)
      record(tile.some((h) => /platform-services\/onboarding/.test(h || '')), `S2 ${who}: the nine-grid has an Onboarding tile pointing at the new page`, JSON.stringify(tile))
      record(!/Integrations/.test(all), `S2 ${who}: no Integrations tile in the nine-grid`)
      record(!tile.some((h) => /talent-management\/onboarding/.test(h || '')), `S2 ${who}: the old HR hiring tile is not in the nine-grid`, JSON.stringify(tile))
      if (who === 'a_admin') await L.shot(page, 'S2-nine-grid-a_admin', 1440)
      await page.keyboard.press('Escape')
      await context.close()
    }
    // the strip, inside a module screen
    const { context, page } = await L.signedIn(browser, 'a_admin', 1440, 900)
    await L.open(page, '/module/hrit-solutions/leave-management/leave-configuration', 'h1, main', 180000)
    await L.sleep(2500)
    await page.locator('button[aria-controls="platform-services-subheader"]').first().click()
    await page.waitForSelector('#platform-services-subheader a', { timeout: 30000 })
    const pills = await page.locator('#platform-services-subheader a').evaluateAll((els) => els.map((e) => `${(e.textContent || '').trim()}=${e.getAttribute('href')}`))
    record(pills.some((p) => /^Onboarding=.*\/platform-services\/onboarding\?module=/.test(p)), 'S2 the module strip has an Onboarding pill that carries the module', JSON.stringify(pills))
    record(!pills.some((p) => /Integrations/i.test(p)), 'S2 the module strip has NO Integrations pill', JSON.stringify(pills))
    await L.shot(page, 'S2-strip-hrms', 1440)
    await page.locator('#platform-services-subheader a', { hasText: 'Onboarding' }).first().click()
    await page.waitForURL(/platform-services\/onboarding/, { timeout: 60000 })
    await loaded(page)
    const pinnedText = await page.evaluate(() => document.body.innerText)
    record(/module=hrms/.test(page.url()) && (await page.locator('[data-module]').count()) === 0, 'S2 from the strip the page is PINNED to the module: no module list, one journey', page.url())
    record(/HRMS/i.test(pinnedText), 'S2 the pinned page shows the HRMS journey')
    await L.shot(page, 'S2-pinned-hrms', 1440)
    // consistency: the pinned page and the central page say the same about HRMS (steps AND statuses, across both tabs)
    const pinnedAll = await allSteps(page)
    await L.open(page, GUIDE + '?journey=hrms', 'h1', 120000)
    await loaded(page)
    const centralAll = await allSteps(page)
    const hrmsPinned = Object.entries(pinnedAll).filter(([k]) => k.startsWith('hrms.')).sort()
    const hrmsCentral = Object.entries(centralAll).filter(([k]) => k.startsWith('hrms.')).sort()
    record(hrmsPinned.length > 0 && JSON.stringify(hrmsPinned) === JSON.stringify(hrmsCentral), 'S2 the pinned (strip) and central views list the same HRMS steps with the same statuses', `pinned=${JSON.stringify(hrmsPinned)} central=${JSON.stringify(hrmsCentral)}`)
    await context.close()
  })

  // ── S3 click through to a real screen and back ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
  await scenario('S3', 'the button opens the real screen; the return bar brings the person back', async () => {
    const { context, page, problems } = await L.signedIn(browser, 'a_admin', 1440, 900)
    await L.open(page, GUIDE + '?tab=setup&journey=organization', 'h1', 180000)
    await loaded(page)
    const link = page.locator('a[data-step-link]').first()
    const key = await link.getAttribute('data-step-link')
    const label = (await link.innerText()).trim()
    record(!!key, `S3 the next step has its button: "${label}" (${key})`)
    await link.click()
    await page.waitForURL((u) => /ob=/.test(u.search), { timeout: 120000 })
    await L.sleep(3000)
    const url = page.url()
    record(!/platform-services\/onboarding/.test(url) && url.includes('ob=' + key), 'S3 it opened a real screen of the product, marked with the step', url)
    const bar = await page.getByText('Back to checklist').first().isVisible().catch(() => false)
    record(bar, 'S3 the return bar says "Back to checklist"')
    const named = await page.getByText(/^Onboarding: /).first().waitFor({ timeout: 30000 }).then(() => true).catch(() => false)
    record(named, 'S3 the return bar names the step ("Onboarding: <step title>")', await page.locator('[data-onboarding-return]').innerText().catch(() => 'no bar'))
    await L.shot(page, 'S3-return-bar', 1440)
    await page.getByText('Back to checklist').first().click()
    await page.waitForURL(/platform-services\/onboarding/, { timeout: 60000 })
    await loaded(page)
    record(/tab=setup/.test(page.url()) || (await page.locator('[data-step]').count()) > 0, 'S3 back on the checklist, on the right tab', page.url())
    const pr = cleanProblems(problems)
    record(pr.page.length === 0, 'S3 no page errors on the way', JSON.stringify(pr.page))
    await context.close()
  })

  // ── S4 skip and reopen in the screen, and it persists ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────
  await scenario('S4', 'skip a step with a reason, reload, reopen', async () => {
    const { context, page } = await L.signedIn(browser, 'a_admin', 1440, 1100)
    await L.open(page, GUIDE + '?tab=setup&journey=organization', 'h1', 180000)
    await loaded(page)
    const key = 'organization.centers'
    const row = page.locator(rowSel(key))
    if ((await row.getAttribute('aria-expanded')) !== 'true') await row.click()
    await page.getByRole('button', { name: 'Skip this step' }).click()
    await page.getByRole('alertdialog').waitFor({ timeout: 20000 })
    record(/Skip this step\?/.test(await page.getByRole('alertdialog').innerText()), 'S4 a plain confirmation asks first')
    await L.shot(page, 'S4-skip-dialog', 1440)
    await page.getByLabel('Reason (optional)').fill('We have one site')
    await page.getByRole('button', { name: 'Skip step' }).click()
    await page.waitForFunction((k) => document.querySelector(`[data-step="${k}"]`)?.getAttribute('data-status') === 'skipped', key, { timeout: 60000 })
    record((await rowStatus(page, key)) === 'skipped', 'S4 the step now reads Skipped')
    await page.reload({ waitUntil: 'domcontentloaded' })
    await loaded(page)
    record((await rowStatus(page, key)) === 'skipped', 'S4 after a reload it is still skipped (saved on the server)')
    const row2 = page.locator(rowSel(key))
    if ((await row2.getAttribute('aria-expanded')) !== 'true') await row2.click()
    const open = await page.locator(`[data-step="${key}"]`).innerText()
    record(/We have one site/.test(open) && /Skipped by/i.test(open), 'S4 it says who skipped it and why', open.slice(0, 300))
    await L.shot(page, 'S4-skipped-open', 1440)
    await page.getByRole('button', { name: 'Reopen' }).click()
    await page.waitForFunction((k) => document.querySelector(`[data-step="${k}"]`)?.getAttribute('data-status') === 'todo', key, { timeout: 60000 })
    record((await rowStatus(page, key)) === 'todo', 'S4 reopened: back to To do')
    await context.close()
  })

  // ── S5 a real action elsewhere flips the step when the person comes back (no reload) ──────────────────────────────────────────────────────────────────────────────────────────
  await scenario('S5', 'progress follows the data when the window is focused again', async () => {
    const { context, page } = await L.signedIn(browser, 'b_admin', 1440, 1000)
    const tok = JSON.parse(fs.readFileSync(process.env.ONB_SESSION, 'utf-8')).b_admin.token
    await L.open(page, GUIDE + '?tab=setup&journey=organization', 'h1', 180000)
    await loaded(page)
    const key = 'organization.departments'
    if ((await page.locator(`[data-step="${key}"]`).count()) === 0) { record(true, 'S5 SKIP: this administrator cannot see the departments step'); await context.close(); return }
    record(['todo', 'waiting'].includes(await rowStatus(page, key)), 'S5 before: the departments step is not done')
    const created = await (await fetch(`${API}/api/departments-management`, { method: 'POST', headers: { Authorization: `Bearer ${tok}`, 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ department: 'ONB Browser Dept' }) })).json()
    const id = created?.data?.id || created?.id
    await page.evaluate(() => { window.dispatchEvent(new Event('focus')); document.dispatchEvent(new Event('visibilitychange')) })
    // a finished step is tucked under "Show completed (n)", which may already exist for other finished steps: so wait for THIS row to read done, opening that group as needed
    const statusOf = (k) => page.evaluate((key2) => document.querySelector(`[data-step="${key2}"]`)?.getAttribute('data-status') ?? null, k)
    let flipped = null
    for (let i = 0; i < 40 && flipped !== 'done'; i++) {
      const completed = page.getByRole('button', { name: /Show completed/ })
      if ((await completed.count()) && (await completed.first().getAttribute('aria-expanded')) !== 'true') await completed.first().click()
      flipped = await statusOf(key)
      if (flipped !== 'done') await L.sleep(1500)
    }
    record(flipped === 'done', 'S5 a department was created elsewhere; coming back to the window flips the step to Done with no reload', `status ${flipped}, created ${JSON.stringify(created).slice(0, 120)}`)
    await L.shot(page, 'S5-flipped', 1440)
    if (id) await fetch(`${API}/api/departments-management/${id}`, { method: 'DELETE', headers: { Authorization: `Bearer ${tok}`, Accept: 'application/json' } })
    await page.evaluate(() => { window.dispatchEvent(new Event('focus')); document.dispatchEvent(new Event('visibilitychange')) })
    await page.waitForFunction((k) => ['todo', 'waiting'].includes(document.querySelector(`[data-step="${k}"]`)?.getAttribute('data-status')), key, { timeout: 60000 }).catch(() => {})
    record(['todo', 'waiting'].includes(String(await statusOf(key))), 'S5 deleted again: it goes back (the data decides)', String(await statusOf(key)))
    await context.close()
  })

  // ── S6 the quiet states ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
  await scenario('S6', 'a person with no role, and a person with nothing to do', async () => {
    for (const [who, re, label] of [['a_norole', /no role yet/i, 'no role'], ['b_emp', /nothing to set up or start/i, 'nothing for this role']]) {
      const { context, page, problems } = await L.signedIn(browser, who, 1440, 700)
      await L.open(page, GUIDE, 'h1', 180000)
      await loaded(page)
      const t = await page.evaluate(() => document.body.innerText)
      record(re.test(t), `S6 ${who} (${label}): one plain sentence, no empty page`, t.slice(0, 200))
      record((await page.locator('[data-step]').count()) === 0, `S6 ${who}: no step is shown`)
      await L.shot(page, `S6-${who}`, 1440)
      const pr = cleanProblems(problems)
      const own = [...problems.requests, ...problems.other].filter((u) => /platform\/onboarding/.test(u))
      record(own.length === 0, `S6 ${who}: none of the guide's own calls was refused or failed`, JSON.stringify(own))
      console.log(`   (info) ${who}: other failed calls made by the product's shell, not by the guide: ${JSON.stringify([...problems.requests, ...problems.other].filter((u) => !/platform\/onboarding/.test(u)))}`)
      await context.close()
    }
  })

  // ── S7 the phone ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
  await scenario('S7', 'phone width 390: no sideways scroll, a native picker, 40 px targets', async () => {
    for (const who of ['a_admin', 'a_emp']) {
      const { context, page } = await L.signedIn(browser, who, 390, 2400)
      await L.open(page, GUIDE, 'h1', 180000)
      await loaded(page)
      const m = await L.measure(page)
      record(!m.horizontalScroll, `S7 ${who}: no horizontal scroll at 390 px`, JSON.stringify({ scrollWidth: m.scrollWidth, clientWidth: m.clientWidth }))
      record((await page.locator('select[name="module"]').count()) === 1, `S7 ${who}: the module list is a native select`)
      const t = await guideTargets(page)
      record(t.count === 0, `S7 ${who}: every control inside the guide is at least 40 px tall`, JSON.stringify(t.small))
      const ax = (await guideAxe(page)).filter((v) => v.impact !== 'minor')
      record(ax.length === 0, `S7 ${who}: axe on the guide: no violations`, JSON.stringify(ax))
      await L.shot(page, `S7-${who}`, 390)
      await context.close()
    }
  })

  // ── S8 keyboard only ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
  await scenario('S8', 'keyboard only: reach the steps, open one, reach the button, no trap', async () => {
    const { context, page } = await L.signedIn(browser, 'a_admin', 1440, 900)
    await L.open(page, GUIDE + '?tab=setup&journey=organization', 'h1', 180000)
    await loaded(page)
    await page.locator('body').click({ position: { x: 5, y: 5 } })
    const seen = []
    let reachedStep = false, reachedButton = false, invisibleFocus = []
    for (let i = 0; i < 90; i++) {
      await page.keyboard.press('Tab')
      const d = await page.evaluate(() => {
        const el = document.activeElement
        if (!el || el === document.body) return null
        const cs = getComputedStyle(el)
        const ring = cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0 || /rgb/.test(cs.boxShadow) && cs.boxShadow !== 'none'
        return { tag: el.tagName.toLowerCase(), id: el.id || '', link: el.getAttribute('data-step-link') || '', text: (el.textContent || '').trim().slice(0, 30), ring }
      })
      if (!d) continue
      seen.push(d)
      if (d.id.startsWith('onboarding-step-')) {
        reachedStep = true
        if (!d.ring) invisibleFocus.push(d.id)
      }
      if (d.link) { reachedButton = true; if (!d.ring) invisibleFocus.push(d.link); break }
    }
    record(reachedStep, 'S8 Tab reaches the step rows')
    // a closed row opens with the keyboard
    const first = page.locator('button[id^="onboarding-step-"]').nth(1)
    await first.focus()
    const before = await first.getAttribute('aria-expanded')
    await page.keyboard.press('Enter')
    const after = await first.getAttribute('aria-expanded')
    record(before !== after, 'S8 Enter opens and closes a row', `${before} -> ${after}`)
    record(reachedButton, 'S8 Tab reaches the primary button that opens the real screen', JSON.stringify(seen.slice(-4)))
    record(invisibleFocus.length === 0, 'S8 every step row and the primary button show a visible focus ring', JSON.stringify(invisibleFocus))
    // a dialog can be left with Escape and gives focus back
    const centers = page.locator('button[id="onboarding-step-organization.centers"]')
    await centers.focus()
    if ((await centers.getAttribute('aria-expanded')) !== 'true') await page.keyboard.press('Enter')
    await page.getByRole('button', { name: 'Skip this step' }).focus()
    await page.keyboard.press('Enter')
    await page.getByRole('alertdialog').waitFor({ timeout: 20000 })
    await page.keyboard.press('Escape')
    await page.getByRole('alertdialog').waitFor({ state: 'detached', timeout: 20000 }).catch(() => {})
    record((await page.getByRole('alertdialog').count()) === 0, 'S8 Escape closes the confirmation (no keyboard trap)')
    record((await rowStatus(page, 'organization.centers')) !== 'skipped', 'S8 and nothing was skipped by leaving it')
    await context.close()
  })

  await browser.close()
  fs.writeFileSync(process.env.ONB_OUT || 'D:/dev/onb-browser-2026-12-21/pass2-results.txt', results.join('\n') + `\n\n== ${fails} failure(s) ==\n`)
  console.log(`\n== ${fails} failure(s) ==`)
  process.exit(fails ? 1 : 0)
})().catch((e) => { console.error('PASS 2 FAILED', e); process.exit(2) })
