/* S6: prove Leave custom fields through the real Leave APIs and Apply Leave screen.
 * Setup is API-only and token-scoped: no database row is inserted by this script.
 * The browser result contains statuses, ids and booleans only; bearer credentials
 * stay in the browser context and are never printed or written to the result.
 */
process.env.FS_SHOTS = process.env.FS_SHOTS || 'D:/dev/fs-browser-2026-12-16'
const lib = require('./fs_browser_lib.cjs')

const { fs } = lib
const results = { started: new Date().toISOString(), web: lib.WEB, checks: [], problems: {} }
const check = (name, ok, detail) => {
  results.checks.push({ name, ok: Boolean(ok), detail: detail === undefined ? undefined : String(detail).slice(0, 240) })
  console.log(ok ? '  ok  ' : '  FAIL', name, ok ? '' : (detail === undefined ? '' : '-> ' + String(detail).slice(0, 180)))
}

async function api(page, method, path, body) {
  return page.evaluate(async ({ method, path, body }) => {
    const user = JSON.parse(window.localStorage.getItem('userData') || '{}')
    const response = await fetch('http://127.0.0.1:8000/api' + path, {
      method,
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        ...(user.token ? { Authorization: `Bearer ${user.token}` } : {}),
      },
      body: body === undefined ? undefined : JSON.stringify(body),
    })
    let json = null
    try { json = await response.json() } catch { /* status is enough for a failed setup call */ }
    return { status: response.status, body: json }
  }, { method, path, body })
}

function requireStatus(reply, expected, label) {
  if (reply.status !== expected) throw new Error(`${label} returned HTTP ${reply.status}`)
  return reply.body
}

async function main() {
  const browser = await lib.launch()
  let adminContext, employeeContext
  let employeeProblems = null
  try {
    const session = lib.session()
    const stamp = Date.now()
    const fieldName = `Leave sentinel note ${stamp}`
    const typeName = `FS6 Leave ${stamp}`
    const answer = `Sentinel answer ${stamp}`
    // Use a fresh weekday so a rerun exercises the create path rather than the
    // leave controller's legitimate same-date pending-row update path.
    const date = '2026-12-22'
    const fieldLabel = new RegExp(`^${fieldName.replace(/[.*+?^${}()|[\\]\\]/g, '\\$&')}\\s*\\*?$`)

    // The administrator creates the field, leave type, and entitlement through
    // the same endpoints used by the product's screens.
    const admin = await lib.signedIn(browser, 'a_admin', 1440, 900)
    adminContext = admin.context
    await lib.open(admin.page, '/platform-services/fields-configuration', 'text=Add your own questions to a form', 120000)
    let options = requireStatus(await api(admin.page, 'GET', '/leave/options?year=2026'), 200, 'leave options')
    const employee = options?.data?.employees?.find((row) => String(row.value) === String(session.a_emp.user_id))
    let departmentId = employee?.department_id || options?.data?.departments?.[0]?.value
    check('setup the sentinel employee has a real leave option', Boolean(employee), employee ? 'employee option loaded' : 'employee option missing')
    if (!employee) throw new Error('the real leave options did not expose the sentinel employee')
    if (!departmentId) {
      const department = requireStatus(await api(admin.page, 'POST', '/departments-management', {
        department: `Field settings S6 ${stamp}`,
        code: `FS6-${stamp}`,
      }), 201, 'sentinel department')
      departmentId = Number(department?.data?.id)
      check('setup a department through the real organisation API', Number.isInteger(departmentId) && departmentId > 0, `department id ${departmentId}`)
      if (!(departmentId > 0)) throw new Error('the department API did not return a department id')

      const assigned = requireStatus(await api(admin.page, 'POST', `/departments-management/${departmentId}/employees`, {
        user_ids: [Number(session.a_emp.user_id)],
        remarks: 'Field settings S6 sentinel setup',
      }), 200, 'sentinel employee assignment')
      check('assign the sentinel employee through the real organisation API', assigned?.status === 1 && Number(assigned?.applied) === 1, `applied ${assigned?.applied ?? 'unknown'}`)
      options = requireStatus(await api(admin.page, 'GET', '/leave/options?year=2026'), 200, 'leave options after assignment')
      departmentId = options?.data?.employees?.find((row) => String(row.value) === String(session.a_emp.user_id))?.department_id || departmentId
    }
    check('setup the real API exposes a department for allocation', Boolean(departmentId), departmentId ? 'department loaded' : 'department missing')
    if (!departmentId) throw new Error('the real leave options still did not expose a department')

    const field = requireStatus(await api(admin.page, 'POST', '/platform/field-settings/fields', {
      entity: 'hrms_emp_leaves',
      label: fieldName,
      type: 'text',
      required: true,
      scope: 'org',
    }), 201, 'leave custom field')
    const fieldId = Number(field?.data?.id)
    check('setup the required leave field through the real field-settings API', Number.isInteger(fieldId) && fieldId > 0, `field id ${fieldId}`)
    if (!(fieldId > 0)) throw new Error('the field-settings API did not return a field id')

    const leaveType = requireStatus(await api(admin.page, 'POST', '/leave/leave-types', {
      leave_type: typeName,
      sort_order: 99,
      status: true,
    }), 201, 'leave type')
    const leaveTypeId = Number(leaveType?.data?.id)
    check('setup the leave type through the real Leave API', Number.isInteger(leaveTypeId) && leaveTypeId > 0, `leave type id ${leaveTypeId}`)
    if (!(leaveTypeId > 0)) throw new Error('the leave-type API did not return a leave type id')

    const allocation = requireStatus(await api(admin.page, 'PUT', '/leave/allocations', {
      year: 2026,
      allocations: [{ department_id: Number(departmentId), leave_type_id: leaveTypeId, value: 5 }],
    }), 200, 'leave allocation')
    check('setup the entitlement through the real Leave allocation API', allocation?.status === 1 && Number(allocation?.saved) === 1, `saved ${allocation?.saved ?? 'unknown'}`)
    await adminContext.close()
    adminContext = null

    // Open the real Apply Leave route as the sentinel employee and submit the
    // custom answer in the same request as the host leave record.
    const employeeBrowser = await lib.signedIn(browser, 'a_emp', 1440, 900)
    employeeContext = employeeBrowser.context
    const { page, problems } = employeeBrowser
    employeeProblems = problems
    // The live Next menu route is hrit-solutions; the older handover path does
    // not resolve to this page in the current app shell.
    await page.goto(lib.WEB + '/module/hrit-solutions/leave-management/leave-requests?apply=1', {
      waitUntil: 'domcontentloaded',
      timeout: 120000,
    })
    // `?apply=1` opens the drawer during the initial render. While the drawer
    // is open, the header button is outside the accessible tree, so waiting
    // for that hidden button makes an already-open drawer look absent.
    const dialog = page.locator('[role=dialog]').last()
    await dialog.getByText('Apply Leave', { exact: true }).waitFor({ timeout: 30000 })
    await dialog.getByText(fieldLabel).waitFor({ timeout: 60000 })
    check('the real Apply Leave screen shows the required custom question', await dialog.getByText(fieldLabel).count() === 1)
    const requiredCustomInputs = dialog.locator('section[aria-labelledby] input[aria-required="true"]')
    const requiredCustomCount = await requiredCustomInputs.count()
    check('all required custom questions have a fillable control', requiredCustomCount >= 1, `${requiredCustomCount} required custom input(s)`)

    const combos = dialog.getByRole('combobox')
    await combos.nth(1).click()
    await page.getByRole('option', { name: typeName, exact: true }).click()
    await dialog.locator('#fromDate').click()
    await page.getByRole('button', { name: /December 22nd, 2026/ }).click()
    await dialog.locator('#toDate').click()
    await page.getByRole('button', { name: /December 22nd, 2026/ }).click()
    await dialog.getByLabel(/^Reason\s*\*?$/).fill(`Leave reason ${stamp}`)
    for (let index = 0; index < requiredCustomCount; index += 1) {
      await requiredCustomInputs.nth(index).fill(answer)
    }

    const request = page.waitForResponse((response) => {
      return response.request().method() === 'POST' && /\/api\/leave\/requests$/.test(response.url())
    }, { timeout: 90000 })
    await dialog.getByRole('button', { name: 'Submit Request', exact: true }).click()
    const submitted = await request
    let submittedJson = null
    try { submittedJson = await submitted.json() } catch { /* the status check below remains useful */ }
    const leaveId = Number(submittedJson?.data?.id)
    check('the real controller accepts the Apply Leave submission', [200, 201].includes(submitted.status()) && leaveId > 0, `HTTP ${submitted.status()}`)
    const savedCustomCount = Number(submittedJson?.custom_fields?.saved)
    check('the controller response reports every required custom answer was saved', savedCustomCount === requiredCustomCount, `saved ${submittedJson?.custom_fields?.saved ?? 'unknown'} of ${requiredCustomCount}`)

    const valuesReply = await api(page, 'GET', `/platform/field-settings/values/hrms_emp_leaves/${leaveId}`)
    const savedAnswer = valuesReply.body?.data?.values?.[String(fieldId)]
    check('the custom answer is read back through the real field-values API', valuesReply.status === 200 && savedAnswer === answer, `HTTP ${valuesReply.status}`)

    await dialog.waitFor({ state: 'detached', timeout: 30000 }).catch(() => {})
    await lib.settle(page, 90000)
    const rows = page.locator('table tbody tr')
    const rowTexts = await rows.allInnerTexts()
    check('the list read-back contains the submitted leave row', rowTexts.some((row) => row.includes(typeName) && /Pending/i.test(row)), `${rowTexts.length} visible rows`)

    const readBack = await api(page, 'GET', '/leave/requests?year=2026&per_page=50')
    const listed = readBack.body?.data?.some((row) => Number(row.id) === leaveId && row.leave_type === typeName && row.status === 'pending')
    check('the real request-list API reads the submitted row back', readBack.status === 200 && listed, `HTTP ${readBack.status}`)
    results.problems = { page: problems.page.slice(0, 5), console: problems.console.slice(0, 5), requests: problems.requests.slice(0, 8) }
  } catch (error) {
    // Keep the failure useful without retaining page text, request bodies, or credentials.
    results.problems.fatal = String(error).slice(0, 600)
    if (employeeProblems) {
      results.problems = {
        ...results.problems,
        page: employeeProblems.page.slice(0, 5),
        console: employeeProblems.console.slice(0, 5),
        requests: employeeProblems.requests.slice(0, 8),
        calls: employeeProblems.calls.slice(-12),
      }
    }
    throw error
  } finally {
    if (employeeContext) await employeeContext.close().catch(() => {})
    if (adminContext) await adminContext.close().catch(() => {})
    await browser.close()
    results.finished = new Date().toISOString()
    const failed = results.checks.filter((item) => !item.ok)
    console.log(`\n${results.checks.length - failed.length} of ${results.checks.length} checks ok`)
    if (failed.length) console.log('FAILED:', failed.map((item) => item.name).join(' | '))
    const outFile = `${__dirname}/leave-pass-results.json`
    fs.writeFileSync(outFile, JSON.stringify(results, null, 2))
    console.log('results:', outFile)
  }
}

main().catch((error) => { console.error('FATAL', String(error).slice(0, 600)); process.exitCode = 1 })
