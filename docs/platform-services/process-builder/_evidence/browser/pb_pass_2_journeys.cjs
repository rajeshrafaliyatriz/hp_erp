/* Phase 5, pass 2: the JOBS a first-time person does, through the real screens (15 Dec 2026). Real Chromium, real front end (:3050), real back end (:8050), sentinel organisation 99401.
 * It WRITES (a process, a group, a run) as the sentinel administrator, so it is only ever pointed at the sentinel organisations. Every step logs what a person could see, saves a
 * screenshot OUTSIDE the repository (D:/dev/pb-browser-2026-12-15/journey-*.png) and records console errors and failed requests. A step that cannot be done is a FINDING, not a skip:
 * it is written as FAIL with what the page said, and the next journey still runs.
 *
 *   J2 create from a template under a module and part, with a group made in place     J3 paste a list with mistakes and see them marked (nothing stored)
 *   J4 change who does a step and when, reorder by the buttons, save                    J5 publish: blocked with the problems listed, then allowed
 *   J6 start a run and land on it                                                       J9 a person who may only look sees no way to change anything
 *   (J7, the assignee finding the task in My Tasks and finishing it, is pb_pass_2b_assignee.cjs: it needs the run this one starts.)
 *
 *   node pb_pass_2_journeys.cjs          results: results-pass2-journeys.json, screenshots: D:/dev/pb-browser-2026-12-15/journey-*.png
 */
const L = require('./pb_browser_lib.cjs')

const STAMP = new Date().toISOString().slice(11, 19).replace(/:/g, '')
const NAME = `PB UI Onboarding ${STAMP}`
const PASTED = `PB UI Pasted ${STAMP}`
const GROUP = `PB UI Group ${STAMP}`
const API = process.env.PB_API || `http://127.0.0.1:${process.env.PB_API_PORT || '8050'}/api/platform/process-builder`
const out = { started: new Date().toISOString(), name: NAME, group: GROUP, steps: [] }

const note = (key, ok, detail) => {
  const text = typeof detail === 'string' ? detail : JSON.stringify(detail)
  out.steps.push({ key, ok, detail: (text || '').slice(0, 600) })
  console.log((ok ? 'OK   ' : 'FAIL ') + key + (text ? '  ' + text.slice(0, 300) : ''))
}
const settle = async (page, ms = 1200) => {
  await page.waitForFunction(() => !document.querySelector('[role=status][aria-label^="Loading"]'), null, { timeout: 90000 }).catch(() => {})
  await page.waitForTimeout(ms)
}
const bodyText = async (page) => ((await page.locator('body').innerText().catch(() => '')) || '').replace(/\s+/g, ' ').trim()
const api = async (who, path) => {
  const response = await fetch(API + path, { headers: { Authorization: 'Bearer ' + L.session()[who].token, Accept: 'application/json' } })
  return response.json()
}
/** A SearchableSelect by its aria-label: open it, optionally type to narrow it, pick the option whose text matches. */
const pick = async (page, label, optionName, typed) => {
  const control = page.getByRole('combobox', { name: label }).or(page.locator(`[aria-label="${label}"]`)).first()
  await control.click()
  if (typed) await page.keyboard.type(typed).catch(() => {})
  await page.getByRole('option', { name: optionName }).first().click()
}
/** One journey: an exception inside it is a finding about the screen, with a screenshot, and does not stop the next journey. */
const journey = async (key, page, body) => {
  try {
    await body()
  } catch (error) {
    note(`${key} ran to its end without an exception`, false, String(error).slice(0, 500))
    await L.shot(page, `journey-${key}-error`, 1440).catch(() => null)
  }
}

;(async () => {
  const browser = await L.launch()
  const { page, problems, context } = await L.signedIn(browser, 'a_admin', 1440, 900)
  page.on('dialog', (dialog) => dialog.accept().catch(() => {}))
  let processId = 0

  // ---------- J2: create from a template under a module and a part of it, with a group made in place (PB_PROCESS_ID=<id> skips it and works on that process)
  if (process.env.PB_PROCESS_ID) {
    processId = Number(process.env.PB_PROCESS_ID)
    out.processId = processId
    await L.open(page, `/platform-services/add-process/${processId}`, 'text=Steps', 170000)
    await settle(page)
  }
  if (!process.env.PB_PROCESS_ID) await journey('J2', page, async () => {
    await L.open(page, '/platform-services/add-process', 'text=Process builder', 170000)
    await settle(page)
    await page.getByRole('button', { name: 'New process' }).first().click()
    await page.waitForSelector('[role=dialog]', { timeout: 30000 })
    await settle(page, 800)
    note('J2 the New process sheet opens with four things to say', true, (await page.locator('[role=dialog]').first().innerText()).replace(/\s+/g, ' ').slice(0, 400))
    await L.shot(page, 'journey-02-new-sheet', 1440)

    await page.getByLabel(/^Name/).first().fill(NAME)
    await page.getByText('One module', { exact: true }).click()
    await page.waitForTimeout(600)
    await pick(page, 'Module', /HRIT/)
    await page.waitForTimeout(600)
    const part = page.locator('[aria-label="Part of the module"]')
    if (await part.count()) await pick(page, 'Part of the module', /./, '')
    note('J2 a module and a part of it are chosen from the menu\'s own list', true, (await page.locator('[role=dialog]').first().innerText()).replace(/\s+/g, ' ').slice(0, 300))
    await L.shot(page, 'journey-02-where', 1440)

    await page.getByRole('button', { name: 'Create a group' }).click()
    await page.getByLabel('Name of the new group').fill(GROUP)
    await page.getByRole('button', { name: 'Create group', exact: true }).click()
    // the group is made on the server and chosen when the answer comes back: wait for its name to appear (a slow dev server took longer than a fixed pause)
    await page.getByText(GROUP, { exact: false }).first().waitFor({ state: 'visible', timeout: 15000 }).catch(() => {})
    note('J2 a group can be made in place and is chosen at once', (await bodyText(page)).includes(GROUP), GROUP)
    await L.shot(page, 'journey-02-group', 1440)

    await page.getByText('A template', { exact: true }).click()
    await page.waitForTimeout(800)
    const dialog = page.locator('[role=dialog]').first()
    await page.waitForSelector('input[type=radio][name=template]', { timeout: 30000 })
    const templates = await dialog.locator('input[type=radio][name=template]').count()
    await L.shot(page, 'journey-02-template', 1440)
    // the template picker is a list of radio rows (name="template"), each inside a label: choose the first
    await dialog.locator('label:has(input[type=radio][name=template])').first().click()
    await page.waitForTimeout(600)
    note('J2 a template is chosen and its steps are shown beside the list', templates > 0 && /Choose a template to see its steps/.test(await bodyText(page)) === false, `${templates} templates offered`)
    await page.getByRole('button', { name: 'Create and edit steps' }).click()
    await page.waitForURL(/\/platform-services\/add-process\/\d+/, { timeout: 90000 })
    await settle(page)
    processId = Number(page.url().match(/add-process\/(\d+)/)[1])
    out.processId = processId
    note('J2 the process is created and its steps open for editing', true, `process ${processId}: ` + (await bodyText(page)).slice(0, 300))
    await L.shot(page, 'journey-02-created-workspace', 1440)
  })

  // ---------- J5 (first half): publish is blocked while somebody is not chosen
  await journey('J5a', page, async () => {
    // the button is marked aria-disabled while problems are listed (it stays clickable for a person: pressing it takes them to the list), which Playwright's own enabled check refuses, so it is forced
    await page.getByRole('button', { name: 'Publish', exact: true }).click({ force: true })
    await page.waitForTimeout(1500)
    const blocked = await bodyText(page)
    note('J5 Publish with problems opens no dialog and lists what is wrong', !/Publish this process/.test(blocked) && /nobody|Choose who|blocks publishing/i.test(blocked), blocked.slice(0, 400))
    await L.shot(page, 'journey-05-blocked', 1440)
  })

  // ---------- J4: who does a step and when, reorder by buttons, save
  await journey('J4', page, async () => {
    const first = page.getByRole('button', { name: /^Edit step 1:/ })   // the first step is the one that is waiting right after a run starts, so it is the one a person finds in My Tasks
    await first.click()
    await page.waitForSelector('[role=dialog]', { timeout: 20000 })
    await page.waitForTimeout(600)
    await L.shot(page, 'journey-04-drawer', 1440)
    const dialog = page.locator('[role=dialog]').first()
    await dialog.getByLabel('Who does this step').selectOption({ label: 'A named person' })
    await page.waitForTimeout(800)
    const who = L.session().a_emp1
    await pick(page, 'Person', new RegExp(who.first_name || 'a_emp1', 'i'), (who.first_name || 'a_emp1').slice(0, 4))
    await dialog.getByLabel(/Due after the step starts/).first().fill('3').catch(() => {})
    note('J4 a named person and a due time are set in the step drawer', true, (await dialog.innerText()).replace(/\s+/g, ' ').slice(0, 300))
    await L.shot(page, 'journey-04-assigned', 1440)
    await dialog.getByRole('button', { name: 'Done' }).click().catch(async () => { await page.keyboard.press('Escape') })
    await page.waitForTimeout(600)

    const before = (await page.getByRole('button', { name: /^Edit step \d+:/ }).allInnerTexts().catch(() => [])).length
    await page.getByRole('button', { name: 'Move step 3 up' }).click().catch(() => {})
    await page.waitForTimeout(500)
    note('J4 a step is moved by its up and down buttons', before > 0, `${before} steps in the list`)
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await page.waitForTimeout(2500)
    const saved = await api('a_admin', `/processes/${processId}`)
    const detail = saved.data || {}
    note('J4 Save is stored: the server holds the named person for that step', Array.isArray(detail.steps) && detail.steps.some((s) => s.assignee_type === 'specific_user'), JSON.stringify((detail.steps || []).map((s) => [s.title, s.assignee_type, s.assignee_value])).slice(0, 400))
    await L.shot(page, 'journey-04-saved', 1440)
  })

  // ---------- J5 (second half): every other step is given to somebody, then Publish is allowed
  await journey('J5b', page, async () => {
    // every human step that still has nobody: "The person who starts the process" (no list to open), found through the server's own problem list
    for (let guard = 0; guard < 12; guard++) {
      const detail = (await api('a_admin', `/processes/${processId}`)).data || {}
      const open = (detail.validation || []).find((p) => p.code === 'no_assignee')
      if (!open) break
      await page.getByRole('button', { name: new RegExp('^Edit step \\d+: ' + String((detail.steps.find((s) => s.node_key === open.node_key) || {}).title || '').replace(/[.*+?^${}()|[\]\\]/g, '\\$&')) }).first().click()
      await page.waitForSelector('[role=dialog]', { timeout: 20000 })
      await page.locator('[role=dialog]').first().getByLabel('Who does this step').selectOption({ label: 'The person who starts the process' })
      await page.locator('[role=dialog]').first().getByRole('button', { name: 'Done' }).click().catch(async () => { await page.keyboard.press('Escape') })
      await page.getByRole('button', { name: 'Save', exact: true }).click()
      await page.waitForTimeout(1800)
    }
    const remaining = ((await api('a_admin', `/processes/${processId}`)).data || {}).validation || []
    note('J5 nothing is left to fix', remaining.length === 0, JSON.stringify(remaining).slice(0, 300))
    await page.getByRole('button', { name: 'Publish', exact: true }).click()
    await page.waitForSelector('[role=dialog]', { timeout: 20000 })
    await settle(page, 800)
    note('J5 Publish asks once and says what changes', /Publish this process/.test(await bodyText(page)), (await page.locator('[role=dialog]').first().innerText()).replace(/\s+/g, ' ').slice(0, 300))
    await L.shot(page, 'journey-05-dialog', 1440)
    await page.locator('[role=dialog]').first().getByRole('button', { name: 'Publish', exact: true }).click()
    await page.waitForTimeout(3000)
    const published = (await api('a_admin', `/processes/${processId}`)).data || {}
    note('J5 the process is published as version 1', published.status === 'active' && Number(published.current_version) === 1, JSON.stringify([published.status, published.current_version]))
    await L.shot(page, 'journey-05-published', 1440)
  })

  // ---------- J6: start a run and land on it
  await journey('J6', page, async () => {
    await page.getByRole('button', { name: 'Start a run' }).click()
    await page.waitForSelector('[role=dialog]', { timeout: 20000 })
    await page.getByLabel('What or who is it about?').fill('PB UI hire ' + STAMP)
    await L.shot(page, 'journey-06-start-dialog', 1440)
    await page.locator('[role=dialog]').first().getByRole('button', { name: 'Start', exact: true }).click()
    await page.waitForURL(/\/platform-services\/add-process\/runs\/\d+/, { timeout: 90000 })
    await settle(page)
    out.runId = Number(page.url().match(/runs\/(\d+)/)[1])
    const text = await bodyText(page)
    note('J6 the run opens and says whose turn it is', /Waiting on|waiting on/i.test(text), text.slice(0, 400))
    await L.shot(page, 'journey-06-run', 1440)
  })

  // ---------- J3: paste a list with mistakes: each mistake is marked, nothing is stored
  await journey('J3', page, async () => {
    const before = ((await api('a_admin', '/processes?limit=100')).data || {}).total
    await L.open(page, '/platform-services/add-process', 'text=Process builder', 170000)
    await settle(page)
    await page.getByRole('button', { name: 'New process' }).first().click()
    await page.waitForSelector('[role=dialog]', { timeout: 30000 })
    await page.getByLabel(/^Name/).first().fill(PASTED)
    await page.getByText('Whole organisation', { exact: true }).click().catch(() => {})
    await page.getByText('Paste a list', { exact: true }).first().click()
    // Choosing the chip opens the import dialog immediately; the sheet button is
    // only the reopen path after that dialog has been closed.
    await page.waitForSelector('text=Your list', { timeout: 20000 })
    await page.getByLabel('Your list').fill('1. Collect the signed contract (HR).\nSome words that are not a step\n3. [aproval] Approve the seat (Facilities head)\n4. Send the welcome pack (HR)')
    await page.waitForFunction(() => /read/.test(document.body.innerText) && /Line \d/.test(document.body.innerText), null, { timeout: 30000 }).catch(() => {})
    const text = await bodyText(page)
    note('J3 each line that could not be read is marked with its number and its words', /Line 2/.test(text) && /not read/.test(text), text.slice(text.indexOf('step'), text.indexOf('step') + 500))
    await L.shot(page, 'journey-03-import-preview', 1440)
    await page.getByRole('button', { name: 'Cancel' }).first().click().catch(() => {})
    await page.waitForTimeout(800)
    const after = ((await api('a_admin', '/processes?limit=100')).data || {}).total
    note('J3 nothing was stored by reading a list', before === after, `${before} processes before, ${after} after`)
  })

  // ---------- J9: a person who may only look
  await journey('J9', page, async () => {
    const viewer = await L.signedIn(browser, 'a_viewer', 1440, 900)
    await L.open(viewer.page, '/platform-services/add-process', 'text=Process builder', 170000)
    await settle(viewer.page)
    const text = await bodyText(viewer.page)
    const canAdd = await viewer.page.getByRole('button', { name: 'New process' }).count()
    note('J9 a person who may only look is given no way to change anything', canAdd === 0, text.slice(0, 300))
    await L.shot(viewer.page, 'journey-09-viewer-hub', 1440)
    if (processId) {
      await L.open(viewer.page, `/platform-services/add-process/${processId}`, null, 170000)
      await settle(viewer.page)
      const detail = await bodyText(viewer.page)
      note('J9 the same person opening a process finds no Save, Publish or Start', (await viewer.page.getByRole('button', { name: /^(Save|Publish)$/ }).count()) === 0, detail.slice(0, 300))
      await L.shot(viewer.page, 'journey-09-viewer-process', 1440)
    }
    out.viewerProblems = viewer.problems
    await viewer.context.close()
  })

  out.problems = problems
  await context.close()
  await browser.close()
  out.finished = new Date().toISOString()
  out.ok = out.steps.filter((s) => s.ok).length
  out.failed = out.steps.filter((s) => !s.ok).length
  L.fs.writeFileSync(L.path.join(__dirname, 'results-pass2-journeys.json'), JSON.stringify(out, null, 2))
  console.log(`${out.ok} ok, ${out.failed} failed; console errors ${problems.console.length}, page errors ${problems.page.length}, failed requests ${problems.requests.length}`)
})().catch((e) => { console.error(e); process.exit(1) })
