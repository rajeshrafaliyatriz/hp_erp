/* THE DIRECTORY PASS (15 Dec 2026): custom fields as COLUMNS, FILTERS and DOWNLOAD COLUMNS of the Employee Directory, through the real screen in real Chromium, as real sentinel people with real
 * tokens. Nothing is inserted by hand and no source is changed for a demonstration: the fields and the answers are made through the real Field settings API (the same calls the editor and the
 * Edit Employee form make), then everything is judged on the screen and in the downloaded file.
 *
 *   1. Set-up through the API as organisation A's administrator and HR person: "Employee Identification" (short text, from the earlier pass), "Blood group" (pick one), "Has a vehicle" (yes / no),
 *      answers for three of A's people.
 *   2. HR of A opens the Directory: the first three custom fields are columns with the right answers; the rest are not.
 *   3. The filters: typing narrows the list (one request, after a pause), a choice narrows it, both narrow it, Clear brings everybody back.
 *   4. Export: the file has a column for EVERY custom field, a choice as its label, a date as `2026-..`.
 *   5. 390 px: the filter row wraps, no horizontal scroll, controls are reachable; axe has nothing serious in the filter row.
 *   6. An ordinary employee of A is offered no columns and no filters, and a filter typed into the address is refused with one plain sentence; B's administrator has none of A's fields and cannot use
 *      A's field ids; text typed as SQL is only a value.
 *
 *   node Docs/platform-services/field-settings/_evidence/browser/fs_directory_pass.cjs            all steps
 *   STEPS=1,3 node ...                                                                             only those steps
 */
const lib = require('./fs_browser_lib.cjs')
const { fs } = lib

const only = process.env.STEPS ? process.env.STEPS.split(',').map((s) => s.trim()) : null
const results = { started: new Date().toISOString(), web: lib.WEB, checks: [], steps: [], problems: {} }
const run = (n) => !only || only.includes(String(n))
const check = (name, ok, detail) => { results.checks.push({ name, ok: Boolean(ok), detail: detail === undefined ? undefined : String(detail).slice(0, 300) }); console.log(ok ? '  ok  ' : '  FAIL', name, ok ? '' : (detail === undefined ? '' : String(detail).slice(0, 300))) }
const say = (m) => { results.steps.push(m); console.log('\n#', m) }
const DIRECTORY = ['/module/organizational-management/user-management/employee-directory', '/organization/employees']
const API = process.env.FS_API || 'http://127.0.0.1:8060'
const FS = '/api/platform/field-settings'

async function api(who, method, p, body) {
  const person = lib.session()[who]
  const res = await fetch(API + p, { method, headers: { Authorization: `Bearer ${person.token}`, Accept: 'application/json', 'Content-Type': 'application/json' }, body: body ? JSON.stringify(body) : undefined })
  const raw = await res.text()
  let json = null
  try { json = JSON.parse(raw) } catch { /* not json */ }
  return { status: res.status, json, raw }
}

const data = (r) => (r.json && (r.json.data ?? null)) || null

async function ensureField(label, input) {
  const have = (data(await api('a_hr', 'GET', `${FS}/resolve/tbluser/list`)) || {}).fields || []
  const found = have.find((f) => f.label === label)
  if (found) return found.id
  const made = await api('a_admin', 'POST', `${FS}/fields`, { entity: 'tbluser', label, ...input })
  if (made.status !== 201) throw new Error(`could not make "${label}": ${made.status} ${made.raw.slice(0, 200)}`)
  return data(made).id
}

async function openDirectory(page) {
  for (const route of DIRECTORY) {
    try { await lib.open(page, route, 'button:has-text("Add Employee")', 120000); return true } catch { /* try the next address */ }
  }
  return false
}

const rowsOf = (page) => page.locator('table tbody tr')
const headers = async (page) => (await page.locator('table thead th').allInnerTexts()).map((t) => t.trim().toLowerCase()).filter(Boolean)   // the table draws them in capitals
const has = (list, label) => list.includes(label.toLowerCase())
const rowText = async (page, name) => (await rowsOf(page).filter({ hasText: name }).first().innerText().catch(() => '')).replace(/\s+/g, ' ')

/** Waits for the list request that carries a custom-field condition and for the screen to settle after it. */
async function afterFilterRequest(page, act) {
  const waiting = page.waitForResponse((r) => /employees-management(\?|$)/.test(r.url()) && r.url().includes('cf%5B') && r.request().method() === 'GET', { timeout: 30000 }).catch(() => null)
  await act()
  const response = await waiting
  await lib.settle(page, 30000)
  return response
}

async function main() {
  const browser = await lib.launch()
  const ids = {}
  const people = lib.session()
  try {
    // ───────────────────────────────────────────────────────────────── 1
    if (run(1)) {
      say('1. Set-up through the real API: three fields and answers for three people of organisation A')
      ids.badge = await ensureField('Employee Identification', { type: 'text' })
      ids.blood = await ensureField('Blood group', { type: 'dropdown', options: [{ label: 'A+' }, { label: 'B+' }, { label: 'O+' }] })   // an earlier pass may have made it with its own choices: use what it has
      ids.vehicle = await ensureField('Has a vehicle', { type: 'yesno' })
      ids.passport = await ensureField('Passport expiry', { type: 'date' })
      check('the four fields exist', Object.values(ids).every((id) => Number(id) > 0), JSON.stringify(ids))
      const bloodField = (((data(await api('a_hr', 'GET', `${FS}/resolve/tbluser/list`)) || {}).fields) || []).find((f) => f.id === ids.blood) || { options: [] }
      const bloodChoices = bloodField.options
      check('the blood group field has at least three choices to tell people apart', bloodChoices.length >= 3, JSON.stringify(bloodChoices))
      ids.bloodChoices = bloodChoices.slice(0, 3)
      const who = [['a_admin', 'EMP-0044', bloodChoices[0], 'yes', '2026-04-01'], ['a_hr', 'EMP-0100', bloodChoices[1], 'no', '2027-01-31'], ['a_emp', 'EMP-0101', bloodChoices[2], 'yes', null]]
      for (const [key, badge, blood, vehicle, passport] of who) {
        const values = { [ids.badge]: badge, [ids.blood]: blood.value, [ids.vehicle]: vehicle }
        if (passport) values[ids.passport] = passport
        const saved = await api('a_hr', 'POST', `${FS}/values/tbluser/${people[key].user_id}`, { values })
        const reply = data(saved) || {}
        check(`answers saved for ${key}, none refused`, saved.status === 200 && Object.keys(reply.invalid || {}).length === 0 && (reply.ignored || []).length === 0, saved.raw.slice(0, 240))   // `saved` counts only what CHANGED, so a run again saves nothing: judged by what was refused instead
      }
      fs.writeFileSync(lib.path.join(lib.SHOTS, 'directory-pass-ids.json'), JSON.stringify(ids))
    } else if (fs.existsSync(lib.path.join(lib.SHOTS, 'directory-pass-ids.json'))) {
      Object.assign(ids, JSON.parse(fs.readFileSync(lib.path.join(lib.SHOTS, 'directory-pass-ids.json'), 'utf-8')))
    }

    const listed = (data(await api('a_hr', 'GET', `${FS}/resolve/tbluser/list`)) || {})
    const order = (listed.fields || []).map((f) => f.label)
    const shown = order.slice(0, 3)
    const hiddenFromTable = order.slice(3)
    check('HR is told it may see everybody (can_view_all)', listed.can_view_all === true, JSON.stringify(Object.keys(listed)))
    console.log('  fields in order:', JSON.stringify(order))

    // ───────────────────────────────────────────────────────────────── 2
    if (run(2)) {
      say('2. HR of A opens the Directory: the first three custom fields are columns')
      const { page, problems } = await lib.signedIn(browser, 'a_hr', 1440, 900)
      check('the Directory opened', await openDirectory(page))
      await page.waitForSelector('table tbody tr', { timeout: 60000 })
      await lib.sleep(2500)   // the answers arrive a moment after the list
      await lib.settle(page, 30000)
      const heads = await headers(page)
      console.log('  table headers:', JSON.stringify(heads))
      for (const label of shown) check(`a column for "${label}"`, has(heads, label), JSON.stringify(heads))
      for (const label of hiddenFromTable) check(`no column for "${label}" (only the first three are columns)`, !has(heads, label), JSON.stringify(heads))
      check('the built-in columns are still there', ['Employee', 'Center', 'Department', 'Job Role', 'Status'].every((h) => heads.some((x) => x.toLowerCase() === h.toLowerCase())), JSON.stringify(heads))
      const admin = await rowText(page, people.a_admin.first_name)
      console.log('  a_admin row:', admin)
      if (shown.includes('Employee Identification')) check('the answer is in the row', admin.includes('EMP-0044'), admin)
      if (shown.includes('Blood group')) check('a choice reads as its label', admin.includes(ids.bloodChoices[0].label), `${ids.bloodChoices[0].label} in: ${admin}`)
      await lib.shot(page, 'directory-columns', 1440)
      results.problems.step2 = { console: problems.console.slice(0, 6), requests: problems.requests.slice(0, 6) }
      check('no failed API call on the Directory', problems.requests.length === 0, problems.requests.slice(0, 4).join(' | '))
      await page.context().close()
    }

    // ───────────────────────────────────────────────────────────────── 3
    if (run(3)) {
      say('3. The filters narrow the list, one request after a pause, and Clear brings everybody back')
      const { page, problems } = await lib.signedIn(browser, 'a_hr', 1440, 900)
      await openDirectory(page)
      await page.waitForSelector('table tbody tr', { timeout: 60000 })
      await lib.sleep(2000)
      await lib.settle(page, 30000)
      const group = page.getByRole('group', { name: 'Custom field filters' })
      check('the custom filter row is there', await group.count() === 1)
      const total = await rowsOf(page).count()
      console.log('  rows before filtering:', total)
      await lib.shot(page, 'directory-filters-row', 1440)

      const requests = []
      page.on('request', (r) => { if (/employees-management(\?|$)/.test(r.url()) && r.url().includes('cf%5B')) requests.push(decodeURIComponent(r.url()).replace(/token=[^&]+/, 'token=***')) })

      // typing: one request for a word, after a pause
      const idBox = group.getByLabel('Employee Identification')
      await afterFilterRequest(page, async () => { await idBox.pressSequentially('EMP-01', { delay: 60 }) })
      check('one request for the whole word, not one per letter', requests.length === 1, JSON.stringify(requests))
      check('the request names the field by its id and carries the value', requests[0] && requests[0].includes(`cf[${ids.badge}]=EMP-01`), requests[0])
      const afterText = await rowsOf(page).count()
      const names = (await rowsOf(page).allInnerTexts()).join(' | ').replace(/\s+/g, ' ')
      check('only the two people whose number starts EMP-01 are listed', afterText === 2 && names.includes(people.a_hr.first_name) && names.includes(people.a_emp.first_name) && !names.includes(people.a_admin.first_name), `${afterText} rows: ${names.slice(0, 200)}`)
      const heading = (await page.getByText(/matching member/).first().innerText().catch(() => '')).replace(/\s+/g, ' ')
      check('the heading says how many match', /2 matching members/.test(heading), heading)
      await lib.shot(page, 'directory-filter-typed', 1440)

      // a choice: the house list
      await afterFilterRequest(page, async () => {
        await group.getByRole('combobox', { name: 'Blood group' }).click()
        await page.getByRole('option', { name: ids.bloodChoices[2].label, exact: true }).click()
      })
      const oOnly = (await rowsOf(page).allInnerTexts()).join(' | ').replace(/\s+/g, ' ')
      check('both together: the one person who is EMP-01.. and has the third blood group', (await rowsOf(page).count()) === 1 && oOnly.includes(people.a_emp.first_name), oOnly.slice(0, 200))
      await lib.shot(page, 'directory-filter-both', 1440)

      // clear
      const clear = page.getByRole('button', { name: /^Clear (this filter|these \d+ filters)$/ })
      check('Clear offers to clear both filters', (await clear.innerText().catch(() => '')).includes('these 2 filters'), await clear.innerText().catch(() => 'no button'))
      await clear.click()
      await lib.settle(page, 30000)
      await lib.sleep(1200)
      check('everybody is back', (await rowsOf(page).count()) === total, `${await rowsOf(page).count()} of ${total}`)
      check('the typed box is empty again', (await idBox.inputValue()) === '', await idBox.inputValue())
      results.problems.step3 = { console: problems.console.slice(0, 6), requests: problems.requests.slice(0, 6) }
      check('no failed API call while filtering', problems.requests.length === 0, problems.requests.slice(0, 4).join(' | '))
      await page.context().close()
    }

    // ───────────────────────────────────────────────────────────────── 4
    if (run(4)) {
      say('4. Export: a column for every custom field, read from the downloaded file')
      const { page } = await lib.signedIn(browser, 'a_hr', 1440, 900)
      await openDirectory(page)
      await page.waitForSelector('table tbody tr', { timeout: 60000 })
      await lib.sleep(2500)
      await lib.settle(page, 30000)
      const [download] = await Promise.all([page.waitForEvent('download', { timeout: 30000 }), page.getByRole('button', { name: /^Export$/ }).first().click()])
      const file = lib.path.join(lib.SHOTS, 'directory-export.csv')
      await download.saveAs(file)
      const csv = fs.readFileSync(file, 'utf-8')
      const lines = csv.split(/\r?\n/).filter(Boolean)
      console.log('  header:', lines[0])
      for (const label of order) check(`the file has a column "${label}"`, lines[0].includes(`"${label}"`), lines[0])
      const mine = lines.find((l) => l.includes(people.a_admin.first_name)) || ''
      console.log('  a_admin line:', mine)
      check('the answers are in the line (number, choice as its label)', mine.includes('"EMP-0044"') && mine.includes(`"${ids.bloodChoices[0].label}"`), mine)
      if (order.includes('Passport expiry')) check('a date is written as stored, so a spreadsheet can sort it', mine.includes('"2026-04-01"'), mine)
      if (order.includes('Has a vehicle')) check('yes / no is written as Yes', mine.includes('"Yes"'), mine)
      await page.context().close()
    }

    // ───────────────────────────────────────────────────────────────── 5
    if (run(5)) {
      say('5. A phone-sized screen: the filter row wraps, nothing scrolls sideways, axe has nothing serious in the row')
      const { page } = await lib.signedIn(browser, 'a_hr', 390, 844)
      await openDirectory(page)
      await page.waitForSelector('table tbody tr, [role=group]', { timeout: 60000 })
      await lib.sleep(2500)
      await lib.settle(page, 30000)
      const group = page.getByRole('group', { name: 'Custom field filters' })
      check('the filter row is there on a phone', await group.count() === 1)
      await group.scrollIntoViewIfNeeded().catch(() => {})
      await lib.shot(page, 'directory-filters-row', 390)
      const m = await lib.measure(page)
      check('the page does not scroll sideways', m.horizontalScroll === false, JSON.stringify(m).slice(0, 200))
      const small = m.smallTargets24.filter((t) => /Employee Identification|Blood group|Has a vehicle|Passport expiry|Clear/.test(t))
      check('the filter controls are at least 24 px', small.length === 0, small.join(' | '))
      const box = await group.boundingBox()
      check('the filter row fits the screen', box && box.x >= 0 && box.x + box.width <= 391, JSON.stringify(box))
      const violations = await lib.axe(page)
      const serious = violations.filter((v) => (v.impact === 'serious' || v.impact === 'critical'))
      console.log('  axe (all, serious+critical):', JSON.stringify(serious.map((v) => `${v.id}:${v.first}`)).slice(0, 400))
      check('axe: nothing serious or critical inside the custom filter row', !serious.some((v) => /Custom field filters|\[role="group"\]/.test(v.first)), JSON.stringify(serious.map((v) => `${v.id}:${v.first}`)).slice(0, 300))
      await page.context().close()
    }

    // ───────────────────────────────────────────────────────────────── 6
    if (run(6)) {
      say('6. Who is NOT offered it, and what the server refuses')
      const own = await api('a_emp', 'GET', `${FS}/resolve/tbluser/list`)
      check('an ordinary employee is told they may not see everybody', (data(own) || {}).can_view_all === false, own.raw.slice(0, 200))
      const filterFields = await api('a_emp', 'GET', `${FS}/resolve/tbluser/filter`)
      check('...and is offered no filter', Array.isArray((data(filterFields) || {}).fields) && data(filterFields).fields.length === 0, filterFields.raw.slice(0, 200))
      const asked = await api('a_emp', 'GET', `/api/employees-management?cf%5B${ids.badge}%5D=EMP-0100`)
      check('...and a filter typed into the address is refused in a sentence (422)', asked.status === 422 && /cannot be used to filter/.test(asked.raw), `${asked.status} ${asked.raw.slice(0, 200)}`)

      const hrAsk = await api('a_hr', 'GET', `/api/employees-management?cf%5B${ids.badge}%5D=EMP-0100`)
      check('HR gets the one person', hrAsk.status === 200 && (hrAsk.json.data || []).length === 1 && hrAsk.json.data[0].first_name === people.a_hr.first_name, `${hrAsk.status} rows=${(hrAsk.json && hrAsk.json.data || []).length}`)

      const sentence = (r) => ((r.json && r.json.message) || '')
      const nobody = await api('a_hr', 'GET', `/api/employees-management?cf%5B999999%5D=x`)
      const aField = await api('b_admin', 'GET', `/api/employees-management?cf%5B${ids.badge}%5D=EMP-0100`)
      check("another organisation's field id and a field that does not exist get the very same sentence", aField.status === 422 && nobody.status === 422 && sentence(aField) === sentence(nobody) && sentence(aField) !== '', `${sentence(aField)} / ${sentence(nobody)}`)
      const bList = data(await api('b_admin', 'GET', `${FS}/resolve/tbluser/list`)) || {}
      // "Blood group" is the one field the platform OFFERED (made by A, switched on by B in the earlier pass): B has it legitimately. Every field A made for itself must be absent.
      const aOwn = [ids.badge, ids.vehicle, ids.passport]
      check("B's administrator is not offered any of A's own fields", !(bList.fields || []).some((f) => aOwn.includes(f.id)), JSON.stringify((bList.fields || []).map((f) => f.label)))

      for (const attack of ["' OR 1=1 --", "'); DROP TABLE tbluser; --", '%', '_']) {
        const r = await api('a_hr', 'GET', `/api/employees-management?cf%5B${ids.badge}%5D=${encodeURIComponent(attack)}`)
        check(`typed as SQL it is only a value: ${attack}`, r.status === 200 && (r.json.data || []).length === 0, `${r.status} rows=${(r.json && r.json.data || []).length}`)
      }
      const still = await api('a_hr', 'GET', `/api/employees-management`)
      check('and the list is still there afterwards', still.status === 200 && (still.json.data || []).length > 0, `${still.status}`)

      const tooMany = await api('a_hr', 'GET', `/api/employees-management?` + [1, 2, 3, 4, 5, 6].map((n) => `cf%5B${n}%5D=x`).join('&'))
      check('six conditions at once are refused', tooMany.status === 422 && /at most/.test(tooMany.raw), `${tooMany.status} ${tooMany.raw.slice(0, 160)}`)
      const notAList = await api('a_hr', 'GET', `/api/employees-management?cf=abc`)
      check('a filter that is not a list is refused', notAList.status === 422, `${notAList.status} ${notAList.raw.slice(0, 160)}`)
      const plain = await api('a_hr', 'GET', `/api/employees-management`)
      check('a request with no filter is unchanged (200, no error)', plain.status === 200 && plain.json.status === 1, `${plain.status}`)
    }
  } catch (e) {
    check('the pass ran to its end', false, String(e && e.stack || e).slice(0, 400))
  } finally {
    await browser.close()
    results.finished = new Date().toISOString()
    results.failed = results.checks.filter((c) => !c.ok).length
    const out = lib.path.join(__dirname, `directory-pass-results${only ? '-' + only.join('') : ''}.json`)
    fs.writeFileSync(out, JSON.stringify(results, null, 2))
    console.log(`\n${results.checks.length - results.failed}/${results.checks.length} checks passed; results in ${out}`)
  }
}

main()
