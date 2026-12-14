/* Browser pass of the Roles and Permissions review (14 Dec 2026): real Chromium, the real g2gv0 screen on http://localhost:3000, the real Laravel back end on
 * http://127.0.0.1:8000 against the DEV database, as the throwaway people seeded by rp_e2e_seed.php (organisations 99001 = "A" and 99002 = "B").
 *
 *   node rp_browser_pass.cjs <session-file.json> [T01 T04 ...]
 *
 * Tokens come from a session file outside the repository and are never printed; every logged URL has its query string removed.
 * Every scenario is independent in what it asserts, but they share the test records, so they run in order. Results go to browser-pass-results.json,
 * screenshots to screens/.
 */
const { launch, signedIn, sleep, WEB, SCREEN, fs, path } = require('./rp_browser_lib.cjs')
const { spawnSync } = require('child_process')

const SESSION = process.argv[2]
const ONLY = process.argv.slice(3)
const OUT = path.join(__dirname, 'screens')
const RESULTS = path.join(__dirname, 'browser-pass-results.json')
const REPO = path.resolve(__dirname, '../../../..')
const API = 'http://127.0.0.1:8000'
fs.mkdirSync(OUT, { recursive: true })

const S = JSON.parse(fs.readFileSync(SESSION, 'utf8'))
const LOOK = {
  a_admin: ['Admin', 'administrator'], a_hr: ['HR', 'hr_manager'], a_employee: ['Employee', 'employee'],
  a_inuse: ['RP In Use Role', null], b_admin: ['Admin', 'administrator'], b_employee: ['Employee', 'employee'],
}
for (const [key, person] of Object.entries(S)) {
  person.profile_name = LOOK[key][0]
  person.role_key = LOOK[key][1]
}
const M = JSON.parse(fs.readFileSync(path.join(__dirname, 'rp_e2e_manifest.json'), 'utf8'))
const P = M.profile_ids
const SCREEN_MENU = 23 // "Role & Permissions" in tblmenumaster_g2g
const SCREEN_PARENT = 8

const results = []
function check(id, name, ok, detail = '') {
  results.push({ id, name, ok: !!ok, detail: String(detail).slice(0, 400) })
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${id}  ${name}${detail ? '  [' + String(detail).slice(0, 300) + ']' : ''}`)
}

// ---- database (read only) -------------------------------------------------------------------------------------------------------------------------------
function php(script, ...args) {
  const r = spawnSync('php', [path.join(__dirname, script), ...args.map(String)], { cwd: REPO, encoding: 'utf8', timeout: 120000 })
  try { return JSON.parse(r.stdout) } catch { return { error: ((r.stdout || '') + (r.stderr || '')).slice(0, 300) } }
}
const dbRights = (profile, ...menus) => php('rp_e2e_rights.php', profile, ...menus)
const dbCheck = () => php('rp_e2e_check.php')

// ---- direct API calls with a person's token (the same ones the screen makes, without the screen) ---------------------------------------------------------
async function api(who, method, url, body) {
  const headers = { Authorization: 'Bearer ' + S[who].token, Accept: 'application/json' }
  const init = { method, headers }
  let target = API + url
  if (body !== undefined) {
    if (method === 'GET') target += (url.includes('?') ? '&' : '?') + new URLSearchParams(body).toString()
    else { headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(body) }
  }
  const res = await fetch(target, init)
  let json = null
  try { json = await res.json() } catch { /* not json */ }
  return { status: res.status, json }
}

// ---- the screen ---------------------------------------------------------------------------------------------------------------------------------------
const WATCHED = /\/user\/(ajax_user_profiles_g2g|ajax_groupwiserights_g2g|save_groupwiserights_g2g|save_user_profile_g2g|update_user_profile_g2g|delete_user_profile_g2g|ajax_sidebar_menu_g2g)/

/** A signed-in browser context that remembers every response of the screen's own endpoints (query strings dropped). */
async function person(browser, key, opts) {
  const s = await signedIn(browser, S[key], opts)
  s.net = []
  s.page.on('response', (res) => {
    try {
      const u = new URL(res.url())
      if (WATCHED.test(u.pathname)) s.net.push({ method: res.request().method(), path: u.pathname.replace(/^.*\/user\//, '/user/'), status: res.status() })
    } catch { /* ignore */ }
  })
  return s
}

async function until(fn, ms = 20000, step = 250) {
  const end = Date.now() + ms
  for (;;) {
    let v
    try { v = await fn() } catch { v = false }
    if (v) return v
    if (Date.now() > end) return false
    await sleep(step)
  }
}

const shot = async (page, name, full = false) => {
  const file = path.join(OUT, name + '.png')
  await page.screenshot({ path: file, fullPage: full }).catch(() => {})
  return file
}

/** The matrix of the selected role has loaded (its search box only exists once the lazy matrix is on screen). */
const matrixReady = (page) => page.getByPlaceholder('Search screens').waitFor({ timeout: 90000 })

async function openScreen(page) {
  await page.goto(WEB + SCREEN, { waitUntil: 'domcontentloaded', timeout: 120000 })
  await page.getByRole('heading', { name: 'Access Roles' }).waitFor({ timeout: 120000 })
  await until(async () => (await roleNames(page))?.length > 0, 60000)
  await matrixReady(page)
}

/** The names of the roles in the left pane (role rows are the full-width left-aligned buttons; the selected row uses another font class, so match on structure). */
async function roleNames(page) {
  return page.evaluate(() => {
    const heading = [...document.querySelectorAll('h2')].find((h) => /Access Roles/.test(h.textContent || ''))
    const panel = heading && heading.closest('.w-80')
    if (!panel) return null
    return [...panel.querySelectorAll('button.w-full.text-left')].map((b) => (b.querySelector('div > span:first-child')?.textContent || '').trim())
  })
}

const rolePanel = (page) => page.locator('div.w-80').filter({ has: page.getByRole('heading', { name: 'Access Roles' }) })
const roleButton = (page, name) =>
  rolePanel(page).locator('button.w-full.text-left').filter({ has: page.locator('div > span:first-child', { hasText: new RegExp('^' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$') }) })

async function pickRole(page, name) {
  await roleButton(page, name).first().click()
  await page.getByRole('heading', { name: name + ' Permissions', exact: true }).waitFor({ timeout: 60000 })
  await matrixReady(page)
}

async function searchScreens(page, text) {
  const box = page.getByPlaceholder('Search screens')
  await box.fill(text)
  await sleep(400)
}

const SAVE_BUTTON = /^(Save Changes|Saved|Saving)/

const checkbox = (page, action, screen) => page.getByRole('checkbox', { name: `${action} on ${screen}`, exact: true })
// components/ui/checkbox.tsx renders a native <input type=checkbox> (no aria-checked, no role attribute): ask the browser for its state
const isOn = async (box) => box.isChecked()

async function save(page) {
  const [res] = await Promise.all([
    page.waitForResponse((r) => r.request().method() === 'POST' && /save_groupwiserights_g2g/.test(r.url()), { timeout: 90000 }),
    page.getByRole('button', { name: 'Save Changes' }).click(),
  ])
  let body = null
  try { body = await res.json() } catch { /* none */ }
  return { status: res.status(), body }
}

const bodyText = async (page) => (await page.evaluate(() => document.body.innerText)) || ''

// ---- scenarios -----------------------------------------------------------------------------------------------------------------------------------------
async function main() {
  const browser = await launch()
  const allErrors = []
  const wanted = (id) => ONLY.length === 0 || ONLY.includes(id)
  const sessions = {}
  const keep = (name, s) => { sessions[name] = s; return s }
  const t0 = Date.now()
  const stamp = () => `${Math.round((Date.now() - t0) / 1000)}s`

  const eventsBefore = (dbCheck().rights_changed_events || []).length

  try {
    // ---------- T01: the administrator of A opens the screen --------------------------------------------------------------------------------------------
    let A = keep('A', await person(browser, 'a_admin'))
    if (wanted('T01')) {
      await openScreen(A.page)
      const names = (await roleNames(A.page)) || []
      const expected = ['Admin', 'HR', 'Employee', 'RP Custom Role', 'RP In Use Role']
      check('T01a', 'administrator of A sees exactly the five roles of A (and none of B)', expected.length === names.length && expected.every((n) => names.includes(n)), names.join(' | '))
      check('T01b', 'Add and the save button (reads "Saved" while there is nothing to save) are offered to the administrator',
        (await A.page.getByRole('button', { name: 'Add', exact: true }).count()) === 1 && (await A.page.getByRole('button', { name: SAVE_BUTTON }).count()) === 1)
      const listCall = A.net.find((c) => /ajax_user_profiles_g2g/.test(c.path))
      check('T01c', 'the role list came from the real back end with 200', listCall && listCall.status === 200, JSON.stringify(listCall))
      await shot(A.page, '01-admin-a-roles')
      // The two numbers the same role used to get on one screen (list "170 screens", header "157 of 157") must now be one number.
      const headerNumbers = ((await bodyText(A.page)).match(/(\d+) of (\d+) screens granted\s+\d+ (?:person|people)/) || [])
      const listNumber = ((await roleButton(A.page, 'Admin').first().innerText().catch(() => '')).match(/(\d+) screens/) || [])[1]
      check('T01d', 'for the Administrator role the list ("N screens") and the matrix header ("N of M screens granted") give the same N, and N = M', !!headerNumbers[1] && headerNumbers[1] === listNumber && headerNumbers[1] === headerNumbers[2], `list ${listNumber}, header ${headerNumbers[1]} of ${headerNumbers[2]}`)
      console.log(stamp(), 'T01 done')
    }

    // ---------- T02 / T03: an empty custom role and a built-in role ----------------------------------------------------------------------------------------
    if (wanted('T02')) {
      if (!wanted('T01')) await openScreen(A.page)
      await pickRole(A.page, 'RP Custom Role')
      const text = await bodyText(A.page)
      check('T02a', 'an empty role that nobody holds shows no "empty menu" warning (nobody is affected)', !/No screens are granted to this role/.test(text))
      check('T02b', 'the custom role is NOT marked built-in and Edit/Delete are enabled',
        !/Built-in role/.test(text) && (await A.page.getByRole('button', { name: 'Edit role' }).isEnabled()) && (await A.page.getByRole('button', { name: 'Delete role' }).isEnabled()))
      await shot(A.page, '02-custom-role-empty')

      await pickRole(A.page, 'RP In Use Role')
      const inUse = await bodyText(A.page)
      check('T02c', 'an empty role that a person holds warns that the person will see an empty menu', /No screens are granted to this role, and 1 person holds it: they will see an empty menu\./.test(inUse), (inUse.match(/No screens are granted[^\n]*/) || [''])[0])
      await shot(A.page, '02b-in-use-role-empty-warning')

      await pickRole(A.page, 'Admin')
      const adminText = await bodyText(A.page)
      const del = A.page.getByRole('button', { name: 'Delete role' })
      check('T03a', 'the built-in Administrator role is marked "Built-in role"', /Built-in role/.test(adminText))
      check('T03b', 'Delete is disabled for a built-in role and says why', (await del.isDisabled()) && ((await del.getAttribute('title')) || '').length > 5, await del.getAttribute('title'))
      await shot(A.page, '03-builtin-admin-role')
      console.log(stamp(), 'T02/T03 done')
    }

    // ---------- T04: the administrator grants HR the right to open the screen, through the screen ---------------------------------------------------------
    if (wanted('T04')) {
      if (!wanted('T01') && !wanted('T02')) await openScreen(A.page)
      const before = dbRights(P.A_hr, SCREEN_MENU, SCREEN_PARENT)
      check('T04a', 'before: HR of A holds nothing on the Role & Permissions screen', (before.on_menus[SCREEN_MENU] || []).length === 0, JSON.stringify(before.on_menus))
      await pickRole(A.page, 'HR')
      await searchScreens(A.page, 'Role & Permissions')
      const box = checkbox(A.page, 'View', 'Role & Permissions')
      await box.waitFor({ timeout: 30000 })
      check('T04b', 'the View box of the screen starts unchecked for HR', !(await isOn(box)))
      await box.click()
      check('T04c', 'clicking it checks the box (nothing is sent until Save)', await until(() => isOn(box), 8000))
      const eventsMid = (dbCheck().rights_changed_events || []).length
      const r = await save(A.page)
      check('T04d', 'Save answers 200 with a revision', r.status === 200 && r.body && r.body.data && r.body.data.revision, `status ${r.status} saved=${r.body && r.body.data && r.body.data.saved}`)
      const after = dbRights(P.A_hr, SCREEN_MENU, SCREEN_PARENT)
      check('T04e', 'in the database HR now has View on the screen AND on its parent (the ancestor rule)',
        (after.on_menus[SCREEN_MENU] || [])[0]?.can_view === 1 && (after.on_menus[SCREEN_PARENT] || [])[0]?.can_view === 1, JSON.stringify(after.on_menus))
      const eventsAfter = (dbCheck().rights_changed_events || []).length
      check('T04f', 'the save was recorded as exactly one rights.changed event', eventsAfter === eventsMid + 1, `${eventsMid} -> ${eventsAfter}`)
      await shot(A.page, '04-hr-granted-screen-saved')
      console.log(stamp(), 'T04 done')
    }

    // ---------- T05: a save must not wipe the right held on a hidden menu -----------------------------------------------------------------------------------
    if (wanted('T05')) {
      await openScreen(A.page)
      const hiddenBefore = dbRights(P.A_employee, M.hidden_menu_id).on_menus[M.hidden_menu_id]
      check('T05a', 'before: Employee of A holds View on the hidden "Reports" menu', hiddenBefore?.[0]?.can_view === 1, JSON.stringify(hiddenBefore))
      await pickRole(A.page, 'Employee')
      await searchScreens(A.page, 'LMS')
      const add = checkbox(A.page, 'Add', 'LMS')
      await add.waitFor({ timeout: 30000 })
      await add.click()
      const r = await save(A.page)
      check('T05b', 'saving an unrelated change answers 200', r.status === 200, `status ${r.status}`)
      const hiddenAfter = dbRights(P.A_employee, M.hidden_menu_id).on_menus[M.hidden_menu_id]
      check('T05c', 'AFTER the save the hidden menu right is still there (it used to be wiped)', hiddenAfter?.[0]?.can_view === 1, JSON.stringify(hiddenAfter))
      const lms = dbRights(P.A_employee, 4).on_menus[4]
      check('T05d', 'and the change itself (Add on LMS) was stored', lms?.[0]?.can_add === 1, JSON.stringify(lms))
      await add.click() // put it back
      const back = await save(A.page)
      const lms2 = dbRights(P.A_employee, 4).on_menus[4]
      check('T05e', 'putting it back works and leaves the hidden right alone', back.status === 200 && lms2?.[0]?.can_add === 0 && dbRights(P.A_employee, M.hidden_menu_id).on_menus[M.hidden_menu_id]?.[0]?.can_view === 1)
      console.log(stamp(), 'T05 done')
    }

    // ---------- T06: unsaved changes are not dropped silently -------------------------------------------------------------------------------------------
    if (wanted('T06')) {
      await openScreen(A.page)
      await pickRole(A.page, 'RP Custom Role')
      await searchScreens(A.page, 'Role & Permissions')
      const box = checkbox(A.page, 'View', 'Role & Permissions')
      await box.waitFor({ timeout: 30000 })
      await box.click()
      await roleButton(A.page, 'RP In Use Role').first().click()
      const dlg = A.page.getByRole('alertdialog')
      const shown = await until(async () => (await dlg.count()) > 0, 8000)
      check('T06a', 'moving to another role with unsaved edits asks first', shown && /Discard your unsaved changes/.test(await dlg.innerText()))
      await shot(A.page, '05-unsaved-changes-dialog')
      await A.page.getByRole('button', { name: 'Keep editing' }).click()
      await until(async () => (await A.page.getByRole('alertdialog').count()) === 0, 8000)
      const stillThere = (await A.page.getByRole('heading', { name: 'RP Custom Role Permissions', exact: true }).count()) === 1
      const searchNow = await A.page.getByPlaceholder('Search screens').inputValue().catch(() => '?')
      const boxNow = checkbox(A.page, 'View', 'Role & Permissions')
      const boxExists = (await boxNow.count()) > 0
      const saveLabel = await A.page.getByRole('button', { name: SAVE_BUTTON }).first().innerText().catch(() => '?')
      check('T06b', 'Keep editing stays on the same role with the edit intact (box still ticked, save still offered)',
        stillThere && boxExists && (await until(() => isOn(boxNow), 6000)) && /Save Changes/.test(saveLabel), `heading ${stillThere}, search "${searchNow}", box present ${boxExists}, save button "${saveLabel}"`)
      await roleButton(A.page, 'RP In Use Role').first().click()
      await A.page.getByRole('button', { name: 'Discard', exact: true }).click()
      await A.page.getByRole('heading', { name: 'RP In Use Role Permissions', exact: true }).waitFor({ timeout: 30000 })
      const custom = dbRights(P.A_custom, SCREEN_MENU)
      check('T06c', 'Discard moves on and nothing was written for the custom role', custom.rows_total === 0, `rows ${custom.rows_total}`)
      console.log(stamp(), 'T06 done')
    }

    // ---------- T07: add a role: reserved name, duplicate name, normalised name ---------------------------------------------------------------------------
    if (wanted('T07')) {
      await openScreen(A.page)
      await A.page.getByRole('button', { name: 'Add', exact: true }).click()
      const dlg = A.page.getByRole('dialog')
      await dlg.getByLabel('Role Name').fill('Administrator')
      await dlg.getByRole('button', { name: 'Save Role' }).click()
      const alert = dlg.getByRole('alert')
      await alert.waitFor({ timeout: 30000 })
      const reserved = await alert.innerText()
      check('T07a', 'the name "Administrator" is refused inside the dialog, in the server\'s words', /reserved|built-in|cannot be used/i.test(reserved), reserved)
      await shot(A.page, '06-add-role-reserved-name')
      await dlg.getByLabel('Role Name').fill('RP Custom Role')
      await dlg.getByRole('button', { name: 'Save Role' }).click()
      await until(async () => /already|exists|in use/i.test((await dlg.getByRole('alert').innerText().catch(() => '')) || ''), 30000)
      const dup = await dlg.getByRole('alert').innerText().catch(() => '')
      check('T07b', 'an existing name is refused as a duplicate', /already|exists|in use/i.test(dup), dup)
      await dlg.getByLabel('Role Name').fill('  RP   Browser   Role  ')
      await dlg.getByLabel('Description').fill('made by the browser pass')
      const [res] = await Promise.all([
        A.page.waitForResponse((r) => r.request().method() === 'POST' && /save_user_profile_g2g/.test(r.url()), { timeout: 60000 }),
        dlg.getByRole('button', { name: 'Save Role' }).click(),
      ])
      check('T07c', 'a good name is created (200)', res.status() === 200, `status ${res.status()}`)
      await A.page.getByRole('heading', { name: 'RP Browser Role Permissions', exact: true }).waitFor({ timeout: 30000 })
      const names = (await roleNames(A.page)) || []
      check('T07d', 'extra spaces were collapsed and the new role is listed and selected', names.includes('RP Browser Role'), names.join(' | '))
      const rows = dbRights(P.A_custom).roles_of_A
      const made = rows.find((x) => x.name === 'RP Browser Role')
      check('T07e', 'in the database it is a live, non-system, key-less role of organisation A', !!made && made.status === 1 && made.deleted_at === null, JSON.stringify(made))
      console.log(stamp(), 'T07 done')
    }

    // ---------- T08: edit a role; a built-in role keeps its name -----------------------------------------------------------------------------------------
    if (wanted('T08')) {
      await openScreen(A.page)
      await pickRole(A.page, 'RP Browser Role')
      await A.page.getByRole('button', { name: 'Edit role' }).click()
      const dlg = A.page.getByRole('dialog')
      await dlg.getByLabel('Role Name').fill('RP Browser Role Two')
      await dlg.getByLabel('Description').fill('renamed by the browser pass')
      const [res] = await Promise.all([
        A.page.waitForResponse((r) => r.request().method() === 'PUT' && /update_user_profile_g2g/.test(r.url()), { timeout: 60000 }),
        dlg.getByRole('button', { name: 'Save Role' }).click(),
      ])
      check('T08a', 'renaming a custom role answers 200', res.status() === 200, `status ${res.status()}`)
      await A.page.getByRole('heading', { name: 'RP Browser Role Two Permissions', exact: true }).waitFor({ timeout: 30000 })
      const row = dbRights(P.A_custom).roles_of_A.find((x) => x.name === 'RP Browser Role Two')
      check('T08b', 'the new name and description are in the database', !!row && row.description === 'renamed by the browser pass', JSON.stringify(row))
      await pickRole(A.page, 'Admin')
      await A.page.getByRole('button', { name: 'Edit role' }).click()
      const nameBox = A.page.getByRole('dialog').getByLabel('Role Name')
      check('T08c', 'the name of a built-in role is locked in the Edit dialog, with the reason', (await nameBox.isDisabled()) && /Built-in roles keep their name/.test(await A.page.getByRole('dialog').innerText()))
      await shot(A.page, '07-edit-builtin-role')
      await A.page.getByRole('button', { name: 'Cancel' }).click()
      console.log(stamp(), 'T08 done')
    }

    // ---------- T09: delete: allowed, and the blocked cases ------------------------------------------------------------------------------------------------
    if (wanted('T09')) {
      await openScreen(A.page)
      await pickRole(A.page, 'RP In Use Role')
      const delInUse = A.page.getByRole('button', { name: 'Delete role' })
      check('T09a', 'a role that still has people cannot be deleted (button disabled, reason shown)', (await delInUse.isDisabled()) && /1 person|people|in use|member/i.test((await delInUse.getAttribute('title')) || ''), await delInUse.getAttribute('title'))
      await pickRole(A.page, 'RP Browser Role Two')
      await A.page.getByRole('button', { name: 'Delete role' }).click()
      const dlg = A.page.locator('[role=alertdialog],[role=dialog]').filter({ hasText: 'Delete role' })
      await dlg.first().waitFor({ timeout: 15000 })
      check('T09b', 'deleting asks for confirmation naming the role', /RP Browser Role Two/.test(await dlg.first().innerText()))
      await shot(A.page, '08-delete-role-confirm')
      const [res] = await Promise.all([
        A.page.waitForResponse((r) => r.request().method() === 'DELETE' && /delete_user_profile_g2g/.test(r.url()), { timeout: 60000 }),
        dlg.first().getByRole('button', { name: 'Delete role' }).click(),
      ])
      check('T09c', 'confirming deletes it (200)', res.status() === 200, `status ${res.status()}`)
      await until(async () => !((await roleNames(A.page)) || []).includes('RP Browser Role Two'), 20000)
      const gone = dbRights(P.A_custom).roles_of_A.find((x) => x.name === 'RP Browser Role Two')
      check('T09d', 'it left the list and is soft-deleted in the database', !((await roleNames(A.page)) || []).includes('RP Browser Role Two') && gone && gone.status === 0 && gone.deleted_at !== null, JSON.stringify(gone))
      console.log(stamp(), 'T09 done')
    }

    // ---------- T10: two people edit the same role: the second is told, not silently overwritten -----------------------------------------------------------
    if (wanted('T10')) {
      const C1 = keep('C1', await person(browser, 'a_admin'))
      const C2 = keep('C2', await person(browser, 'a_admin'))
      await openScreen(C1.page)
      await openScreen(C2.page)
      await pickRole(C1.page, 'RP Custom Role')
      await pickRole(C2.page, 'RP Custom Role')
      await searchScreens(C1.page, 'Role & Permissions')
      await checkbox(C1.page, 'View', 'Role & Permissions').click()
      const r1 = await save(C1.page)
      check('T10a', 'the first editor saves (200)', r1.status === 200, `status ${r1.status}`)
      await searchScreens(C2.page, 'Talent Management')
      await checkbox(C2.page, 'View', 'Talent Management').click()
      const r2 = await save(C2.page)
      check('T10b', 'the second editor, who opened the role earlier, is refused with 409', r2.status === 409, `status ${r2.status} code=${r2.body && r2.body.code}`)
      const reload = C2.page.getByRole('button', { name: 'Reload this role' })
      check('T10c', 'the screen says the role changed and offers "Reload this role"', await until(async () => (await reload.count()) === 1, 15000))
      await shot(C2.page, '09-stale-revision-banner')
      // menu 3 is "Talent Management": what the SECOND editor ticked. (Menu 1 is Organizational Management: the first editor's own ancestor rows.)
      const rowsNow = dbRights(P.A_custom, 3, SCREEN_MENU)
      check('T10d', 'nothing of the second editor was written, the first editor\'s grant is intact', (rowsNow.on_menus[3] || []).length === 0 && (rowsNow.on_menus[SCREEN_MENU] || [])[0]?.can_view === 1, JSON.stringify(rowsNow.on_menus))
      await reload.click()
      await until(async () => (await C2.page.getByRole('button', { name: 'Reload this role' }).count()) === 0, 30000)
      await searchScreens(C2.page, 'Role & Permissions')
      const mine = checkbox(C2.page, 'View', 'Role & Permissions')
      await mine.waitFor({ timeout: 30000 })
      check('T10e', 'after Reload the second editor sees the first editor\'s grant', await until(() => isOn(mine), 15000))
      await searchScreens(C2.page, 'Talent Management')
      check('T10f', 'and the edit they were making (Talent Management) is gone, not silently kept', !(await isOn(checkbox(C2.page, 'View', 'Talent Management'))))
      // Put the role back to empty so the test records stay as seeded. Unticking the leaf would leave the ancestors that were given View automatically (granting
      // adds them, revoking a child does not remove them), so untick the MODULE: that clears its whole branch.
      await searchScreens(C1.page, 'Organizational Management')
      await checkbox(C1.page, 'View', 'Organizational Management').click()
      const back = await save(C1.page)
      const emptied = dbRights(P.A_custom, 1, 8, SCREEN_MENU)
      check('T10g', 'the module checkbox clears its whole branch and the role is empty again', back.status === 200 && emptied.rows_total === 0, `status ${back.status}, rows ${emptied.rows_total}`)
      await C1.context.close()
      await C2.context.close()
      console.log(stamp(), 'T10 done')
    }

    // ---------- T11: the Administrator role cannot be stripped of the screen (lock-out) -----------------------------------------------------------------
    if (wanted('T11')) {
      await openScreen(A.page)
      await pickRole(A.page, 'Admin')
      const before = dbRights(P.A_admin, SCREEN_MENU).on_menus[SCREEN_MENU]
      await searchScreens(A.page, 'Role & Permissions')
      const box = checkbox(A.page, 'View', 'Role & Permissions')
      await box.waitFor({ timeout: 30000 })
      await box.click()
      const r = await save(A.page)
      check('T11a', 'removing the screen from the Administrator role is refused (422)', r.status === 422, `status ${r.status} code=${r.body && r.body.code}`)
      const notice = await until(async () => /administrator/i.test(await A.page.getByRole('alert').first().innerText().catch(() => '')), 15000)
      check('T11b', 'the screen shows the refusal in plain words', notice, await A.page.getByRole('alert').first().innerText().catch(() => ''))
      await shot(A.page, '10-administrator-lockout-refused')
      const after = dbRights(P.A_admin, SCREEN_MENU).on_menus[SCREEN_MENU]
      check('T11c', 'the administrator\'s rights on the screen are unchanged in the database', JSON.stringify(before) === JSON.stringify(after), JSON.stringify(after))
      await A.context.close()
      A = keep('A', await person(browser, 'a_admin'))
      console.log(stamp(), 'T11 done')
    }

    // ---------- T12: HR (View on the screen only) sees it read-only ----------------------------------------------------------------------------------------
    let H = null
    if (wanted('T12')) {
      H = keep('H', await person(browser, 'a_hr'))
      await openScreen(H.page)
      const names = (await roleNames(H.page)) || []
      check('T12a', 'HR can open the screen and sees the roles of A', names.includes('Employee') && names.includes('Admin'), names.join(' | '))
      const text = await bodyText(H.page)
      check('T12b', 'HR sees the read-only notice', /Only an administrator can change them/.test(text))
      check('T12c', 'HR is offered no Add, no Save Changes, no Edit role, no Delete role',
        (await H.page.getByRole('button', { name: 'Add', exact: true }).count()) === 0 && (await H.page.getByRole('button', { name: SAVE_BUTTON }).count()) === 0
        && (await H.page.getByRole('button', { name: 'Edit role' }).count()) === 0 && (await H.page.getByRole('button', { name: 'Delete role' }).count()) === 0)
      await pickRole(H.page, 'Employee')
      await searchScreens(H.page, 'Role & Permissions') // opens the module that holds it, so the matrix has checkboxes on screen
      const boxes = await H.page.evaluate(() => { const all = [...document.querySelectorAll('input[type=checkbox]')]; return { total: all.length, enabled: all.filter((c) => !c.disabled).length } })
      check('T12d', 'every checkbox of the matrix is disabled for HR (and there are checkboxes on screen to prove it)', boxes.total > 0 && boxes.enabled === 0, `${boxes.enabled} enabled of ${boxes.total}`)
      await shot(H.page, '11-hr-readonly')
      const w = await api('a_hr', 'POST', '/user/save_groupwiserights_g2g', { profile_id: P.A_employee, rights: [{ menu_id: 1, can_view: 1, can_add: 1, can_edit: 1, can_delete: 1, dashboard_right: 0, is_mobile: 0 }] })
      check('T12e', 'calling the save API directly with HR\'s own token is refused (403)', w.status === 403, `status ${w.status}`)
      console.log(stamp(), 'T12 done')
    }

    // ---------- T13: an employee typing the address gets nothing -----------------------------------------------------------------------------------------
    if (wanted('T13')) {
      const E = keep('E', await person(browser, 'a_employee'))
      await E.page.goto(WEB + SCREEN, { waitUntil: 'domcontentloaded', timeout: 120000 })
      await sleep(9000)
      const text = await bodyText(E.page)
      const seesRoles = (await E.page.getByRole('heading', { name: 'Access Roles' }).count()) > 0
      check('T13a', 'an employee who types the address does NOT get the screen', !seesRoles, `url ${E.page.url().replace(/\?.*$/, '')}  text: ${text.replace(/\s+/g, ' ').slice(0, 160)}`)
      await shot(E.page, '12-employee-direct-url')
      const l = await api('a_employee', 'GET', '/user/ajax_user_profiles_g2g')
      const m = await api('a_employee', 'GET', '/user/ajax_groupwiserights_g2g', { profile_id: P.A_admin })
      check('T13b', 'the same employee calling the APIs directly is refused (403 on the list and on a matrix)', l.status === 403 && m.status === 403, `list ${l.status}, matrix ${m.status}`)
      check('T13c', 'no matrix of the Administrator role leaked in the refusal body', !JSON.stringify(m.json || {}).includes('"menu_id"'))
      await E.context.close()
      console.log(stamp(), 'T13 done')
    }

    // ---------- T14: organisation B sees only B, and cannot touch A ---------------------------------------------------------------------------------------
    if (wanted('T14')) {
      const B = keep('B', await person(browser, 'b_admin'))
      await openScreen(B.page)
      const names = (await roleNames(B.page)) || []
      check('T14a', 'the administrator of B sees only the two roles of B', names.length === 2 && names.includes('Admin') && names.includes('Employee'), names.join(' | '))
      await shot(B.page, '13-admin-b-roles')
      const snapshotOfA = () => JSON.stringify([dbRights(P.A_custom, 1, 3, 8, SCREEN_MENU).on_menus, dbRights(P.A_custom).roles_of_A.find((x) => x.id === P.A_custom)])
      const beforeAttacks = snapshotOfA()
      const read = await api('b_admin', 'GET', '/user/ajax_groupwiserights_g2g', { profile_id: P.A_employee })
      const edit = await api('b_admin', 'PUT', `/user/update_user_profile_g2g/${P.A_custom}`, { name: 'hijacked', description: 'x' })
      const del = await api('b_admin', 'DELETE', `/user/delete_user_profile_g2g/${P.A_custom}`)
      const write = await api('b_admin', 'POST', '/user/save_groupwiserights_g2g', { profile_id: P.A_custom, rights: [{ menu_id: 1, can_view: 1, can_add: 0, can_edit: 0, can_delete: 0, dashboard_right: 0, is_mobile: 0 }] })
      check('T14b', 'B cannot read, rename, delete or write a role of A (404 each, nothing changes)', [read, edit, del, write].every((x) => x.status === 404), `${read.status}/${edit.status}/${del.status}/${write.status}`)
      check('T14c', 'A\'s custom role is exactly as it was before B\'s attempts (name, live, every right)', snapshotOfA() === beforeAttacks, snapshotOfA().slice(0, 200))
      await B.context.close()
      console.log(stamp(), 'T14 done')
    }

    // ---------- T15: revoking a right takes effect on a session that is already open -----------------------------------------------------------------------
    if (wanted('T15')) {
      if (!H) { H = keep('H', await person(browser, 'a_hr')); await openScreen(H.page) }
      const okBefore = await api('a_hr', 'GET', '/user/ajax_user_profiles_g2g')
      check('T15a', 'HR\'s token can list roles while HR holds View on the screen', okBefore.status === 200, `status ${okBefore.status}`)
      await openScreen(A.page)
      await pickRole(A.page, 'HR')
      await searchScreens(A.page, 'Role & Permissions')
      const box = checkbox(A.page, 'View', 'Role & Permissions')
      await box.waitFor({ timeout: 30000 })
      check('T15b', 'the administrator sees HR\'s View box checked', await until(() => isOn(box), 15000))
      await box.click()
      const r = await save(A.page)
      check('T15c', 'the administrator removes it and saves (200)', r.status === 200, `status ${r.status}`)
      const gone = dbRights(P.A_hr, SCREEN_MENU).on_menus[SCREEN_MENU]
      check('T15d', 'in the database HR no longer holds the screen', (gone || []).length === 0 || gone[0].can_view === 0, JSON.stringify(gone))
      const refused = await api('a_hr', 'GET', '/user/ajax_user_profiles_g2g')
      check('T15e', 'HR\'s token - issued BEFORE the change and still valid - is now refused at once (403)', refused.status === 403, `status ${refused.status}`)
      await H.page.reload({ waitUntil: 'domcontentloaded', timeout: 120000 })
      // Wait until the screen has settled one way or the other: a message, or (the old behaviour) skeleton rows that never go away.
      await until(async () => /do not have access/i.test(await bodyText(H.page)), 40000, 500)
      const afterText = await bodyText(H.page)
      const rolesShown = (await roleNames(H.page)) || []
      check('T15f', 'reloading the page, HR gets NO roles and is told why in words (not "Loading roles" for ever)',
        rolesShown.length === 0 && /do not have access/i.test(afterText) && !/Loading roles/.test(afterText), `roles shown ${rolesShown.length}; text: ${afterText.replace(/\s+/g, ' ').slice(0, 200)}`)
      await shot(H.page, '14-hr-after-revoke')
      console.log(stamp(), 'T15 done')
    }

    // ---------- T16: the screen's own search boxes -------------------------------------------------------------------------------------------------------
    if (wanted('T16')) {
      await openScreen(A.page)
      await rolePanel(A.page).getByLabel('Search roles').fill('custom')
      await sleep(300)
      const some = (await roleNames(A.page)) || []
      check('T16a', 'role search narrows the list', some.length === 1 && some[0] === 'RP Custom Role', some.join(' | '))
      await rolePanel(A.page).getByLabel('Search roles').fill('zzzz')
      await sleep(300)
      check('T16b', 'role search with no match says "No roles found."', /No roles found\./.test(await bodyText(A.page)))
      await rolePanel(A.page).getByLabel('Search roles').fill('')
      await pickRole(A.page, 'Employee')
      await searchScreens(A.page, 'qqqqqq')
      check('T16c', 'screen search with no match says "No screen matches" and offers Clear search', /No screen matches/.test(await bodyText(A.page)) && (await A.page.getByRole('button', { name: 'Clear search' }).count()) === 1)
      await A.page.getByRole('button', { name: 'Clear search' }).click()
      console.log(stamp(), 'T16 done')
    }

    // ---------- T17: the audit screen shows who changed which role -------------------------------------------------------------------------------------------
    if (wanted('T17')) {
      const projected = php('rp_e2e_project.php')
      await A.page.goto(WEB + '/settings?s=audit', { waitUntil: 'domcontentloaded', timeout: 120000 })
      await sleep(10000)
      const text = await bodyText(A.page)
      await shot(A.page, '15-audit-screen', true)
      check('T17a', 'the audit screen opens for the administrator and mentions rights changes',
        /rights|permission|role/i.test(text) && !/Access denied|not authorized/i.test(text), `projected ${JSON.stringify(projected)}; ${text.replace(/\s+/g, ' ').slice(0, 200)}`)
      console.log(stamp(), 'T17 done')
    }

    // ---------- T18: layouts at other widths ---------------------------------------------------------------------------------------------------------------
    if (wanted('T18')) {
      for (const [label, viewport] of [['1024x768', { width: 1024, height: 768 }], ['390x844', { width: 390, height: 844 }]]) {
        const V = await person(browser, 'a_admin', { viewport })
        await openScreen(V.page)
        let picked = 'role picked'
        try { await roleButton(V.page, 'Employee').first().click(); await sleep(1500) } catch (e) { picked = 'could not pick a role: ' + String(e.message).split('\n')[0].slice(0, 100) }
        const overflowX = await V.page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
        const paneVisible = await V.page.getByRole('heading', { name: 'Employee Permissions', exact: true }).isVisible().catch(() => false)
        await shot(V.page, `16-layout-${label}`)
        check('T18-' + label, `screen at ${label} (informational): page-level horizontal overflow, and whether the permissions pane is visible`, true, `overflow ${overflowX}px; ${picked}; permissions pane visible: ${paneVisible}`)
        await V.context.close()
      }
      console.log(stamp(), 'T18 done')
    }

    // ---------- T19: screens FOUR levels deep (CRM > GTM > Market Signals > Ingestion Engine ...) are shown, can be granted, and survive a save -------------------
    if (wanted('T19')) {
      const DEEP = [477, 478, 479, 501] // Market Signals, Ingestion Engine, Product Portfolio, Sales Kit: children of menu 476, which is itself a level-3 row
      await openScreen(A.page)
      await pickRole(A.page, 'Admin')
      const heldBefore = JSON.stringify(dbRights(P.A_admin, ...DEEP).on_menus)
      await searchScreens(A.page, 'Ingestion Engine')
      const deepBox = checkbox(A.page, 'View', 'Ingestion Engine')
      check('T19a', 'a fourth-level screen (Ingestion Engine) is on the matrix', await until(async () => (await deepBox.count()) === 1, 20000))
      check('T19b', 'and it shows the right the Administrator role holds on it', await until(() => isOn(deepBox), 8000))
      await shot(A.page, '18-fourth-level-row')
      // an unrelated save of the Administrator role must leave the four deep rights alone (they used to be deleted: the screen never sent them)
      await searchScreens(A.page, 'Employee Directory')
      const mobile = checkbox(A.page, 'Mobile', 'Employee Directory')
      await mobile.waitFor({ timeout: 30000 })
      await mobile.click()
      const s1 = await save(A.page)
      check('T19c', 'saving the Administrator role for an unrelated change answers 200', s1.status === 200, `status ${s1.status}`)
      check('T19d', 'and the four fourth-level rights are exactly as they were (a save used to wipe them)', JSON.stringify(dbRights(P.A_admin, ...DEEP).on_menus) === heldBefore, JSON.stringify(dbRights(P.A_admin, ...DEEP).on_menus).slice(0, 240))
      await mobile.click()
      await save(A.page) // put the unrelated change back
      // grant a fourth-level screen to the empty custom role: the ancestors up the tree come with it
      await pickRole(A.page, 'RP Custom Role')
      await searchScreens(A.page, 'Sales Kit')
      await checkbox(A.page, 'View', 'Sales Kit').click()
      const s2 = await save(A.page)
      const got = dbRights(P.A_custom, 501, 476, 438, 199).on_menus
      check('T19e', 'ticking Sales Kit grants it AND every menu above it (Market Signals, GTM, Sales & Marketing Intelligence)',
        s2.status === 200 && [501, 476, 438, 199].every((id) => (got[id] || [])[0]?.can_view === 1), JSON.stringify(got).slice(0, 240))
      await searchScreens(A.page, 'Sales & Marketing Intelligence')
      await checkbox(A.page, 'View', 'Sales & Marketing Intelligence').click()
      const s3 = await save(A.page)
      check('T19f', 'unticking the module clears the whole branch down to the fourth level, and the role is empty again', s3.status === 200 && dbRights(P.A_custom, 501, 476, 438, 199).rows_total === 0, `status ${s3.status}, rows ${dbRights(P.A_custom).rows_total}`)
      console.log(stamp(), 'T19 done')
    }

    // ---------- T20: Settings > Roles and access: the same screen counts, and an edit saves at once and survives a reload ----------------------------------------
    if (wanted('T20')) {
      await A.page.goto(`${WEB}/settings?s=roles`, { waitUntil: 'domcontentloaded', timeout: 120000 })
      const toggle = A.page.getByLabel('Email people in HR by default')
      await toggle.waitFor({ timeout: 120000 })
      await sleep(1500)
      // the Administrator row of the table: its numeric cells are People, then Screens
      const adminRow = await A.page.locator('tr', { has: A.page.locator('[aria-label="Landing page for Admin"]') }).first().innerText().catch(() => '')
      const numeric = adminRow.split('\n').map((s) => s.trim()).filter((s) => /^\d+$/.test(s))
      const settingsScreens = numeric[1]
      const before = await toggle.isChecked()
      const [put1] = await Promise.all([
        A.page.waitForResponse((r) => r.request().method() === 'PUT' && /organization\/roles\//.test(r.url()), { timeout: 60000 }),
        toggle.click(),
      ])
      check('T20a', 'switching "Email people in HR by default" saves at once (200)', put1.status() === 200, `status ${put1.status()}`)
      await A.page.reload({ waitUntil: 'domcontentloaded', timeout: 120000 })
      await toggle.waitFor({ timeout: 120000 })
      await sleep(1500)
      check('T20b', 'and the new value is still there after a reload', (await toggle.isChecked()) !== before)
      const [put2] = await Promise.all([
        A.page.waitForResponse((r) => r.request().method() === 'PUT' && /organization\/roles\//.test(r.url()), { timeout: 60000 }),
        toggle.click(),
      ])
      check('T20c', 'switching it back saves too (the test record is back as it was)', put2.status() === 200 && (await until(async () => (await toggle.isChecked()) === before, 15000)), `status ${put2.status()}`)
      await shot(A.page, '20-settings-roles-and-access')
      // the same number as the Role and Permissions list for the Administrator role
      await openScreen(A.page)
      const listScreens = ((await roleButton(A.page, 'Admin').first().innerText().catch(() => '')).match(/(\d+) screens/) || [])[1]
      check('T20d', 'Settings and the Role and Permissions list give the Administrator role the same number of screens', !!settingsScreens && settingsScreens === listScreens, `settings ${settingsScreens}, list ${listScreens}`)
      console.log(stamp(), 'T20 done')
    }
  } finally {
    for (const [name, s] of Object.entries(sessions)) allErrors.push(...(s.errors || []).map((e) => `${name}: ${e}`))
    const unexpected = {}
    for (const [name, s] of Object.entries(sessions)) {
      for (const c of s.net || []) if (c.status >= 400) unexpected[`${name} ${c.method} ${c.path} ${c.status}`] = (unexpected[`${name} ${c.method} ${c.path} ${c.status}`] || 0) + 1
    }
    const eventsAfter = (dbCheck().rights_changed_events || []).length
    fs.writeFileSync(RESULTS, JSON.stringify({ at: new Date().toISOString(), results, console_errors: allErrors.slice(0, 40), responses_4xx_5xx_seen_by_the_screens: unexpected, rights_changed_events: { before: eventsBefore, after: eventsAfter } }, null, 1))
    await browser.close().catch(() => {})
    const failed = results.filter((r) => !r.ok)
    console.log(`\n${results.length - failed.length} of ${results.length} checks passed; console errors: ${allErrors.length}; 4xx/5xx the screens saw: ${JSON.stringify(unexpected)}`)
    process.exitCode = failed.length ? 1 : 0
  }
}

main().catch((e) => { console.error('SCRIPT ERROR', String(e && e.stack || e).replace(/token=[^&\s]+/g, 'token=***').slice(0, 1500)); process.exit(2) })
