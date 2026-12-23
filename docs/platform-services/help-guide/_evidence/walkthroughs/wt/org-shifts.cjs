/* Walkthrough for guides/organizational-management/org-shifts.md. Runs as the demo administrator of G2G Demo Branch 2 (tenant 20), whose profile has the Shift Master right (checked with a SELECT on 22 Dec).
 * Adds the shift "General Shift", reloads the page to check it was kept, then deletes it again (Shift Master has a Delete button, so nothing is left behind). */
const NAME = 'General Shift'
module.exports = {
  slug: 'org-shifts',
  who: 'demo20_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const dialog = () => page.getByRole('dialog').first()

    w.onCleanup(async () => {
      await page.reload({ waitUntil: 'domcontentloaded' }).catch(() => {})
      await page.getByRole('button', { name: /Add Shift/i }).first().waitFor({ state: 'visible', timeout: 120000 }).catch(() => {})
      await w.settleNow()
      for (let n = 0; n < 5; n++) {
        const del = page.getByRole('button', { name: new RegExp(`Delete ${NAME}`, 'i') }).first()
        if (!(await del.count())) return
        await del.click()
        await page.getByRole('alertdialog').or(page.getByRole('dialog')).getByRole('button', { name: /^Delete$/ }).click()
        await w.settleNow()
      }
    })

    await w.step(1, 'open Shift Master from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Organizational Management', 'Organization Setup'])
      await w.snap() // the group's list is only on screen while it is open
      await w.sidebar(['Organization Setup', 'Shift Master'])
      const add = page.getByRole('button', { name: /Add Shift/i }).first()
      const shown = await add.waitFor({ state: 'visible', timeout: 90000 }).then(() => true, () => false)
      if (!shown) {
        // 22 Dec: the click on Shift Master left the page on the Main Dashboard once; say so and go to the screen's own address
        w.notes.push('NOTE step 1: the sidebar click on Shift Master did not open the screen within 90 s; opened its address instead')
        await w.open('/module/organizational-management/organization-setup/shift-master')
      }
      await add.waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.shotTop('list', 330)
    })
    await w.step(2, 'select Add Shift', async () => {
      await w.click('Add Shift')
      await dialog().waitFor({ state: 'visible', timeout: 240000 })
    })
    await w.step(3, 'type Shift Name and Code', async () => {
      await w.fill('Shift Name', NAME, { within: dialog() })
      await w.fill('Code', 'GS', { within: dialog() })
    })
    await w.step(4, 'set Start Time and End Time', async () => {
      await w.fill('Start Time', '09:00', { within: dialog() })
      await w.fill('End Time', '18:00', { within: dialog() })
    })
    await w.step(5, 'fill Break and Grace', async () => {
      await w.fill('Break (minutes)', '60', { within: dialog() })
      await w.fill('Grace for late arrival (minutes)', '10', { within: dialog() })
      await w.shotDialog('form')
    })
    await w.step(6, 'leave Colour, Description and Active as they are', async () => {
      await w.settleNow()
      w.notes.push('VERIFIED step 6 Active switch: ' + (await dialog().getByRole('switch').first().isChecked().catch(() => 'not a role=switch')))
    })
    await w.step(7, 'select Add Shift to save', async () => {
      await w.click('Add Shift', { within: dialog() })
      await page.getByText(NAME).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      w.notes.push('VERIFIED step 7 notice text: ' + ((await page.locator('main').first().innerText()).split('\n').filter((l) => /saved|created|added/i.test(l)).join(' | ').slice(0, 200)))
    })
    await w.step(8, 'reload and find the shift in the list', async () => {
      await page.reload({ waitUntil: 'domcontentloaded' })
      await page.getByRole('button', { name: /Add Shift/i }).first().waitFor({ state: 'visible', timeout: 240000 })
      await w.settleNow()
      await page.getByText(NAME).first().waitFor({ state: 'visible', timeout: 60000 })
      const row = page.getByRole('row').filter({ hasText: NAME }).first()
      w.notes.push('VERIFIED after reload the row reads: ' + (await row.innerText()).replace(/\s+/g, ' ').trim())
      await w.shotTop('saved', 430)
    })
  },
}
