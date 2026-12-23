/* Walkthrough for guides/organizational-management/org-departments.md. Creates the example department in G2G Demo Branch 1 through the wizard, then removes it again. */
const NAME = 'Customer Support'
module.exports = {
  slug: 'org-departments',
  who: 'demo19_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const dialog = () => page.getByRole('dialog').first()

    w.onCleanup(async () => {
      // remove the department the walk created (it is the only one with this name that this run made)
      const row = page.getByRole('row', { name: new RegExp(NAME, 'i') }).first()
      if (!(await row.count())) return
      await row.getByRole('button', { name: /Department actions/i }).click()
      await page.getByRole('menuitem', { name: /Remove (Sub-)?Department/i }).click()
      await dialog().getByRole('button', { name: /Delete department/i }).click()
      await w.waitText('removed').catch(() => {})
    })

    await w.step(1, 'open Department Management from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Organizational Management', 'Organization Setup', 'Department Management'])
      await page.getByRole('button', { name: /Add Department/i }).first().waitFor({ state: 'visible', timeout: 120000 })
      await w.shotTop('list', 360)
    })

    await w.step(2, 'select Add Department', async () => {
      await w.click('Add Department')
      await dialog().waitFor({ state: 'visible' })
    })

    await w.step(3, 'type Department name', async () => {
      await w.fill('Department name', NAME)
    })

    await w.step(4, 'fill Code and Description', async () => {
      await w.fill('Code', 'CS')
      await w.fill('Description', 'Answers customer questions')
      await w.shotDialog('basics')
    })

    await w.step(5, 'select Save & continue', async () => {
      await w.click('Save & continue')
      await page.getByPlaceholder(/Search employees/i).waitFor({ state: 'visible', timeout: 30000 })
    })

    await w.step(6, 'choose the head', async () => {
      // the picture is taken BEFORE anything is typed or chosen, so it matches what a first-time reader sees
      const list = dialog().locator('button:has(span.font-medium)')
      await list.first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.shotDialog('head')
      w.log('click', 'first person in the Head list')
      await list.first().click()
      await page.getByText(/Head of department:/).waitFor({ state: 'visible' })
    })

    await w.step(7, 'select Next through Job Roles, Employees and Documents', async () => {
      for (let i = 0; i < 4; i++) await w.click('Next', { within: dialog() })
    })

    await w.step(8, 'check the Review step', async () => {
      await dialog().getByText(NAME).first().waitFor({ state: 'visible' })
      await w.shotDialog('review')
    })

    await w.step(9, 'select Finish & activate', async () => {
      await w.click('Finish & activate')
      await w.waitText('Department created and activated')
    })

    await w.step(10, 'open the Department actions menu', async () => {
      // what the page shows after saving is checked again after a reload, not only from the success notice
      await page.reload({ waitUntil: 'domcontentloaded' })
      const row = page.getByRole('row', { name: new RegExp(NAME, 'i') }).first()
      await row.waitFor({ state: 'visible', timeout: 120000 })
      await w.settleNow()
      const text = (await row.innerText()).replace(/\s+/g, ' ')
      w.notes.push(`VERIFIED after reload the row reads: ${text}`)
      if (!/Active/.test(text)) throw new Error('step 10: the department is not shown as Active after a reload')
      w.log('click', 'Department actions')
      await row.getByRole('button', { name: /Department actions/i }).click()
      await page.getByRole('menuitem', { name: /Remove (Sub-)?Department/i }).waitFor({ state: 'visible' })
      const box = await row.boundingBox()
      await w.shot('row-menu', null, { clip: { x: Math.max(0, box.x - 8), y: Math.max(0, box.y - 8), width: Math.min(box.width + 16, 1100), height: 340 } })
      await w.press('Escape')
    })
  },
}
