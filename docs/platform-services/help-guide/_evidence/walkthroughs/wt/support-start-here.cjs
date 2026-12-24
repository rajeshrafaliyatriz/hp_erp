/* Walkthrough for guides/support/support-start-here.md. Read-only. Runs as the demo administrator of G2G Demo Branch 1 (tenant 19), Support switched on for the walk (dev only, see support-tickets.cjs).
 * It creates nothing. Every step selects the module icon again, as a reader must (the sidebar folds back to icons whenever a screen opens). Reports is named in the guide but not opened. */
module.exports = {
  slug: 'support-start-here',
  who: 'demo19_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const nav = () => page.locator('[aria-label="Primary Navigation"]').first()
    const MOD = 'Support'

    await w.step(1, 'select Support in the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar([MOD])
      await nav().getByText('Email Templates', { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
      await nav().getByText('Reports', { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      const box = await nav().boundingBox()
      await w.shot('menu', null, { clip: { x: box.x, y: box.y, width: box.width, height: Math.min(box.height, 560) } })
    })

    await w.step(2, 'open Tickets', async () => {
      await w.sidebar([MOD, 'Tickets'])
      await page.getByRole('button', { name: /Add Ticket/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.snap()
    })

    await w.step(3, 'open FAQ', async () => {
      await w.sidebar([MOD, 'FAQ'])
      await page.getByRole('button', { name: /Add FAQ/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.snap()
    })

    await w.step(4, 'open Service Contracts', async () => {
      await w.sidebar([MOD, 'Service Contracts'])
      await page.getByRole('button', { name: /Add Service Contract/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.snap()
    })

    await w.step(5, 'open Assets', async () => {
      await w.sidebar([MOD, 'Assets'])
      await page.getByRole('button', { name: /Add Asset/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.snap()
    })

    await w.step(6, 'open Organizations', async () => {
      await w.sidebar([MOD, 'Organizations'])
      await page.getByRole('button', { name: /Add Organization/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.snap()
      await w.shotTop('organizations', 520)
    })

    await w.step(7, 'open Email Templates', async () => {
      await w.sidebar([MOD, 'Email Templates'])
      await page.getByRole('button', { name: /Add Template/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.snap()
    })
  },
}
