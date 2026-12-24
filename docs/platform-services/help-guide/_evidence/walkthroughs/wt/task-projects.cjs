/* Walkthrough for guides/task-management/task-projects.md. Runs as the demo administrator of G2G Demo Branch 2 (tenant 20; Task Management switched on with hg_enable_module.cjs).
 * Creates the example project and one workstream through the four-step wizard. */
const NAME = 'Customer Support Revamp'
module.exports = {
  slug: 'task-projects',
  who: 'demo20_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const dialog = () => page.getByRole('dialog').first()

    page.on('dialog', (d) => { void d.accept() }) // Archive asks with the browser's own confirm()
    w.onCleanup(async () => {
      // archive every project this walk made (same name), through the card's menu
      await w.sidebar(['Task Management', 'Projects & Workstreams'])
      await page.getByRole('button', { name: /New Project/i }).first().waitFor({ state: 'visible', timeout: 120000 })
      for (let n = 0; n < 5; n++) {
        const card = page.locator('h3', { hasText: NAME }).first().locator('xpath=ancestor::div[contains(@class,"cursor-pointer")][1]')
        if (!(await card.count())) return
        await card.locator('button').last().click()
        await page.getByRole('menuitem', { name: /Archive/i }).click()
        await w.settleNow()
      }
    })

    await w.step(1, 'open Projects & Workstreams from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Task Management', 'Projects & Workstreams'])
      await page.getByRole('button', { name: /New Project/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.shotTop('list', 330)
    })

    await w.step(2, 'select New Project', async () => {
      await w.click('New Project')
      await dialog().waitFor({ state: 'visible' })
    })

    await w.step(3, 'Basics: Project Name and Executive Summary, then Continue', async () => {
      await w.fill('Project Name', NAME, { within: dialog() })
      await w.fill('Executive Summary', 'Cut the average reply time to one day', { within: dialog() })
      await w.shotDialog('basics')
      await w.click('Continue', { within: dialog() })
    })

    await w.step(4, 'Governance: Project Manager (Lead), then Continue', async () => {
      await w.choose('Project Manager (Lead)', 'Demo Employee 01 (branch2)', { within: dialog() })
      await w.shotDialog('governance')
      await w.click('Continue', { within: dialog() })
    })

    await w.step(5, 'Timeline & Scope: Start Date and Target End Date, then Continue', async () => {
      await w.pickDate('Select start date', 0, { within: dialog(), labelText: 'Start Date' })
      await w.pickDate('Select target date', 90, { within: dialog(), labelText: 'Target End Date' })
      await w.shotDialog('timeline')
      await w.click('Continue', { within: dialog() })
    })

    await w.step(6, 'Compliance: Finalize Project', async () => {
      await w.click('Finalize Project', { within: dialog() })
      await page.getByText(NAME).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.shotTop('created', 520)
    })

    await w.step(7, 'open the project and its Workstreams tab', async () => {
      await page.getByText(NAME).first().click()
      await page.getByRole('tab', { name: /^Workstreams/ }).waitFor({ state: 'visible', timeout: 120000 })
      await w.click('Workstreams')
    })

    await w.step(8, 'New workstream: Name, Create workstream', async () => {
      await w.click('New', { nth: 0 })
      await dialog().waitFor({ state: 'visible' })
      await w.snap() // the screen as it is with the New workstream window open
      await w.fill('Name', 'Ticket Triage', { within: dialog() })
      await w.shotDialog('workstream')
      await w.click('Create workstream', { within: dialog() })
      await page.getByText('Ticket Triage').first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.shotTop('workstream-created', 520)
    })
  },
}
