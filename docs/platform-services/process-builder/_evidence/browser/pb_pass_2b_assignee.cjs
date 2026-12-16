/* Phase 5, pass 2b: J7, the person whose turn it is finds the task in My Tasks and finishes it there; the run moves on by itself, and the other way round (15 Dec 2026).
 * It needs the run that pb_pass_2_journeys.cjs started (results-pass2-journeys.json holds its id and the process name). Real Chromium, real front end, real back end, sentinel organisation
 * 99401, the sentinel employee a_emp1 who was named for the FIRST step. Point it at the same back end that pass 2 used (PB_API_PORT=8051 is the one with linked tasks ON, where the chip
 * "Process: ..." is drawn on the task).
 *
 *   J7  My Tasks shows the step as a task (with its process, when links are on) -> its panel -> status "Completed" with a remark -> the run shows the step done and the next one waiting
 *   J7b the other way round: the person who started the run completes the NEXT step on the run page, and the task is Completed (read from the API)
 *
 *   PB_API_PORT=8051 node pb_pass_2b_assignee.cjs
 */
const L = require('./pb_browser_lib.cjs')

const prior = JSON.parse(L.fs.readFileSync(L.path.join(__dirname, 'results-pass2-journeys.json'), 'utf-8'))
const PORT = process.env.PB_API_PORT || '8050'
const API = process.env.PB_API || `http://127.0.0.1:${PORT}/api/platform/process-builder`
const out = { started: new Date().toISOString(), runId: prior.runId, process: prior.name, port: PORT, steps: [] }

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
const api = async (who, path) => (await fetch(API + path, { headers: { Authorization: 'Bearer ' + L.session()[who].token, Accept: 'application/json' } })).json()
const runOf = async () => (await api('a_admin', `/runs/${prior.runId}`)).data || {}
const nowStep = (run) => (run.steps || []).find((s) => s.state === 'now') || null

;(async () => {
  if (!prior.runId) throw new Error('no run to work on: run pb_pass_2_journeys.cjs first')
  const browser = await L.launch()

  // ---------------- J7: the person whose turn it is, in My Tasks
  const emp = await L.signedIn(browser, 'a_emp1', 1440, 900)
  emp.page.on('dialog', (dialog) => dialog.accept().catch(() => {}))
  let step1 = null
  try {
    const before = await runOf()
    step1 = nowStep(before)
    note('J7 the run is waiting on the named person: one step is current and it is hers', !!step1 && Number(step1.assignee_user_id) === Number(L.session().a_emp1.user_id), JSON.stringify(step1 && [step1.title, step1.state, step1.assignee_label]))
    note('J7 only that step has a task so far (the others are not given out yet)', (before.steps || []).filter((s) => s.task).length === 1, JSON.stringify((before.steps || []).map((s) => [s.title, s.state, !!s.task])))

    const title = (step1 || {}).title || ''
    await L.open(emp.page, '/module/task-management/my-tasks', null, 170000)
    // wait for the step's own title: the words "My Tasks" are also in the sidebar, where they are never visible
    await emp.page.getByText(title, { exact: false }).first().waitFor({ state: 'visible', timeout: 170000 })
    await settle(emp.page, 1500)
    const row = emp.page.getByText(title, { exact: false }).first()
    note('J7 the step is in My Tasks as a task of its own', (await row.count()) > 0, title)
    const listText = await bodyText(emp.page)
    note('J7 the task says which process it comes from (the chip is drawn when linked tasks are on)', PORT === '8050' ? true : /Process/.test(listText), PORT === '8050' ? 'linked tasks are OFF on this server: no chip is expected' : listText.slice(0, 260))
    await L.shot(emp.page, 'journey-07-my-tasks', 1440)

    await row.click()
    await emp.page.waitForTimeout(2000)
    await L.shot(emp.page, 'journey-07-task-panel', 1440)
    // the status is a chip in the panel's header: click it, take "Completed", say why, confirm
    await emp.page.getByRole('button', { name: /pending|in progress|in-progress/i }).first().click()
    await emp.page.waitForTimeout(700)
    await emp.page.getByRole('radio', { name: /completed/i }).first().check({ force: true }).catch(async () => { await emp.page.getByText('Completed', { exact: true }).first().click() })
    await emp.page.getByRole('textbox').last().fill('Done through the Process builder journey')
    await L.shot(emp.page, 'journey-07-status-menu', 1440)
    await emp.page.getByRole('button', { name: /^(save|update|confirm|mark)/i }).last().click()
    await emp.page.waitForTimeout(3500)

    const after = await runOf()
    const moved = (after.steps || []).find((s) => s.title === title)
    note('J7 finishing the task in My Tasks finishes the step in the run', !!moved && moved.state === 'done', JSON.stringify(moved && [moved.title, moved.state, moved.completed_by_name]))
    const next = nowStep(after)
    note('J7 and the run has moved on: the next step is current', !!next && next.title !== title, JSON.stringify(next && [next.title, next.state, next.assignee_label, !!next.task]))
    out.afterJ7 = after
  } catch (error) {
    note('J7 ran to its end without an exception', false, String(error).slice(0, 500))
    await L.shot(emp.page, 'journey-07-error', 1440).catch(() => null)
  }
  out.empProblems = emp.problems
  await emp.context.close()

  // ---------------- J7b: the run's own page, as the person who started it, completes what is waiting now
  const admin = await L.signedIn(browser, 'a_admin', 1440, 900)
  admin.page.on('dialog', (dialog) => dialog.accept().catch(() => {}))
  try {
    const waiting = nowStep(await runOf())
    await L.open(admin.page, `/platform-services/add-process/runs/${prior.runId}`, 'text=Waiting on', 170000).catch(() => {})
    await settle(admin.page, 1800)
    await L.shot(admin.page, 'journey-07b-run-before', 1440)
    const complete = admin.page.getByRole('button', { name: /^Complete/ }).first()
    note('J7b the run page offers Complete for the step that is waiting', (await complete.count()) > 0, JSON.stringify(waiting && [waiting.title, waiting.step_type]))
    if ((await complete.count()) > 0) {
      await complete.click()
      await admin.page.waitForSelector('[role=dialog]', { timeout: 20000 })
      await admin.page.waitForTimeout(800)
      // completing a step that is somebody else's asks WHY (the override is kept with the step); an approval or a decision asks for its way out first
      const why = admin.page.locator('[role=dialog]').getByLabel(/Why are you completing it for them/)
      if ((await why.count()) > 0) await why.fill('Completed on their behalf during the browser check')
      // an approval or a decision asks for its way out first: choose the first one
      const outcome = admin.page.locator('[role=dialog]').getByRole('radio').first()
      if ((await outcome.count()) > 0) await outcome.check({ force: true }).catch(async () => { await admin.page.locator('[role=dialog] label').first().click() })
      await L.shot(admin.page, 'journey-07b-complete-dialog', 1440)
      await admin.page.locator('[role=dialog]').getByRole('button', { name: /^Complete/ }).last().click()
      await admin.page.waitForTimeout(3500)
    }
    const end = await runOf()
    const done = (end.steps || []).find((s) => waiting && s.title === waiting.title)
    note('J7b after Complete on the run page that step is done', !!done && done.state === 'done', JSON.stringify(done && [done.title, done.state, done.task && done.task.status]))
    if (done && done.task) note('J7b and its task is Completed in Task Management', String(done.task.status).toUpperCase() === 'COMPLETED', JSON.stringify(done.task))
    await L.shot(admin.page, 'journey-07b-run-after', 1440)
    out.afterJ7b = end
  } catch (error) {
    note('J7b ran to its end without an exception', false, String(error).slice(0, 500))
    await L.shot(admin.page, 'journey-07b-error', 1440).catch(() => null)
  }
  out.adminProblems = admin.problems
  await admin.context.close()
  await browser.close()
  out.finished = new Date().toISOString()
  out.ok = out.steps.filter((s) => s.ok).length
  out.failed = out.steps.filter((s) => !s.ok).length
  L.fs.writeFileSync(L.path.join(__dirname, 'results-pass2b-assignee.json'), JSON.stringify(out, null, 2))
  console.log(`${out.ok} ok, ${out.failed} failed; employee console ${out.empProblems.console.length}, requests ${out.empProblems.requests.length}; admin console ${out.adminProblems.console.length}, requests ${out.adminProblems.requests.length}`)
})().catch((e) => { console.error(e); process.exit(1) })
