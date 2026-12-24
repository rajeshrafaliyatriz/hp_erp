/* The same records on every surface, and the old leave screens deferring to the new one (Master Setup proof, 21 Dec 2026).
 *   MS_WEB=http://localhost:3080 node ms_ui_surfaces.cjs
 * For Org A (policy ON), Org D (never turned on), Org E (a brand-new organisation made by the real provisioner) and Hari HR (a module-row-only right), it opens:
 *   1. the central page, 2. the HRMS strip (?module=hrms), 3. Leave Configuration with its sixth tab, 4. Leave Types (the quota and carry-forward), 5. Entitlements,
 * takes a screenshot of each, and prints the sentences it can see. Never prints a token or a URL query. */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')
const OUT = path.join(__dirname, 'shots')
const CONFIG = '/module/hrit-solutions/leave-management/leave-configuration'

async function visit(who, label, url, needle, after) {
  const { browser, page, log } = await open(who, 1440, 900)
  const result = { who, label, ok: false, text: '' }
  try {
    await page.goto(WEB + url, { waitUntil: 'domcontentloaded', timeout: 180000 })
    result.ok = await waitText(page, needle, 150000)
    await settle(page)
    if (after) await after(page)
    await page.screenshot({ path: path.join(OUT, `ui-surface-${who}-${label}.png`) })
    result.text = (await text(page, 6000)).replace(/\n+/g, ' | ')
  } catch (e) {
    result.text = 'ERROR ' + String(e).slice(0, 300)
  }
  result.errors = log.errors.slice(0, 3)
  await browser.close()
  return result
}

const show = (r, pattern, width = 700) => {
  const at = r.text.search(pattern)
  console.log(`[${r.who} ${r.label}] loaded=${r.ok}${r.errors.length ? ' errors=' + r.errors.join(' ; ') : ''}  ` + (at >= 0 ? r.text.slice(at, at + width) : r.text.slice(0, 400)))
}

;(async () => {
  // 1 and 2: the same area, central and on the HRMS strip
  show(await visit('a_admin', 'central', '/platform-services/master-setup', 'Leave policy'), /Leave policy/)
  show(await visit('a_admin', 'hrms-strip', '/platform-services/master-setup?module=hrms', 'Leave policy'), /Leave policy/)

  // 3: Leave Configuration gets a sixth tab, and the tab is the same screen
  show(await visit('a_admin', 'config-tab', CONFIG + '?tab=leave-policy', 'Leave policy'), /Configuration/, 900)

  // 4: Leave Types: the quota and carry forward say where they are set while the policy is on
  show(await visit('a_admin', 'leave-types-edit', CONFIG, 'Leave Types', async (page) => {
    await page.getByRole('button', { name: /edit/i }).first().click().catch(() => {})
    await page.waitForTimeout(1500)
  }), /Annual Quota|Set in Leave policy/, 900)

  // 5: Entitlements: read-only under one banner
  show(await visit('a_admin', 'entitlements', CONFIG + '?tab=entitlements', 'Entitlements', async (page) => {
    await page.getByRole('tab', { name: 'Entitlements' }).click().catch(() => {})
    await page.waitForTimeout(2500)
  }), /Entitlements/, 900)

  // the organisation that never turned it on: the old way, unchanged (the sixth tab is there; the old tabs are editable)
  show(await visit('d_admin', 'config', CONFIG, 'Leave Types', async (page) => {
    await page.getByRole('button', { name: /edit/i }).first().click().catch(() => {})
    await page.waitForTimeout(1500)
  }), /Configuration/, 900)

  // a person with the module row only (view): reads, cannot change
  show(await visit('a_hr', 'central', '/platform-services/master-setup?module=hrms', 'Leave policy'), /Leave policy/, 500)

  // a brand-new organisation: its Administrator can open Master Setup at once
  show(await visit('e_admin', 'central', '/platform-services/master-setup', 'Leave policy'), /Leave policy/, 500)
})()
