/* Walkthrough for guides/organizational-management/org-roles-permissions.md. Creates the example role in G2G Demo Branch 1, grants it View on My Tasks, saves, then deletes the role again. */
const ROLE = 'Project Coordinator'
module.exports = {
  slug: 'org-roles-permissions',
  who: 'demo19_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const dialog = () => page.getByRole('dialog').first()

    w.onCleanup(async () => {
      // delete every role this walk may have left behind (same name), one at a time
      for (let n = 0; n < 5; n++) {
        const items = page.getByText(ROLE, { exact: true })
        if (!(await items.count())) return
        await items.first().click()
        await page.getByRole('heading', { name: new RegExp(`${ROLE} Permissions`, 'i') }).waitFor({ state: 'visible', timeout: 30000 })
        const del = page.getByRole('button', { name: /^Delete role$/ }).first()
        if (!(await del.isEnabled())) return
        await del.click()
        const confirm = page.getByRole('alertdialog').getByRole('button', { name: /^Delete role$/ })
        await confirm.waitFor({ state: 'visible', timeout: 15000 })
        await confirm.click()
        await w.settleNow()
      }
    })

    await w.step(1, 'open Role & Permissions from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Organizational Management', 'User Management', 'Role & Permissions'])
      await page.getByText('Access Roles').first().waitFor({ state: 'visible', timeout: 120000 })
      await w.shotTop('roles', 560)
    })

    await w.step(2, 'select Add in Access Roles', async () => {
      await w.click('Add')
      await dialog().waitFor({ state: 'visible' })
    })

    await w.step(3, 'type Role Name and Description', async () => {
      await w.fill('Role Name', ROLE)
      await w.fill('Description', 'Keeps project tasks moving')
      await w.shotDialog('add-role')
    })

    await w.step(4, 'select Save Role', async () => {
      await w.click('Save Role')
      await page.getByRole('heading', { name: new RegExp(`${ROLE} Permissions`, 'i') }).waitFor({ state: 'visible', timeout: 30000 })
    })

    await w.step(5, 'type in Search screens', async () => {
      await w.fill('Search screens', 'My Tasks')
    })

    await w.step(6, 'tick View on the row', async () => {
      const box = page.getByRole('checkbox', { name: /^View on My Tasks$/i }).first()
      await box.waitFor({ state: 'visible', timeout: 20000 })
      w.log('click', 'View')
      await box.click()
      await w.shotTop('matrix', 760)
    })

    await w.step(7, 'select Save Changes', async () => {
      await w.click('Save Changes')
      await page.getByRole('button', { name: /^Saved$/ }).waitFor({ state: 'visible', timeout: 30000 })
    })
  },
}
