/* D10 on the REAL screens (14 Dec 2026): the shell's "no access" screen and "no screens yet" screen, in real Chromium, against the real g2gv0 dev server (http://localhost:3000)
 * and the real Laravel back end (http://127.0.0.1:8000, DEV database), as the throwaway people of the sentinel organisation 99001 seeded by rp_e2e_seed.php.
 *
 *   node rp_browser_d10.cjs <session-file.json>
 *
 * People: a_admin (Administrator), a_hr (HR: holds menus 1, 2, 3, 4, 5, 7 and nothing else), a_employee (the same six + a hidden row), a_inuse (a role with NO rights row at all).
 * The screen under test is Role and Permissions (the HR and Employee roles do not hold View on it, though they hold User Management and Employee Directory); a screen they DO hold is Organization Profile.
 * A person is signed in by injecting a real Sanctum token (rp_browser_lib.cjs); the login form is not part of this check. Tokens never appear in any output.
 * It changes one thing, and puts it back: View on Role and Permissions for the HR role (rp_d1_logcheck.php grant / revoke).
 */
const { launch, signedIn, sleep, WEB, SCREEN, fs, path } = require('./rp_browser_lib.cjs')
const { execFileSync } = require('child_process')

const S = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'))
const MANIFEST = JSON.parse(fs.readFileSync(path.join(__dirname, 'rp_e2e_manifest.json'), 'utf8'))
const OUT = path.join(__dirname, 'screens')
const HELD = '/module/organizational-management/organization-setup/organization-profile'
const LOOK = { a_admin: ['Admin', 'administrator'], a_hr: ['HR', 'hr_manager'], a_employee: ['Employee', 'employee'], a_inuse: ['RP In Use Role', null] }
for (const [k, v] of Object.entries(LOOK)) { S[k].profile_name = v[0]; S[k].role_key = v[1] }

const NO_ACCESS = /You don't have access to this screen/
const NO_SCREENS = /Your role has no screens yet/

let pass = 0
let fail = 0
function check(id, name, ok, detail) {
  if (ok) pass++; else fail++
  console.log((ok ? 'PASS ' : 'FAIL ') + id + ' ' + name + (ok ? '' : '   <-- ' + (detail || '')))
}

const grant = (who) => execFileSync('php', [path.join(__dirname, 'rp_d1_logcheck.php'), 'grant', String(S[who].profile_id), SCREEN], { encoding: 'utf8' })
const revoke = (who) => execFileSync('php', [path.join(__dirname, 'rp_d1_logcheck.php'), 'revoke', String(S[who].profile_id), SCREEN], { encoding: 'utf8' })

// What HR and Employee hold, View only. The seed gave them six module headings and no screen, and the server then sends an EMPTY sidebar (a module with no screen under it is dropped),
// which would make this check about the wrong thing. They hold Organization Profile (under Organization Setup) and Employee Directory (under User Management), and NOT Role and Permissions.
const BASELINE = [
  '/module/organizational-management',
  '/module/organizational-management/organization-setup',
  HELD,
  '/module/organizational-management/user-management',
  '/module/organizational-management/user-management/employee-directory',
]
const grantView = (who, link) => execFileSync('php', [path.join(__dirname, 'rp_d1_logcheck.php'), 'grantview', String(S[who].profile_id), link], { encoding: 'utf8' })

/** How many top-level modules the server puts in this person's sidebar (the shell's "has screens" fact). */
async function sidebarModules(who) {
  const res = await fetch('http://127.0.0.1:8000/user/ajax_sidebar_menu_g2g?type=API', { headers: { Authorization: 'Bearer ' + S[who].token, Accept: 'application/json' } })
  const json = await res.json()
  return Array.isArray(json.data) ? json.data.length : -1
}

/** The visible text of the page. */
const textOf = async (page) => ((await page.evaluate(() => document.body.innerText)) || '')

/** Waits (up to `ms`) until `re` shows in the page text. Never gives up early: on this set-up a page needs a minute or more (a single-threaded back end, a remote database, 2 to 4 s a call). */
async function waitFor(page, re, ms) {
  const end = Date.now() + ms
  let text = ''
  while (Date.now() < end) {
    text = await textOf(page)
    if (re.test(text)) return [true, text, await page.locator('[class*="animate-pulse"]').count()]
    await sleep(1500)
  }
  return [false, text, await page.locator('[class*="animate-pulse"]').count()]
}

/** Waits until a condition on the session's recorded responses holds, or `ms` is up. */
async function until(cond, ms) {
  const end = Date.now() + ms
  while (Date.now() < end) {
    if (cond()) return true
    await sleep(1000)
  }
  return cond()
}

/** A held screen: the menu came, the shell asked the server which screens are refused, then a few seconds more for the screen (or a late refusal) to show. */
async function heldScreen(s, ms = 150000) {
  await until(() => s.sidebarOk, ms)
  await until(() => s.answered, ms)
  await sleep(6000)
  return textOf(s.page)
}

async function open(browser, who, url, opts = {}) {
  const s = await signedIn(browser, S[who])
  const calls = []
  const state = { sidebarOk: false, answered: false }
  s.page.on('request', (r) => { try { const u = new URL(r.url()); if (/\/user\/(ajax_user_profiles_g2g|ajax_groupwiserights_g2g|ajax_screen_access_g2g|ajax_sidebar_menu_g2g)/.test(u.pathname)) calls.push(u.pathname.replace(/^.*\/user\//, '/user/')) } catch { /* ignore */ } })
  s.page.on('response', (r) => {
    try {
      const u = new URL(r.url())
      if (/\/user\/ajax_sidebar_menu_g2g/.test(u.pathname) && r.status() === 200) state.sidebarOk = true
      if (/\/user\/ajax_screen_access_g2g/.test(u.pathname)) state.answered = true
    } catch { /* ignore */ }
  })
  if (opts.screenAccessStatus) {
    await s.page.route('**/user/ajax_screen_access_g2g**', (route) => route.fulfill({ status: opts.screenAccessStatus, contentType: 'application/json', headers: { 'access-control-allow-origin': '*' }, body: '{"message":"not found"}' }))
  }
  await s.page.goto(WEB + url, { waitUntil: 'domcontentloaded', timeout: 180000 })
  return { ...s, calls, get sidebarOk() { return state.sidebarOk }, get answered() { return state.answered } }
}

;(async () => {
  const browser = await launch()
  try {
    // P0  the people are what this check says they are
    for (const who of ['a_hr', 'a_employee']) for (const link of BASELINE) grantView(who, link)
    check('P0a', 'HR has a non-empty sidebar (screens under two modules, none of them Role and Permissions)', (await sidebarModules('a_hr')) > 0, await sidebarModules('a_hr'))
    check('P0b', 'the employee has a non-empty sidebar', (await sidebarModules('a_employee')) > 0, await sidebarModules('a_employee'))
    check('P0c', 'the role with no rights row at all has an EMPTY sidebar', (await sidebarModules('a_inuse')) === 0, await sidebarModules('a_inuse'))

    // T1  the administrator opens Role and Permissions: the screen, not the no-access screen
    {
      const s = await open(browser, 'a_admin', SCREEN)
      const [found, text] = await waitFor(s.page, /Add role|Save changes|Discard|screens granted/i, 180000)
      await sleep(3000)
      await s.page.screenshot({ path: path.join(OUT, 'd10-1-admin-opens-the-screen.png') })
      check('T1a', 'the Administrator opens Role and Permissions (the roles list and the matrix show)', found && !NO_ACCESS.test(await textOf(s.page)), text.replace(/\s+/g, ' ').slice(0, 160))
      check('T1b', '... and the screen asked for its own data', s.calls.includes('/user/ajax_user_profiles_g2g'), s.calls.join(','))
      await s.context.close()
    }

    // T2 / T3  HR types the address of a screen the role does not hold
    for (const [id, who, label] of [['T2', 'a_hr', 'HR'], ['T3', 'a_employee', 'an employee']]) {
      const s = await open(browser, who, SCREEN)
      const [found, text, pulses] = await waitFor(s.page, NO_ACCESS, 180000)
      await sleep(4000)
      const after = await textOf(s.page)
      await s.page.screenshot({ path: path.join(OUT, `d10-${id.toLowerCase()}-${who}-denied.png`) })
      check(id + 'a', `${label} who types the address of Role and Permissions is told: You don't have access to this screen`, found, text.replace(/\s+/g, ' ').slice(0, 200))
      check(id + 'b', '... with the way back ("Back to my screens") and the sentence naming Role & Permissions', /Back to my screens/.test(after) && /Role & Permissions/.test(after), after.replace(/\s+/g, ' ').slice(0, 200))
      check(id + 'c', '... no grey placeholder blocks are left on the page', (await s.page.locator('[class*="animate-pulse"]').count()) === 0, 'pulse blocks: ' + pulses)
      check(id + 'd', '... the sidebar of the role was read (it is still there)', s.sidebarOk)
      check(id + 'e', '... and the screen was never mounted: it made no call of its own', !s.calls.includes('/user/ajax_user_profiles_g2g') && !s.calls.includes('/user/ajax_groupwiserights_g2g'), s.calls.join(','))
      await s.context.close()
    }

    // T4  the screens the role DOES hold still open
    for (const [id, who] of [['T4a', 'a_hr'], ['T4b', 'a_employee']]) {
      const s = await open(browser, who, HELD)
      const text = await heldScreen(s)
      await s.page.screenshot({ path: path.join(OUT, `d10-${id.toLowerCase()}-${who}-held.png`) })
      check(id, `${who === 'a_hr' ? 'HR' : 'an employee'} opens Organization Profile, a screen the role holds: the answer came and it is not refused`, s.answered && !NO_ACCESS.test(text) && !NO_SCREENS.test(text), text.replace(/\s+/g, ' ').slice(0, 160))
      await s.context.close()
    }

    // T5  the landing page is nobody's refusal
    {
      const s = await open(browser, 'a_hr', '/dashboard')
      await until(() => s.sidebarOk, 180000)
      await sleep(15000)
      const text = await textOf(s.page)
      await s.page.screenshot({ path: path.join(OUT, 'd10-5-hr-dashboard.png') })
      check('T5', 'the dashboard (not a /module/ screen) is never judged: no "no access" screen for HR', !NO_ACCESS.test(text) && s.sidebarOk, text.replace(/\s+/g, ' ').slice(0, 160))
      await s.context.close()
    }

    // T6  a role with no screen at all
    {
      const s = await open(browser, 'a_inuse', HELD)
      const [found, text, pulses] = await waitFor(s.page, NO_SCREENS, 180000)
      await sleep(3000)
      const after = await textOf(s.page)
      await s.page.screenshot({ path: path.join(OUT, 'd10-6-no-screens-yet.png') })
      check('T6a', 'a person whose role has no screen is told: Your role has no screens yet', found, text.replace(/\s+/g, ' ').slice(0, 200))
      check('T6b', '... no grey placeholder blocks for ever, and no button that leads nowhere', (await s.page.locator('[class*="animate-pulse"]').count()) === 0 && !/Back to my screens/.test(after), `pulses ${pulses}`)
      await s.context.close()
    }

    // T7  the answer cannot be had (an older server): the screen opens as it always did, and its own API answers for it
    {
      const s = await open(browser, 'a_hr', SCREEN, { screenAccessStatus: 404 })
      await until(() => s.sidebarOk, 180000)
      await until(() => s.answered, 180000)
      await until(() => s.calls.includes('/user/ajax_user_profiles_g2g'), 120000)
      await sleep(5000)
      const text = await textOf(s.page)
      await s.page.screenshot({ path: path.join(OUT, 'd10-7-fail-open.png') })
      check('T7a', 'when the screen-access call answers 404 the shell does NOT block the screen (fail open)', s.answered && !NO_ACCESS.test(text) && !NO_SCREENS.test(text), text.replace(/\s+/g, ' ').slice(0, 200))
      check('T7b', '... the screen mounted and asked its own API, which is the real gate', s.calls.includes('/user/ajax_user_profiles_g2g'), s.calls.join(','))
      await s.context.close()
    }

    // T8  the administrator gives the HR role View on the screen: a fresh load opens it
    try {
      grant('a_hr')
      const s = await open(browser, 'a_hr', SCREEN)
      await until(() => s.sidebarOk, 180000)
      await until(() => s.answered, 180000)
      await until(() => s.calls.includes('/user/ajax_user_profiles_g2g'), 120000)
      await sleep(4000)
      const text = await textOf(s.page)
      await s.page.screenshot({ path: path.join(OUT, 'd10-8-after-grant.png') })
      check('T8', 'once the role holds View on Role and Permissions the same address opens the screen (no stale refusal)', !NO_ACCESS.test(text) && s.calls.includes('/user/ajax_user_profiles_g2g'), text.replace(/\s+/g, ' ').slice(0, 160))
      await s.context.close()
    } finally {
      revoke('a_hr')
    }
  } finally {
    await browser.close().catch(() => {})
  }
  console.log(`\n${pass} passed, ${fail} failed`)
  process.exit(fail ? 1 : 0)
})().catch((e) => { console.error('ERROR', String(e).replace(/token=[^&\s]+/g, 'token=***').slice(0, 800)); process.exit(1) })
