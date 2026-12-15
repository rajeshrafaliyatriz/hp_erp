/* D1 on the REAL stack (14 Dec 2026): the menu-rights check on a write route, through a real `php -S` Laravel server, real Sanctum tokens, the DEV database, the throwaway people of
 * the two sentinel organisations seeded by rp_e2e_seed.php. One write is used throughout: PATCH api/employees-management/{id}/status with status=1 on a throwaway person who is
 * already active - a no-op for the data, but the controller stamps `updated_by`, which is the proof that the controller did (or did not) run.
 *
 *   node rp_d1_realstack_probe.cjs <session-file.json> <phase>
 *
 * Phases (the server is restarted between them by the caller, with the environment named):
 *   shadow        MENU_RIGHTS_MODE unset (the shipped default): nothing is refused, what WOULD be refused is counted
 *   enforce-rule  MENU_RIGHTS_ENFORCE_RULES=employee-directory (mode still shadow): that one rule refuses, with 403 menu_right_denied
 *   off           MENU_RIGHTS_MODE=off: the kill switch, nothing refused and nothing counted
 *
 * Needs the server on 127.0.0.1:8000. Tokens never appear in any output. Exits 1 when a check fails.
 */
const fs = require('fs')
const path = require('path')
const { execFileSync } = require('child_process')

const API = 'http://127.0.0.1:8000'
const LINK = '/module/organizational-management/user-management/employee-directory'
const HELPER = path.join(__dirname, 'rp_d1_logcheck.php')
const MANIFEST = JSON.parse(fs.readFileSync(path.join(__dirname, 'rp_e2e_manifest.json'), 'utf8'))

const S = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'))
const phase = process.argv[3]
if (!['shadow', 'enforce-rule', 'off'].includes(phase)) { console.error('phase: shadow | enforce-rule | off'); process.exit(2) }

const php = (...args) => execFileSync('php', [HELPER, ...args], { encoding: 'utf8' }).trim()
const NUM = ['tenant', 'profile_id', 'menu_id', 'hits', 'last_status', 'id']
const logRows = () => JSON.parse(php('log')).map((r) => { for (const k of NUM) if (r[k] !== null && r[k] !== undefined) r[k] = Number(r[k]); return r })
const hrProfile = MANIFEST.profile_ids.A_hr
const target = S.a_employee.user_id

let pass = 0
let fail = 0
function check(name, ok, detail) {
  if (ok) pass++; else fail++
  console.log((ok ? 'PASS ' : 'FAIL ') + name + (ok ? '' : '   <-- ' + (detail || '')))
}

async function patch(who) {
  const res = await fetch(`${API}/api/employees-management/${target}/status`, {
    method: 'PATCH',
    headers: { Authorization: 'Bearer ' + S[who].token, Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({ status: 1 }),
  })
  let json = null
  try { json = await res.json() } catch { /* not json */ }
  return { status: res.status, json }
}

const touched = () => php('user', String(target))
const stamp = () => { const v = JSON.parse(touched()).updated_by; return v === null ? null : Number(v) }
const refusalRows = (mode) => logRows().filter((r) => r.rule === 'employee-directory' && r.mode === mode && r.profile_id === hrProfile)
const seen = () => logRows().filter((r) => r.mode === 'seen' && r.rule === 'employee-directory').reduce((n, r) => n + r.hits, 0)

;(async () => {
  php('resetuser', String(target))

  if (phase === 'shadow') {
    const before = seen()

    let r = await patch('a_hr')
    check('shadow: HR (a role with no right on the Employee Directory) is NOT refused: 200', r.status === 200, r.status)
    check('shadow: ... and the controller ran (updated_by was stamped)', stamp() === S.a_hr.user_id, touched())
    let rows = refusalRows('shadow')
    check('shadow: the refusal that would have happened is counted once (rule, role, PATCH, edit)', rows.length === 1 && rows[0].hits === 1 && rows[0].action === 'edit' && rows[0].method === 'PATCH' && rows[0].last_status === 200, JSON.stringify(rows))
    check('shadow: the route is stored without the record id', rows.length === 1 && rows[0].route === 'api/employees-management/{id}/status', rows[0] && rows[0].route)

    php('resetuser', String(target))
    r = await patch('a_hr')
    rows = refusalRows('shadow')
    check('shadow: the same call again is the SAME row with hits = 2', r.status === 200 && rows.length === 1 && rows[0].hits === 2, JSON.stringify(rows))

    php('resetuser', String(target))
    r = await patch('a_admin')
    check('shadow: an administrator passes and is not counted', r.status === 200 && refusalRows('shadow').length === 1 && logRows().filter((x) => x.profile_id === S.a_admin.profile_id && x.mode !== 'seen').length === 0, r.status)

    r = await patch('a_employee')
    check('shadow: an employee is refused by the route\'s own gate (profile:admin,hr), as before', r.status === 403 && !(r.json && r.json.code === 'menu_right_denied'), JSON.stringify(r))
    check('shadow: ... and that failed request is evaluated but NOT counted as a would-be refusal', logRows().filter((x) => x.profile_id === S.a_employee.profile_id && x.mode !== 'seen').length === 0)

    php('grant', String(hrProfile), LINK)
    php('resetuser', String(target))
    r = await patch('a_hr')
    rows = refusalRows('shadow')
    check('shadow: once the role HOLDS Edit on the screen the same call is allowed and not counted again (still hits = 2)', r.status === 200 && rows.length === 1 && rows[0].hits === 2, JSON.stringify(rows))
    php('revoke', String(hrProfile), LINK)

    check('shadow: every evaluated write is counted (5 evaluated: HR x3, admin, employee)', seen() - before === 5, seen() - before)
  }

  if (phase === 'enforce-rule') {
    const before = logRows().filter((r) => r.mode === 'enforced').length

    let r = await patch('a_hr')
    check('enforce: HR without the right gets 403', r.status === 403, r.status)
    check('enforce: ... with the code menu_right_denied and the rule named', r.json && r.json.code === 'menu_right_denied' && r.json.rule === 'employee-directory' && r.json.status === false && r.json.status_code === 0, JSON.stringify(r.json))
    check('enforce: ... and the controller did NOT run (updated_by is still empty)', stamp() === null, touched())
    const rows = refusalRows('enforced')
    check('enforce: the refusal is counted as enforced (hits = 1, status 403)', rows.length === 1 && rows[0].hits === 1 && rows[0].last_status === 403 && logRows().filter((x) => x.mode === 'enforced').length === before + 1, JSON.stringify(rows))

    r = await patch('a_admin')
    check('enforce: an administrator still passes', r.status === 200, r.status)

    php('grant', String(hrProfile), LINK)
    php('resetuser', String(target))
    r = await patch('a_hr')
    check('enforce: the same HR role passes the moment the administrator gives it Edit on the screen', r.status === 200 && stamp() === S.a_hr.user_id, r.status)
    php('revoke', String(hrProfile), LINK)

    r = await patch('a_hr')
    check('enforce: ... and is refused again when the right is taken away (no restart, no cache)', r.status === 403, r.status)
  }

  if (phase === 'off') {
    const before = JSON.stringify(logRows())

    const r = await patch('a_hr')
    check('off: the kill switch lets the write through: 200', r.status === 200, r.status)
    check('off: ... the controller ran', stamp() === S.a_hr.user_id, touched())
    check('off: ... and nothing at all was written to the log', JSON.stringify(logRows()) === before)
  }

  php('resetuser', String(target))
  console.log(`\n${pass} passed, ${fail} failed (phase ${phase})`)
  process.exit(fail ? 1 : 0)
})().catch((e) => { console.error('ERROR', String(e).replace(/Bearer [A-Za-z0-9|]+/g, 'Bearer ***').slice(0, 600)); process.exit(1) })
