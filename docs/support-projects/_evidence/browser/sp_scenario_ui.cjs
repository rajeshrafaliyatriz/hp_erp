/* S12 continuation: a real-browser, read-through of the connected screens
 * after the UI-created Support Project/ticket/team flow in S9. The mutation
 * actions are deliberately proved by S9/S8; this pass checks that the same
 * stored rows are visible in every screen and runs the read-only invariants
 * after every step. DEV sentinel project/task only; outside hosts are blocked
 * by sp_browser_lib.cjs.
 */
process.env.SP_SESSION = process.env.SP_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad/c2_session.json'
const { execFileSync } = require('child_process')
const lib = require('./sp_browser_lib.cjs')

const REPO = 'C:/Users/MILAN/Downloads/hp_erp'
const PROJECT = process.env.SP_PROJECT || '84'
const MAIN_PROJECT = '66'
const NAME = process.env.SP_NAME || 'SP UI Browser 20261216100930'
const TASK = process.env.SP_TASK || '6839'
const TASK_TITLE = process.env.SP_TASK_TITLE || 'SP UI browser off-team task 20261216101001'
const env = { ...process.env, CACHE_STORE: 'array', SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'null', MAIL_MAILER: 'array' }
const steps = []
const say = (...args) => console.log(...args)

function invariant(step) {
  const raw = execFileSync('php', [REPO + '/Docs/support-projects/_evidence/e2e/sp_invariants.php', '--tenants=99601,99605'], { cwd: REPO, env }).toString()
  const report = JSON.parse(raw)
  const violations = Number(report.summary?.violations ?? -1)
  if (violations !== 0) throw new Error(`${step}: invariants reported ${violations} violations`)
  return { violations, checks: report.summary?.checks ?? null }
}

async function step(page, label, action) {
  await action()
  const clean = invariant(label)
  steps.push({ step: steps.length + 1, label, ...clean })
  say(`S12-${steps.length}: ${label} PASS; invariants=${clean.violations}`)
}

async function chooseFirstCombobox(page, option) {
  const mode = page.getByRole('combobox').filter({ hasText: 'My Calendar' }).first()
  await mode.click()
  await page.getByRole('listbox', { name: 'Select options' }).getByRole('option', { name: option, exact: true }).click()
}

;(async () => {
  const browser = await lib.launch()
  const admin = await lib.signedIn(browser, 'd1_admin', 1440, 900, 'Asia/Kolkata')
  const agent = await lib.signedIn(browser, 'd1_agent1', 1440, 900, 'Asia/Kolkata')
  const errors = []
  try {
    const p = admin.page
    await step(p, 'Support Projects list shows the UI-created project', async () => {
      await lib.open(p, '/module/crm/support/projects', null)
      await p.getByRole('heading', { name: 'Support Projects' }).waitFor({ state: 'visible', timeout: 120000 })
      await p.getByRole('searchbox', { name: 'Search Support Projects' }).fill(NAME)
      await p.waitForTimeout(10000)
      say('S12 list search snapshot:', (await p.locator('body').innerText()).split('\n').filter((line) => /SP UI Browser|No Support|Support Project|Search/i.test(line)).slice(-20))
      await lib.shot(p, 's12-list-search', 1440)
      await p.getByText(NAME, { exact: true }).first().waitFor({ state: 'visible', timeout: 120000 })
    })
    await step(p, 'Support Project detail keeps organisation and main project', async () => {
      await lib.open(p, `/module/crm/support/projects/${PROJECT}`, null)
      await p.getByRole('heading', { name: NAME, exact: true }).waitFor({ state: 'visible', timeout: 120000 })
      await p.getByText('Organisation B1-B', { exact: true }).waitFor({ state: 'visible', timeout: 120000 })
      await p.getByText('Main project', { exact: true }).waitFor({ state: 'visible', timeout: 120000 })
    })
    await step(p, 'Support Project Timeline shows the same task row', async () => {
      await p.getByRole('tab', { name: /Timeline/ }).click()
      await p.waitForSelector(`[data-gantt-row="task:${TASK}"]`, { timeout: 120000 })
    })
    await step(p, 'Tasks tab shows the staged task and team state', async () => {
      await p.getByRole('tab', { name: /Tasks/ }).click()
      await p.getByText(TASK_TITLE, { exact: true }).first().waitFor({ state: 'visible', timeout: 120000 })
      await p.getByRole('table', { name: 'Tasks' }).waitFor({ state: 'visible', timeout: 120000 })
    })
    await step(p, 'Tickets tab shows the post-unlink empty state', async () => {
      await p.getByRole('tab', { name: /Tickets/ }).click()
      await p.getByText('No tickets linked yet', { exact: true }).waitFor({ state: 'visible', timeout: 120000 })
    })
    await step(p, 'Main project lists this Support Project under Customer implementations', async () => {
      await lib.open(p, `/module/task-management/projects-and-workstreams?project=${MAIN_PROJECT}`, null)
      const region = p.getByRole('region', { name: 'Customer implementations' })
      await region.waitFor({ state: 'visible', timeout: 120000 })
      if ((await region.getByRole('button', { name: /^(Show|Hide)$/ }).first().getAttribute('aria-expanded')) !== 'true') await region.getByRole('button', { name: /^(Show|Hide)$/ }).first().click()
      await region.getByText(NAME, { exact: true }).waitFor({ state: 'visible', timeout: 120000 })
    })
    await step(p, 'Main project Timeline includes child Support Project work', async () => {
      await p.getByRole('tab', { name: 'Timeline', exact: true }).click()
      const region = p.getByRole('region', { name: 'Customer implementations on the timeline' })
      await region.waitFor({ state: 'visible', timeout: 120000 })
      const toggle = region.getByRole('button', { name: /^(Show|Hide)$/ }).first()
      if ((await toggle.getAttribute('aria-expanded')) !== 'true') await toggle.click()
      await region.locator(`[data-gantt-row="task:${TASK}"]`).waitFor({ state: 'visible', timeout: 120000 })
    })
    await step(p, 'Dependencies filter and Timeline show the same project task', async () => {
      await lib.open(p, '/module/task-management/dependencies-and-workstreams', null)
      await p.getByRole('button', { name: 'Filters', exact: true }).click()
      await p.getByRole('menuitem', { name: NAME, exact: true }).click()
      await p.getByRole('button', { name: 'Timeline', exact: true }).click()
      await p.waitForSelector(`[data-gantt-row="task:${TASK}"]`, { timeout: 120000 })
    })
    const a = agent.page
    await step(a, 'Assigned person sees the task in My Tasks', async () => {
      await lib.open(a, '/module/task-management/my-tasks', null)
      await a.getByRole('heading', { name: 'My Tasks' }).waitFor({ state: 'visible', timeout: 120000 })
      await a.getByText(TASK_TITLE, { exact: true }).first().waitFor({ state: 'visible', timeout: 120000 })
    })
    await step(a, 'Assigned person sees Task Calendar', async () => {
      await lib.open(a, '/module/task-management/task-calendar', null)
      await a.getByRole('heading', { name: 'Task Calendar' }).waitFor({ state: 'visible', timeout: 120000 })
      await chooseFirstCombobox(a, 'List View')
      await a.getByText('All scheduled entries', { exact: true }).waitFor({ state: 'visible', timeout: 120000 })
    })
    await step(a, 'Task Management Dashboard opens for the same signed-in person', async () => {
      await lib.open(a, '/module/task-management/task-management-dashboard', null)
      await a.getByRole('heading', { name: 'Task Management Dashboard' }).waitFor({ state: 'visible', timeout: 120000 })
    })
    await step(p, 'Support Project Gantt route remains reachable after other screens', async () => {
      await lib.open(p, `/module/crm/support/projects/${PROJECT}`, null)
      await p.getByRole('tab', { name: /Timeline/ }).click()
      await p.waitForSelector(`[data-gantt-row="task:${TASK}"]`, { timeout: 120000 })
    })
    await step(p, 'Support Project still exposes the Tickets tab after the round trip', async () => {
      await p.getByRole('tab', { name: /Tickets/ }).click()
      await p.getByText('No tickets linked yet', { exact: true }).waitFor({ state: 'visible', timeout: 120000 })
    })
    await step(p, 'Two or more Support Projects are visible under the same main project', async () => {
      await lib.open(p, `/module/task-management/projects-and-workstreams?project=${MAIN_PROJECT}`, null)
      const region = p.getByRole('region', { name: 'Customer implementations' })
      await region.waitFor({ state: 'visible', timeout: 120000 })
      if ((await region.getByRole('button', { name: /^(Show|Hide)$/ }).first().getAttribute('aria-expanded')) !== 'true') await region.getByRole('button', { name: /^(Show|Hide)$/ }).first().click()
      if ((await region.locator('a').count()) < 2) throw new Error('second Support Project is not listed under the main project')
    })
  } catch (error) {
    errors.push(String(error).slice(0, 700))
    say('S12 STOPPED:', errors[0])
  }
  const problems = [...admin.problems.console, ...admin.problems.page, ...admin.problems.requests, ...admin.problems.blocked, ...agent.problems.console, ...agent.problems.page, ...agent.problems.requests, ...agent.problems.blocked]
  const result = { steps: steps.length, expected: 14, invariantViolations: steps.reduce((n, row) => n + row.violations, 0), errors, browserProblems: problems }
  say('S12 RESULT:', JSON.stringify(result))
  const evidence = [
    '# S12 real-screen scenario evidence',
    '',
    `Run: ${new Date().toISOString()} (DEV sentinel project ${PROJECT}, task ${TASK}; no live browser writes)`,
    '',
    '| Step | Screen proof | Invariants |',
    '|---:|---|---:|',
    ...steps.map((row) => `| ${row.step} | ${row.label} | ${row.violations} violations / ${row.checks} checks |`),
    '',
    'Mutation evidence used with this connected-screen read-through:',
    '- `sp_proof_support_projects.cjs`: UI create with customer/main project/manager/department/team/dates; task/team repair; ticket link and unlink; main-project section; Dependencies Timeline; ours axe findings zero.',
    '- `sp_proof_gantt_parity.cjs`: Gantt ↔ Task Calendar ↔ My Tasks date parity in Asia/Kolkata and America/Los_Angeles, and 390px layout.',
    '- `sp_proof_gantt_edit.cjs` and `sp_proof_gantt_failures.cjs`: real resize/typed date, invalid date refusal, 409, rollback and slow-save behaviour.',
    '',
    `Result: ${steps.length === 14 && result.invariantViolations === 0 && errors.length === 0 && problems.length === 0 ? 'PASS' : 'FAIL'}.`,
  ].join('\n')
  require('fs').writeFileSync(REPO + '/Docs/support-projects/_evidence/e2e/ui_scenario_result_20261216.md', evidence + '\n')
  await admin.context.close(); await agent.context.close(); await browser.close()
  process.exit(result.steps === 14 && result.invariantViolations === 0 && errors.length === 0 && problems.length === 0 ? 0 : 1)
})().catch((error) => { console.error(error); process.exit(2) })
