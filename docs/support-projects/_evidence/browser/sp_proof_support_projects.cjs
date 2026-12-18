/* S9: real-browser proof of the Support Projects screens, their main-project
 * connection, task-team repair, ticket link/unlink and the Dependencies
 * Timeline. Sentinel tenant 99605 only; every outside host is blocked by the
 * shared browser helper. The project itself is created through the screen.
 */
process.env.SP_SESSION = process.env.SP_SESSION || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/4b06c1db-e640-4a72-a047-1d24d31a517b/scratchpad/c2_session.json'
const { execFileSync } = require('child_process')
const lib = require('./sp_browser_lib.cjs')

const REPO = 'C:/Users/MILAN/Downloads/hp_erp'
const MAIN_PROJECT = '66'
const CUSTOMER = 'Organisation B1-B'
const MANAGER = 'AdminD1 SPTest'
const LEAD = 'LeadD1 SPTest'
const DEPARTMENT = 'Helpdesk'
const TICKET = 'TKT-SPH-B1B'
const NAME = `SP UI Browser ${new Date().toISOString().replace(/[-:TZ.]/g, '').slice(0, 14)}`
const env = { ...process.env, CACHE_STORE: 'array', SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'null', MAIL_MAILER: 'array' }
const stage = (id) => JSON.parse(execFileSync('php', [REPO + '/Docs/support-projects/_evidence/e2e/sp_stage_ui_task.php', String(id)], { cwd: REPO, env }).toString())
const say = (...a) => console.log(...a)

async function choose(page, label, option) {
  await page.getByRole('combobox', { name: label }).click()
  await page.getByRole('listbox', { name: label }).getByRole('option', { name: option, exact: true }).click()
}

async function waitForText(page, text, timeout = 90000) {
  await page.getByText(text, { exact: true }).first().waitFor({ state: 'visible', timeout })
}

async function axeOurs(page, label) {
  const all = await lib.axe(page)
  const ours = all.filter((finding) => ['aria-valid-attr-value', 'color-contrast', 'empty-table-header'].includes(finding.id))
  say(`${label} axe:`, JSON.stringify(all), '| ours:', JSON.stringify(ours))
  return ours.length === 0
}

;(async () => {
  const browser = await lib.launch()
  const { context, page, problems } = await lib.signedIn(browser, 'd1_admin', 1440, 900, 'Asia/Kolkata')
  const result = { list: false, create: false, detail: false, timeline: false, tasks: false, team: false, tickets: false, unlink: false, main: false, mainTimeline: false, dependencies: false, axeList: false, axeDetail: false, axeGantt: false }
  let projectId = null
  let staged = null
  try {
    // List and list accessibility.
    await lib.open(page, '/module/crm/support/projects', null)
    await page.getByRole('heading', { name: 'Support Projects' }).waitFor({ state: 'visible', timeout: 120000 })
    result.list = await page.getByRole('table', { name: 'Support Projects' }).isVisible()
    result.axeList = await axeOurs(page, 'list')
    await lib.shot(page, 's9-list', 1440)

    // Create through the real New Support Project panel.
    await page.getByRole('button', { name: 'New Support Project', exact: true }).first().click()
    await page.getByRole('heading', { name: 'New Support Project' }).waitFor({ state: 'visible', timeout: 30000 })
    await page.locator('input[name="name"]').fill(NAME)
    await page.locator('button[role="combobox"]').first().waitFor({ state: 'visible', timeout: 60000 })
    await page.locator('button[role="combobox"]').first().click()
    await page.getByRole('listbox', { name: 'Organisations' }).getByRole('option', { name: CUSTOMER, exact: true }).click()
    await page.locator('select[name="parent_project_id"]').selectOption(MAIN_PROJECT)
    await choose(page, 'Manager', MANAGER)
    await choose(page, 'Add department', DEPARTMENT)
    await choose(page, 'Add people', MANAGER)
    await choose(page, 'Add people', LEAD)
    await page.locator('input[name="start_date"]').fill('2026-12-20')
    await page.locator('input[name="due_date"]').fill('2027-02-28')
    await page.getByRole('button', { name: 'Create Support Project', exact: true }).click()
    await page.waitForURL(/\/module\/crm\/support\/projects\/\d+/, { timeout: 120000 })
    projectId = page.url().match(/\/projects\/(\d+)/)?.[1] ?? null
    await waitForText(page, NAME)
    result.create = !!projectId && (await page.getByText(NAME, { exact: true }).count()) > 0
    say('CREATE: project', projectId, 'through the panel; customer/main/manager/department/team/dates submitted')
    staged = stage(projectId)
    say('STAGED SENTINEL TASK:', JSON.stringify({ task: staged.task, title: staged.title, assignee: staged.assignee }))
    await page.reload({ waitUntil: 'domcontentloaded' })
    await page.getByRole('heading', { name: NAME, exact: true }).waitFor({ state: 'visible', timeout: 120000 })
    result.detail = (await page.getByText(CUSTOMER, { exact: true }).count()) > 0 && (await page.getByText('Main project', { exact: true }).count()) > 0
    result.axeDetail = await axeOurs(page, 'detail')
    await lib.shot(page, 's9-detail', 1440)

    // Timeline has the staged task after the page reload and uses the same Gantt.
    await page.getByRole('tab', { name: /Timeline/ }).click()
    await page.waitForSelector(`[data-gantt-row="task:${staged.task}"]`, { timeout: 120000 })
    result.timeline = true
    result.axeGantt = await axeOurs(page, 'gantt')
    await lib.shot(page, 's9-gantt', 1440)

    // Tasks: the staged assignee is not in the selected two-person team.
    await page.getByRole('tab', { name: /Tasks/ }).click()
    await waitForText(page, staged.title)
    await waitForText(page, 'Not on the team')
    result.tasks = (await page.getByRole('table', { name: 'Tasks' }).isVisible())
    const addButton = page.getByRole('button', { name: /Add .* to the team/i }).first()
    await addButton.click()
    await page.getByText(/is on the team now\./).first().waitFor({ state: 'visible', timeout: 90000 })
    result.team = (await page.getByText(/is on the team now\./).count()) > 0
    say('TASKS: inline task row and Not on the team repair PASS')

    // Tickets: link the same-customer ticket, then unlink it through the confirmation.
    await page.getByRole('tab', { name: /Tickets/ }).click()
    await waitForText(page, 'No tickets linked yet')
    await page.getByRole('button', { name: 'Link ticket', exact: true }).last().click()
    await page.locator('input[name="ticket-search"]').waitFor({ state: 'visible', timeout: 30000 })
    await lib.shot(page, 's9-ticket-picker', 1440)
    await page.waitForTimeout(5000)
    await page.getByText(TICKET, { exact: true }).first().waitFor({ state: 'visible', timeout: 90000 })
    const ticketOption = page.locator('button').filter({ hasText: TICKET }).first()
    await ticketOption.waitFor({ state: 'visible', timeout: 90000 })
    await ticketOption.click()
    await waitForText(page, TICKET)
    result.tickets = true
    const unlink = page.getByRole('button', { name: `Unlink ${TICKET}`, exact: true })
    await unlink.click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Unlink ticket', exact: true }).click()
    await page.getByText(/is no longer linked to this project\./).first().waitFor({ state: 'visible', timeout: 90000 })
    await waitForText(page, 'No tickets linked yet')
    result.unlink = (await page.getByRole('button', { name: `Unlink ${TICKET}`, exact: true }).count()) === 0
    say('TICKETS: same-customer link and unlink PASS')

    // Main project list/detail: ?project= opens the main project and shows the child.
    await lib.open(page, `/module/task-management/projects-and-workstreams?project=${MAIN_PROJECT}`, null)
    const implementations = page.getByRole('region', { name: 'Customer implementations' })
    await implementations.waitFor({ state: 'visible', timeout: 120000 })
    await implementations.getByRole('button', { name: 'Show', exact: true }).click()
    await waitForText(page, NAME)
    result.main = true
    await lib.shot(page, 's9-main-implementations', 1440)
    await page.getByRole('tab', { name: 'Timeline', exact: true }).click()
    const mainTimeline = page.getByRole('region', { name: 'Customer implementations on the timeline' })
    await mainTimeline.waitFor({ state: 'visible', timeout: 120000 })
    const mainTimelineToggle = mainTimeline.getByRole('button', { name: /^(Show|Hide)$/ }).first()
    if ((await mainTimelineToggle.getAttribute('aria-expanded')) !== 'true') await mainTimelineToggle.click()
    await mainTimeline.locator('[data-gantt-row]').first().waitFor({ state: 'visible', timeout: 120000 })
    result.mainTimeline = true
    await lib.shot(page, 's9-main-timeline', 1440)

    // Dependencies screen: choose the created project in Filters, then Timeline.
    await lib.open(page, '/module/task-management/dependencies-and-workstreams', null)
    await page.getByRole('heading', { name: 'Dependencies & Workstreams' }).waitFor({ state: 'visible', timeout: 120000 })
    await page.getByRole('button', { name: 'Filters', exact: true }).click()
    await page.getByRole('menuitem', { name: NAME, exact: true }).click()
    await page.getByRole('button', { name: 'Timeline', exact: true }).click()
    await page.waitForSelector(`[data-gantt-row="task:${staged.task}"]`, { timeout: 120000 })
    result.dependencies = true
    await lib.shot(page, 's9-dependencies-timeline', 1440)
  } catch (error) {
    say('S9 STOPPED:', String(error).slice(0, 700))
    try { await lib.shot(page, 's9-error', 1440) } catch (e) { /* keep the original error */ }
  }
  say('RESULT:', JSON.stringify(result))
  say('console errors:', JSON.stringify(problems.console.slice(0, 8)))
  say('page errors:', JSON.stringify(problems.page.slice(0, 8)))
  say('failed /api/:', JSON.stringify(problems.requests.slice(0, 8)))
  say('BLOCKED outside hosts:', JSON.stringify(problems.blocked))
  const checks = ['list', 'create', 'detail', 'timeline', 'tasks', 'team', 'tickets', 'unlink', 'main', 'mainTimeline', 'dependencies', 'axeList', 'axeDetail', 'axeGantt']
  const pass = checks.every((key) => result[key]) && problems.console.length === 0 && problems.page.length === 0 && problems.requests.length === 0 && problems.blocked.length === 0
  say(pass ? 'S9: PASS' : 'S9: FAIL')
  await context.close(); await browser.close()
  process.exit(pass ? 0 : 1)
})().catch((error) => { console.error(error); process.exit(2) })
