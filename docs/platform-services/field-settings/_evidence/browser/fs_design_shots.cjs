/* DESIGN SHOTS (15 Dec 2026): the screens of this feature as they are rendered NOW, at 1440, 1024 and 390 px, for the Unslop audit and the before / after ledger (`_evidence/design/`). Look-only: it opens
 * pages and takes screenshots, and presses "Add field" to show the panel (nothing is saved). Screenshots go OUTSIDE the repository (D:/dev/fs-browser-2026-12-15/design-<tag>/).
 *
 *   node Docs/platform-services/field-settings/_evidence/browser/fs_design_shots.cjs <tag>        tag is "before" (first render of the audit) or "after" (after the fixes)
 */
const lib = require('./fs_browser_lib.cjs')

const tag = process.argv[2] || 'before'
const DIR = `${lib.SHOTS}/design-${tag}`
lib.fs.mkdirSync(DIR, { recursive: true })
const DIRECTORY = ['/module/organizational-management/user-management/employee-directory', '/organization/employees']
const EDITOR = '/platform-services/fields-configuration'
const out = { tag, shots: [], axe: {}, measure: {} }

async function shoot(page, name, width) {
  const file = `${DIR}/${name}-${width}.png`
  await page.screenshot({ path: file, fullPage: false })
  out.shots.push(file)
}

async function main() {
  const browser = await lib.launch()
  try {
    for (const width of [1440, 1024, 390]) {
      const { page } = await lib.signedIn(browser, 'a_admin', width, width === 390 ? 844 : 900)
      await lib.open(page, EDITOR, 'text=Add your own questions to a form')
      await lib.sleep(1500)
      await shoot(page, 'editor', width)
      out.measure[`editor-${width}`] = await lib.measure(page)
      if (width === 1440) out.axe.editor = (await lib.axe(page)).filter((v) => v.impact === 'serious' || v.impact === 'critical')

      const offered = page.getByText('Offered by the platform', { exact: true }).first()
      if (await offered.count()) {
        await offered.scrollIntoViewIfNeeded()
        await lib.sleep(300)
        await shoot(page, 'offered-strip', width)
        out.measure[`offered-${width}`] = await lib.measure(page)
      }

      // The panel that opens on "Add field": nothing is saved, it is closed again.
      const add = page.getByRole('button', { name: /Add field to/ }).first()
      if (await add.count()) {
        await add.click()
        await page.getByRole('dialog').waitFor({ timeout: 20000 }).catch(() => {})
        await lib.sleep(800)
        await shoot(page, 'editor-panel', width)
        out.measure[`panel-${width}`] = await lib.measure(page)
        if (width === 1440) out.axe.panel = (await lib.axe(page)).filter((v) => v.impact === 'serious' || v.impact === 'critical')
        await page.keyboard.press('Escape')
      }
      await page.context().close()
    }

    for (const width of [1440, 1024, 390]) {
      const { page } = await lib.signedIn(browser, 'a_hr', width, width === 390 ? 844 : 900)
      let opened = false
      for (const route of DIRECTORY) { try { await lib.open(page, route, 'button:has-text("Add Employee")', 120000); opened = true; break } catch { /* next */ } }
      if (!opened) continue
      await page.waitForSelector('table tbody tr', { timeout: 60000 }).catch(() => {})
      await lib.sleep(2500)
      await shoot(page, 'directory', width)
      out.measure[`directory-${width}`] = await lib.measure(page)

      const addEmployee = page.getByRole('button', { name: /^Add Employee$/i }).first()
      if (await addEmployee.count()) {
        await addEmployee.click()
        await page.locator('#add-first_name').waitFor({ timeout: 60000 })
        await page.locator('#add-first_name').fill('Design')
        await page.locator('#add-last_name').fill('Pass')
        await page.locator('#add-email').fill(`design.pass.${Date.now()}@fs-test.invalid`)
        await page.getByRole('button', { name: /^Next Step$/i }).click()
        await page.getByText('Union member number', { exact: true }).waitFor({ timeout: 60000 }).catch(() => {})
        await lib.sleep(600)
        await shoot(page, 'add-employee-custom-step', width)
        out.measure[`add-employee-custom-${width}`] = await lib.measure(page)
      }
      await page.context().close()
    }
  } finally {
    await browser.close()
    lib.fs.writeFileSync(`${DIR}/design-shots.json`, JSON.stringify(out, null, 2))
    console.log(`${out.shots.length} screenshots in ${DIR}`)
    for (const [k, v] of Object.entries(out.measure)) console.log(' ', k, 'small targets:', v.smallCount, '| sideways scroll:', v.horizontalScroll)
    for (const [k, v] of Object.entries(out.axe)) console.log('  axe', k, JSON.stringify(v.map((x) => `${x.id}:${x.first}`)).slice(0, 300))
  }
}

main()
