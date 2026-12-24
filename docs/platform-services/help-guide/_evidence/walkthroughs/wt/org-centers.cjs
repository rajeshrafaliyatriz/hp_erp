/* Walkthrough for guides/organizational-management/org-centers.md. Adds the example centre to G2G Demo Branch 1, then deletes it again. */
const NAME = 'Adajan Annex'
module.exports = {
  slug: 'org-centers',
  who: 'demo19_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const dialog = () => page.getByRole('dialog').first()

    w.onCleanup(async () => {
      const del = page.getByRole('button', { name: new RegExp(`Delete ${NAME}`, 'i') }).first()
      if (!(await del.count())) return
      await del.click()
      await page.getByRole('alertdialog').or(page.getByRole('dialog')).getByRole('button', { name: /^Delete$/ }).click()
    })

    await w.step(1, 'open Centers from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Organizational Management', 'Organization Setup', 'Centers'])
      await page.getByRole('button', { name: /Add Center/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
    })
    await w.step(2, 'select Add Center', async () => {
      await w.click('Add Center')
      await dialog().waitFor({ state: 'visible' })
    })
    await w.step(3, 'type Center Name and Code', async () => {
      await w.fill('Center Name', NAME, { within: dialog() })
      await w.fill('Code', 'SRT-ADJ-AX', { within: dialog() })
    })
    await w.step(4, 'fill Address, City, State and Pincode', async () => {
      await w.fill('Address', '14 Station Road', { within: dialog() })
      await w.fill('City', 'Surat', { within: dialog() })
      await w.fill('State', 'Gujarat', { within: dialog() })
      await w.fill('Pincode', '395009', { within: dialog() })
      await w.shotDialog('form')
    })
    await w.step(5, 'leave Center Manager empty', async () => {
      await w.settleNow()
    })
    await w.step(6, 'select Add Center to save', async () => {
      await w.click('Add Center', { within: dialog() })
      await page.getByText(NAME).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.shotTop('saved', 430)
    })
  },
}
