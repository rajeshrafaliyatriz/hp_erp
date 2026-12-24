/* Walkthrough for guides/capability-intelligence/cap-start-here.md. Read-only (creates nothing). Runs as the demo administrator of G2G Demo Branch 2 (dev tenant 20; Capability Intelligence is on).
 * It opens the module in the sidebar and expands each group in turn so the replay can see every screen name. 22 Dec 2026 (Track D2). 23 Dec: step 6 opens Approvals & Audit Trail (Track F1). */
const { mainReady } = require('./talent-common.cjs')
module.exports = {
  slug: 'cap-start-here',
  who: 'demo20_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const nav = () => page.locator('[aria-label="Primary Navigation"]').first()
    const navShot = async (name, h = 520) => {
      const box = await nav().boundingBox()
      await w.shot(name, null, { clip: { x: box.x, y: box.y, width: box.width, height: Math.min(h, box.height) } })
    }
    await w.step(1, 'select the Capability Intelligence icon', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Capability Intelligence'])
      await nav().getByText('Approvals & Audit Trail').first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await navShot('menu', 440)
    })
    await w.step(2, 'select Capability Model', async () => {
      await w.sidebar(['Capability Intelligence', 'Capability Model'])
      await nav().getByText('Role Explorer').first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await navShot('model', 560)
    })
    await w.step(3, 'open Roles, Tasks & Skills', async () => {
      await w.sidebar(['Capability Intelligence', 'Capability Model', 'Roles, Tasks & Skills'])
      await page.getByRole('button', { name: 'Add Job Role' }).first().waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
    })
    await w.step(4, 'select Assess & Review', async () => {
      await w.sidebar(['Capability Intelligence', 'Assess & Review'])
      await nav().getByText('Capability Progress').first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await navShot('assess', 640)
    })
    await w.step(5, 'select Gaps & Development', async () => {
      await w.sidebar(['Capability Intelligence', 'Gaps & Development'])
      await nav().getByText('Development & Career Paths').first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await navShot('gaps', 700)
    })
    await w.step(6, 'open Approvals & Audit Trail', async () => {
      // 23 Dec 2026 (Track F1): a reader OPENS this screen, and the sidebar then folds back to icons, so step 7 has to select the icon again; the walk now does the same
      await nav().getByText('Approvals & Audit Trail').first().waitFor({ state: 'visible', timeout: 60000 })
      await w.sidebar(['Capability Intelligence', 'Approvals & Audit Trail'])
      await page.getByRole('tab', { name: 'Approvals', exact: true }).first().waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      await w.snap()
    })
    await w.step(7, 'select My Growth', async () => {
      await w.sidebar(['Capability Intelligence', 'My Growth'])
      await nav().getByText('My Competency Assessment').first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await navShot('growth', 760)
    })
  },
}
