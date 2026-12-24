/* Walkthrough for guides/hrms/hrms-start-here.md. Read-only. Runs as the demo administrator of G2G Demo Branch 1 (tenant 19), where HRIT Management was switched on with hg_enable_module.cjs on 22 Dec. */
module.exports = {
  slug: 'hrms-start-here',
  who: 'demo19_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const navClip = async (name, height = 560) => {
      const box = await page.locator('[aria-label="Primary Navigation"]').first().boundingBox()
      await w.shot(name, null, { clip: { x: box.x, y: box.y, width: Math.min(box.width + 260, 520), height } })
    }
    const navText = async () => (await page.locator('[aria-label="Primary Navigation"]').first().innerText()).replace(/\s+/g, ' ').trim().slice(0, 1800)

    await w.step(1, 'select HRIT Management in the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['HRIT Management'])
      await page.getByText('Leave management').first().waitFor({ state: 'visible', timeout: 120000 })
      await w.settleNow()
      w.notes.push('VERIFIED step 1 sidebar text: ' + (await navText()))
      await navClip('menu')
    })
    await w.step(2, 'open Attendance Management', async () => {
      await w.sidebar(['Attendance Management'])
      await w.settleNow()
      w.notes.push('VERIFIED step 2 sidebar text: ' + (await navText()))
    })
    await w.step(3, 'open Leave management', async () => {
      await w.sidebar(['Leave management'])
      await w.settleNow()
      w.notes.push('VERIFIED step 3 sidebar text: ' + (await navText()))
      await navClip('leave', 760)
    })
    await w.step(4, 'open Payroll Management', async () => {
      await w.sidebar(['Payroll Management'])
      await w.settleNow()
      w.notes.push('VERIFIED step 4 sidebar text: ' + (await navText()))
    })
    await w.step(5, 'open Expense Management', async () => {
      await w.sidebar(['Expense Management'])
      await w.settleNow()
      w.notes.push('VERIFIED step 5 sidebar text: ' + (await navText()))
    })
    await w.step(6, 'My HR and Travel Visit are single screens', async () => { await w.settleNow() })
    await w.step(7, 'set up before you use', async () => { await w.settleNow() })
  },
}
