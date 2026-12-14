/* API probe of the Roles and Permissions back end on the REAL stack (local `php artisan serve` against the DEV database), as the throwaway people of
 * rp_e2e_seed.php. Sequential on purpose (artisan serve is single-threaded). Tokens are read from a session file kept outside the repo and never printed.
 *
 *   node rp_api_probe.cjs <session-file.json> [http://127.0.0.1:8000]
 */
const fs = require('fs')
const path = require('path')

const sessionFile = process.argv[2]
const BASE = (process.argv[3] || 'http://127.0.0.1:8000').replace(/\/$/, '')
const S = JSON.parse(fs.readFileSync(sessionFile, 'utf8'))
const M = JSON.parse(fs.readFileSync(path.join(__dirname, 'rp_e2e_manifest.json'), 'utf8'))
const P = M.profile_ids
const results = []

async function call(who, method, url, body) {
  const headers = { Authorization: 'Bearer ' + S[who].token, Accept: 'application/json' }
  const init = { method, headers }
  let target = BASE + url
  if (body !== undefined) {
    if (method === 'GET') target += (url.includes('?') ? '&' : '?') + new URLSearchParams(body).toString()
    else {
      headers['Content-Type'] = 'application/json'
      init.body = JSON.stringify(body)
    }
  }
  const res = await fetch(target, init)
  let json = null
  try { json = await res.json() } catch { /* not json */ }
  return { status: res.status, json }
}

function check(name, expectStatus, r, extra) {
  const statusOk = Array.isArray(expectStatus) ? expectStatus.includes(r.status) : r.status === expectStatus
  const extraOk = extra ? !!extra(r) : true
  results.push({ name, expected: expectStatus, got: r.status, ok: statusOk && extraOk })
  console.log((statusOk && extraOk ? 'PASS' : 'FAIL') + '  ' + name + '  [' + r.status + (r.json && r.json.message ? ' - ' + String(r.json.message).slice(0, 80) : '') + ']')
}

const matrix = (rows) => rows.map(([menu_id, v, a = 0, e = 0, d = 0]) => ({ menu_id, can_view: v, can_add: a, can_edit: e, can_delete: d, dashboard_right: 0, is_mobile: 0 }))
const flat = (data) => data.flatMap((m) => [m, ...(m.menus || []).flatMap((x) => [x, ...(x.submenus || [])])])

;(async () => {
  console.log('--- ATTACKS: nothing may change')
  check('employee A cannot list roles', 403, await call('a_employee', 'GET', '/user/ajax_user_profiles_g2g'))
  check('employee A cannot read the matrix of A\'s Administrator role', 403, await call('a_employee', 'GET', '/user/ajax_groupwiserights_g2g', { profile_id: P.A_admin }))
  check('HR A (no right on the screen yet) cannot list roles', 403, await call('a_hr', 'GET', '/user/ajax_user_profiles_g2g'))
  check('admin A cannot read B\'s Administrator role (404, not 403)', 404, await call('a_admin', 'GET', '/user/ajax_groupwiserights_g2g', { profile_id: P.B_admin }))
  check('admin B cannot read A\'s Employee role', 404, await call('b_admin', 'GET', '/user/ajax_groupwiserights_g2g', { profile_id: P.A_employee }))
  check('employee A cannot save a role', 403, await call('a_employee', 'POST', '/user/save_groupwiserights_g2g', { profile_id: P.A_employee, rights: matrix([[1, 1]]) }))
  check('HR A cannot save a role', 403, await call('a_hr', 'POST', '/user/save_groupwiserights_g2g', { profile_id: P.A_employee, rights: matrix([[1, 1]]) }))
  check('admin A cannot save B\'s role', 404, await call('a_admin', 'POST', '/user/save_groupwiserights_g2g', { profile_id: P.B_admin, rights: [] }))
  check('employee A cannot create a role', 403, await call('a_employee', 'POST', '/user/save_user_profile_g2g', { name: 'Sneaky' }))
  check('employee A: PUT /api/user-signup/<A admin> is not found', 404, await call('a_employee', 'PUT', '/api/user-signup/' + S.a_admin.user_id, { password: 'hacked-pass', user_profile_id: P.A_admin, is_admin: 1 }))
  check('employee A: PUT /api/user-signup/<self> (promote) is not found', 404, await call('a_employee', 'PUT', '/api/user-signup/' + S.a_employee.user_id, { user_profile_id: P.A_admin, is_admin: 1 }))
  check('employee A: DELETE /api/user-signup/<B admin> is not found', 404, await call('a_employee', 'DELETE', '/api/user-signup/' + S.b_admin.user_id))
  check('employee A: legacy DELETE of a role is refused', 403, await call('a_employee', 'DELETE', '/user/add_user_profile/' + P.A_custom + '?type=API'))
  check('employee A: legacy rename of a role is refused', 403, await call('a_employee', 'PUT', '/user/add_user_profile/' + P.A_employee + '?type=API', { profile_name: 'Administrator' }))
  check('employee A: legacy password reset of the administrator is refused', 403, await call('a_employee', 'PUT', '/user/add_user/' + S.a_admin.user_id + '?type=API', { sub_institute_id: S.a_admin.tenant, password: 'hacked-pass' }))
  check('employee A: legacy self-promotion is refused', 403, await call('a_employee', 'PUT', '/user/add_user/' + S.a_employee.user_id + '?type=API', { user_profile_id: P.A_admin }))
  check('employee A: legacy deactivation of someone is refused', 403, await call('a_employee', 'DELETE', '/user/add_user/' + S.a_inuse.user_id + '?type=API'))
  check('HR A: legacy promotion of someone to Administrator is refused', 403, await call('a_hr', 'PUT', '/user/add_user/' + S.a_inuse.user_id + '?type=API', { user_profile_id: P.A_admin }))
  check('admin A: legacy edit of B\'s administrator is not found', 404, await call('a_admin', 'PUT', '/user/add_user/' + S.b_admin.user_id + '?type=API', { sub_institute_id: S.b_admin.tenant, first_name: 'Owned' }))
  check('employee A: bulk import is refused', 403, await call('a_employee', 'POST', '/api/import-users', {}))

  console.log('--- ADMIN FLOWS')
  const roles = await call('a_admin', 'GET', '/user/ajax_user_profiles_g2g')
  const ids = (roles.json && roles.json.data ? roles.json.data : []).map((r) => r.id)
  check('admin A lists roles, can_manage, only A\'s roles', 200, roles, (r) => r.json.can_manage === true && ids.every((id) => [P.A_admin, P.A_hr, P.A_employee, P.A_custom, P.A_inuse].includes(id)) && ids.length >= 5)

  const read0 = await call('a_admin', 'GET', '/user/ajax_groupwiserights_g2g', { profile_id: P.A_employee })
  check('admin A reads the Employee matrix with a revision', 200, read0, (r) => !!r.json.revision && r.json.can_manage === true)
  const listedIds = flat(read0.json.data).map((n) => n.id)
  const viewed = flat(read0.json.data).filter((n) => n.can_view === 1).map((n) => n.id)
  check('the hidden menu is NOT listed in the matrix', 200, read0, () => !listedIds.includes(M.hidden_menu_id))

  // The first save must CHANGE something (one screen fewer): a revision is a fingerprint of the rows, so a save that changes nothing leaves it as it was.
  const save1 = await call('a_admin', 'POST', '/user/save_groupwiserights_g2g', { profile_id: P.A_employee, revision: read0.json.revision, rights: matrix(viewed.slice(0, Math.max(1, viewed.length - 1)).map((id) => [id, 1])) })
  check('admin A saves the Employee role (one screen fewer); the hidden right is kept', 200, save1, (r) => r.json.data.kept_unlisted >= 1 && r.json.data.revision !== read0.json.revision)

  const save2 = await call('a_admin', 'POST', '/user/save_groupwiserights_g2g', { profile_id: P.A_employee, revision: read0.json.revision, rights: matrix(viewed.map((id) => [id, 1])) })
  check('a save made on a stale revision is refused (409)', 409, save2, (r) => r.json.code === 'stale_revision' && r.json.revision === save1.json.data.revision)

  const save3 = await call('a_admin', 'POST', '/user/save_groupwiserights_g2g', { profile_id: P.A_employee, revision: save1.json.data.revision, rights: matrix(viewed.map((id) => [id, 1])) })
  check('the same change on the fresh revision is accepted', 200, save3)

  const read1 = await call('a_admin', 'GET', '/user/ajax_groupwiserights_g2g', { profile_id: P.A_admin })
  const adminView = flat(read1.json.data).filter((n) => n.can_view === 1).map((n) => n.id)
  const screen = flat(read1.json.data).find((n) => n.access_link === '/module/organizational-management/user-management/role-and-permissions')
  const withoutScreen = adminView.filter((id) => !screen || id !== screen.id)
  check('the Administrator role cannot be saved without the Role & Permissions screen', 422, await call('a_admin', 'POST', '/user/save_groupwiserights_g2g', { profile_id: P.A_admin, revision: read1.json.revision, rights: matrix(withoutScreen.map((id) => [id, 1])) }), (r) => r.json.code === 'administrator_access')
  check('the Administrator role cannot be emptied', 422, await call('a_admin', 'POST', '/user/save_groupwiserights_g2g', { profile_id: P.A_admin, rights: [] }))

  check('a reserved name is refused', 422, await call('a_admin', 'POST', '/user/save_user_profile_g2g', { name: ' administrator ' }), (r) => r.json.code === 'reserved_name')
  check('a duplicate name is refused', 422, await call('a_admin', 'POST', '/user/save_user_profile_g2g', { name: 'rp  custom role' }), (r) => r.json.code === 'duplicate_name')
  const created = await call('a_admin', 'POST', '/user/save_user_profile_g2g', { name: '  RP Probe   Role ', description: 'made by the probe' })
  check('a role is created (name cleaned)', 200, created, (r) => r.json.data.name === 'RP Probe Role' && r.json.data.protected === false)
  const probeId = created.json && created.json.data ? created.json.data.id : 0
  check('the new role is renamed', 200, await call('a_admin', 'PUT', '/user/update_user_profile_g2g/' + probeId, { name: 'RP Probe Renamed' }), (r) => r.json.data.name === 'RP Probe Renamed')
  check('a built-in role cannot be renamed', 409, await call('a_admin', 'PUT', '/user/update_user_profile_g2g/' + P.A_employee, { name: 'Staff' }), (r) => r.json.code === 'protected_role')
  check('a built-in role cannot be deleted', 409, await call('a_admin', 'DELETE', '/user/delete_user_profile_g2g/' + P.A_employee), (r) => r.json.code === 'protected_role')
  check('a role people hold cannot be deleted', 409, await call('a_admin', 'DELETE', '/user/delete_user_profile_g2g/' + P.A_inuse), (r) => r.json.code === 'role_in_use')
  check('B\'s role cannot be deleted by A\'s administrator', 404, await call('a_admin', 'DELETE', '/user/delete_user_profile_g2g/' + P.B_employee))
  check('the probe role is deleted', 200, await call('a_admin', 'DELETE', '/user/delete_user_profile_g2g/' + probeId))
  const refData = await call('a_admin', 'GET', '/api/employees-management/reference-data')
  check('the employee form\'s role list no longer offers the deleted role (and still offers the others)', 200, refData, (r) => { const ids2 = (r.json.data.user_profiles || []).map((p) => Number(p.id)); return !ids2.includes(Number(probeId)) && ids2.includes(P.A_employee) })

  console.log('--- ASSIGNING A ROLE THROUGH THE EMPLOYEE DIRECTORY (PUT /api/employees-management/{id})')
  check('employee A cannot use the directory to change a role', 403, await call('a_employee', 'PUT', '/api/employees-management/' + S.a_inuse.user_id, { user_profile_id: P.A_admin }))
  check('HR A cannot make anyone an Administrator', 403, await call('a_hr', 'PUT', '/api/employees-management/' + S.a_inuse.user_id, { user_profile_id: P.A_admin }))
  check('HR A cannot give a role as high as HR\'s own', 403, await call('a_hr', 'PUT', '/api/employees-management/' + S.a_inuse.user_id, { user_profile_id: P.A_hr }))
  check('admin A cannot change their own role', 403, await call('a_admin', 'PUT', '/api/employees-management/' + S.a_admin.user_id, { user_profile_id: P.A_employee }))
  check('admin A cannot give a role of ANOTHER organisation', [403, 404, 422], await call('a_admin', 'PUT', '/api/employees-management/' + S.a_inuse.user_id, { user_profile_id: P.B_employee }))
  check('admin A gives A\'s person the Employee role', 200, await call('a_admin', 'PUT', '/api/employees-management/' + S.a_inuse.user_id, { user_profile_id: P.A_employee }))
  check('and puts the person back on their own role', 200, await call('a_admin', 'PUT', '/api/employees-management/' + S.a_inuse.user_id, { user_profile_id: P.A_inuse }))
  check('admin B cannot change a person of organisation A', [403, 404], await call('b_admin', 'PUT', '/api/employees-management/' + S.a_inuse.user_id, { user_profile_id: P.B_employee }))

  console.log('--- SETTINGS > ROLES AND ACCESS (GET and PUT /api/organization/roles)')
  check('employee A cannot read the Settings roles list', 403, await call('a_employee', 'GET', '/api/organization/roles'))
  check('employee A cannot change a role setting', 403, await call('a_employee', 'PUT', '/api/organization/roles/' + P.A_employee, { data_scope: 'organization' }))
  check('HR A cannot change a role setting', 403, await call('a_hr', 'PUT', '/api/organization/roles/' + P.A_employee, { data_scope: 'organization' }))
  check('admin B cannot change a role of organisation A (404)', 404, await call('b_admin', 'PUT', '/api/organization/roles/' + P.A_employee, { data_scope: 'organization' }))
  const settingsRoles = await call('a_admin', 'GET', '/api/organization/roles')
  const listNow = await call('a_admin', 'GET', '/user/ajax_user_profiles_g2g')
  const grantedBy = new Map((listNow.json.data || []).map((r) => [r.id, r.granted_screens]))
  check('admin A: Settings lists only A\'s roles, and "screens" is the same number as in the Role and Permissions list', 200, settingsRoles,
    (r) => r.json.data.roles.every((x) => [P.A_admin, P.A_hr, P.A_employee, P.A_custom, P.A_inuse].includes(x.id) && x.menu_count === grantedBy.get(x.id)))
  const landing = (r, to) => r.json.data.roles.find((x) => x.id === P.A_employee).settings.landing_page === to
  check('admin A changes the Employee role\'s landing page', 200, await call('a_admin', 'PUT', '/api/organization/roles/' + P.A_employee, { landing_page: 'last-visited' }), (r) => landing(r, 'last-visited'))
  check('and puts it back', 200, await call('a_admin', 'PUT', '/api/organization/roles/' + P.A_employee, { landing_page: 'dashboard' }), (r) => landing(r, 'dashboard'))
  check('a data scope outside the list is refused', 422, await call('a_admin', 'PUT', '/api/organization/roles/' + P.A_employee, { data_scope: 'everything' }))

  console.log('--- THE SIDEBAR FOLLOWS THE CALLER\'S OWN ROLE')
  const own = await call('a_employee', 'GET', '/user/ajax_sidebar_menu_g2g', { type: 'API', profile_id: P.A_admin })
  const ownIds = own.json && own.json.data ? flat(own.json.data).map((n) => n.id) : []
  check('employee A asking for the Administrator menu gets the Employee menu', 200, own, () => !screen || !ownIds.includes(screen.id))

  // An older audit (services/organization/role-permissions.ts) says a role with NO rights rows "is not denied, it is unfiltered": its people see every module. Fail closed or not?
  const empty = await call('a_inuse', 'GET', '/user/ajax_sidebar_menu_g2g', { type: 'API' })
  const emptyIds = empty.json && empty.json.data ? flat(empty.json.data).map((n) => n.id) : []
  check('a person on a role with NO rights rows gets an EMPTY sidebar (fail closed, not "everything")', 200, empty, () => emptyIds.length === 0)

  const failed = results.filter((r) => !r.ok)
  console.log('\n' + (results.length - failed.length) + ' of ' + results.length + ' probes as expected' + (failed.length ? '; FAILED: ' + failed.map((f) => f.name).join(' | ') : ''))
  fs.writeFileSync(path.join(__dirname, 'api-probe-report.json'), JSON.stringify({ at: new Date().toISOString(), base: BASE, results }, null, 2))
  process.exit(failed.length ? 1 : 0)
})().catch((e) => { console.error('PROBE CRASHED', e); process.exit(2) })
