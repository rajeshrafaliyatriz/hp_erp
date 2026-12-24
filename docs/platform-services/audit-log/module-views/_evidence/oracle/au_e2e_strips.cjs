/* DETECTION CHECK, REAL BROWSER, ONE PAGE PER MODULE (21 Dec 2026).
 *
 *   MSYS_NO_PATHCONV=1 node au_e2e_strips.cjs <session.json> <out-folder>
 *
 * For every module that has a module view, opens a page INSIDE that module, opens the down-arrow strip and reads where its "Audit log" entry points, WITHOUT clicking it (so the
 * shared single-threaded back end is asked for one page per module, not two). It proves the module (and the section, where the page is inside one) is detected by the platform and
 * not chosen by the person. The records themselves are proved by au_scope_check.php (the read side) and au_e2e_task.cjs (a full click-through).
 */
const lib = require('./au_e2e_lib.cjs')

const [sessionFile, outDir] = process.argv.slice(2)
let fails = 0
const check = (name, ok, detail) => { console.log((ok ? 'PASS  ' : 'FAIL  ') + name + (ok ? '' : '   <-- ' + (detail || ''))); if (!ok) fails++ }

const PAGES = [
  { module: 'task', section: null, path: '/module/task-management/my-tasks', why: 'Task Management > My Tasks' },
  { module: 'talent', section: 'recruitment', path: '/module/talent-management/recruitment', why: 'Talent Management > Recruitment' },
  { module: 'talent', section: 'onboarding', path: '/module/talent-management/onboarding', why: 'Talent Management > Onboarding' },
  { module: 'competency', section: null, path: '/module/capability-intelligence/dashboard', why: 'Capability Intelligence > Dashboard' },
  { module: 'crm', section: 'support', path: '/module/crm/support/tickets', why: 'CRM > Support > Tickets' },
  { module: 'lms', section: null, path: '/module/lms', why: 'LMS' },
  { module: 'hrms', section: null, path: '/module/hrit-solutions', why: 'HR (HRIT solutions)' },
  { module: 'hrms', section: 'leave', path: '/dashboard/leave-management', why: 'HR > Leave management (the path outside /module/)' },
  { module: 'organization', section: null, path: '/module/organizational-management', why: 'Organisation' },
]

async function main() {
  const { browser, page, log } = await lib.open(sessionFile, 'a_admin', 1440, 900)
  try {
    for (const p of PAGES) {
      let href = null
      try {
        await page.goto(lib.WEB + p.path, { waitUntil: 'commit', timeout: 420000 })
        // the strip shows after the person's rights have loaded: open it and wait for the Audit log pill
        await page.waitForTimeout(8000)
        const toggle = page.getByRole('button', { name: /toggle platform services/i }).first()
        await toggle.waitFor({ state: 'visible', timeout: 240000 })
        await toggle.click({ timeout: 30000 })
        const pill = page.getByRole('link', { name: /audit log/i }).first()
        await pill.waitFor({ state: 'visible', timeout: 240000 })
        href = await pill.getAttribute('href')
      } catch (e) {
        href = 'ERROR ' + String(e).slice(0, 120)
      }
      const wantModule = 'module=' + p.module
      const okModule = typeof href === 'string' && href.startsWith('/platform-services/audit-log') && href.includes(wantModule)
      const okSection = p.section ? (typeof href === 'string' && href.includes('section=' + p.section)) : !(typeof href === 'string' && href.includes('section='))
      check(p.why + ' -> the strip opens the Audit Log for "' + p.module + '"' + (p.section ? ' / section "' + p.section + '"' : ' (no section)'), okModule && okSection, String(href))
      await page.screenshot({ path: outDir + '/strip_' + p.module + '_' + (p.section || 'all') + '.png' }).catch(() => {})
    }
  } finally {
    await browser.close()
  }
  console.log('\n' + (fails === 0 ? 'ALL PASS' : fails + ' FAILED'))
  process.exit(fails === 0 ? 0 : 1)
}
main().catch((e) => { console.error('SCRIPT ERROR: ' + String(e).slice(0, 500)); process.exit(2) })
