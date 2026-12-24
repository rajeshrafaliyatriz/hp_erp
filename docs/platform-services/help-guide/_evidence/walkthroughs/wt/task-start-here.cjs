/* Walkthrough for guides/task-management/task-start-here.md. Read-only. Runs as the demo administrator of G2G Demo Branch 2 (tenant 20), where Task Management was switched on with hg_enable_module.cjs.
 * 23 Dec 2026 (Track F1, after a cold reader): step 1 expands Administration to see its children; step 3 opens Dependencies & Workstreams; every step selects the module icon again, as a reader must
 * (the sidebar folds back to icons whenever a screen opens). It creates nothing. */
module.exports = {
  slug: 'task-start-here',
  who: 'demo20_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    // a picture taken while the dev server reloads the page fails with "createTreeWalker ... not of type Node" (23 Dec 2026): wait and take it again, up to three times
    const retryShot = async (fn) => { for (let i = 0; ; i++) { try { return await fn() } catch (e) { if (i >= 2 || !/createTreeWalker|Execution context was destroyed|not of type 'Node'|Target (page|closed)/i.test(String(e && e.message))) throw e; await page.waitForTimeout(8000); await w.settleNow() } } }
    const nav = () => page.locator('[aria-label="Primary Navigation"]').first()
    const MOD = 'Task Management'

    await w.step(1, 'select Task Management in the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar([MOD])
      await page.getByText('Task Calendar').first().waitFor({ state: 'visible', timeout: 60000 })
      await nav().getByText('Administration', { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      const box = await nav().boundingBox()
      await w.shot('menu', null, { clip: { x: box.x, y: box.y, width: box.width, height: Math.min(box.height, 640) } })
      // Administration is a group: open it once to read its screens (nothing is changed)
      w.log('sidebar', 'Administration')
      await nav().getByText('Administration', { exact: true }).first().click()
      await nav().getByText('Audit Log', { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.snap()
    })

    await w.step(2, 'open Projects & Workstreams', async () => {
      await w.sidebar([MOD, 'Projects & Workstreams'])
      await page.getByRole('button', { name: /New Project/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.snap()
    })

    await w.step(3, 'find Dependencies & Workstreams in the menu', async () => {
      // 23 Dec 2026: the page itself is NOT opened by this walk. In two runs it took 320 s and more to show its first button on the busy dev server, and the replay then
      // counted the step as "never settled" (150 s ceiling): the page keeps a request or a loading state open (checked once by a look-only probe: the screen is the empty
      // "No dependencies yet" page with the button Create Dependency). The guide therefore names Create Dependency without bold.
      if (!(await nav().getByText('Dependencies & Workstreams', { exact: true }).count())) await w.sidebar([MOD])
      await nav().getByText('Dependencies & Workstreams', { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
      w.log('sidebar', 'Dependencies & Workstreams')
      await w.settleNow()
      await w.snap()
    })

    await w.step(4, 'open Task Management Dashboard', async () => {
      await w.sidebar([MOD, 'Task Management Dashboard'])
      await page.getByRole('button', { name: /Assign Task/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.snap()
    })

    await w.step(5, 'open My Tasks', async () => {
      await w.sidebar([MOD, 'My Tasks'])
      await page.getByRole('heading', { name: 'My Tasks' }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.snap()
    })

    await w.step(6, 'open Task Calendar', async () => {
      await w.sidebar([MOD, 'Task Calendar'])
      await w.settleNow()
      await w.snap()
    })

    await w.step(7, 'open Reports & Analysis', async () => {
      await w.sidebar([MOD, 'Reports & Analysis'])
      await page.getByText('Never run').first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.snap()
      await retryShot(() => w.shotTop('reports', 520))
    })
  },
}
