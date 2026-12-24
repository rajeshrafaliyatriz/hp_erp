/* Walkthrough for guides/organizational-management/org-start-here.md. READ-ONLY: it opens each screen the guide names and looks; it creates nothing.
 * 23 Dec 2026 (Track F1, after a cold reader): the walk now OPENS Organization Profile, Department Management, Employee Directory and Role & Permissions (the sidebar folds back to icons
 * after each one, exactly as it does for a reader), and in the Add Employee sheet it types the three required boxes of the first step ONLY to reach the Employment step, where User Profile is;
 * the sheet is then closed without saving (Close, nothing is sent to the server by a closed sheet). */
module.exports = {
  slug: 'org-start-here',
  who: 'demo19_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    // a picture taken while the dev server reloads the page fails with "createTreeWalker ... not of type Node" (23 Dec 2026): wait and take it again, up to three times
    const retryShot = async (fn) => { for (let i = 0; ; i++) { try { return await fn() } catch (e) { if (i >= 2 || !/createTreeWalker|Execution context was destroyed|not of type 'Node'|Target (page|closed)/i.test(String(e && e.message))) throw e; await page.waitForTimeout(8000); await w.settleNow() } } }
    const nav = () => page.locator('[aria-label="Primary Navigation"]').first()
    const MOD = 'Organizational Management'
    const waitButton = (name, ms = 420000) => page.getByRole('button', { name: new RegExp('^\\s*' + name + '\\s*$') }).first().waitFor({ state: 'visible', timeout: ms })

    await w.step(1, 'select Organizational Management in the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar([MOD])
      await nav().getByText('User Management', { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
      await nav().getByText('Compliance & Discipline', { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
    })

    await w.step(2, 'open Organization Setup', async () => {
      await w.sidebar([MOD, 'Organization Setup'])
      await nav().getByText('Department Management', { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
    })

    await w.step(3, 'open Organization Profile and look for Edit Information', async () => {
      await w.sidebar([MOD, 'Organization Setup', 'Organization Profile'])
      await waitButton('Edit Information')
      await w.settleNow()
      await w.snap()
      w.log('see', 'Edit Information')
      await retryShot(() => w.shotTop('profile', 300))
    })

    await w.step(4, 'select the building icon again, open Department Management', async () => {
      await w.sidebar([MOD, 'Organization Setup', 'Department Management'])
      await waitButton('Add Department')
      await w.settleNow()
      await w.snap()
    })

    await w.step(5, 'select the building icon again and open User Management', async () => {
      await w.sidebar([MOD, 'User Management'])
      await nav().getByText('Role & Permissions', { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
      await nav().getByText('Employee Directory', { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.snap()
      const box = await nav().boundingBox()
      await w.shot('menu', null, { clip: { x: box.x, y: box.y, width: box.width, height: Math.min(box.height, 780) } })
    })

    await w.step(6, 'open Employee Directory, select Add Employee and look at User Profile on the Employment step', async () => {
      await w.sidebar([MOD, 'User Management', 'Employee Directory'])
      await waitButton('Add Employee')
      await w.settleNow()
      await w.snap()
      await w.click('Add Employee')
      const dlg = page.getByRole('dialog').first()
      await dlg.getByText(/First Name/).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.snap() // the first step of the sheet: First Name, Last Name and Corporate Email carry a red star, and Next Step is the button
      // three boxes are required before the sheet lets you go on; the values are never saved (the sheet is closed below)
      await w.fill('First Name', 'Look', { within: dlg })
      await w.fill('Last Name', 'Only', { within: dlg })
      await w.fill('Corporate Email', 'look.only@g2g-demo.example', { within: dlg })
      // the Next Step button stays disabled while the sheet loads its custom fields (a slow first visit can take minutes)
      await w.click('Next Step', { within: dlg, timeout: 240000 })
      await dlg.getByText(/User Profile/).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.snap()
      w.log('see', 'User Profile')
      await retryShot(() => w.sheetTop('user-profile', 760))
      // close without saving (a question about leaving the unsaved form, if one appears, is answered by discarding)
      for (let i = 0; i < 4 && (await page.getByRole('dialog').count()); i++) {
        const discard = page.getByRole('button', { name: /^\s*(Discard|Discard changes|Leave|Leave without saving|Close without saving|Yes, close|Yes, discard)\s*$/i }).first()
        if (await discard.count()) { w.notes.push('a question about the unsaved form appeared; discarded'); await discard.click() }
        else {
          const close = page.getByRole('dialog').first().getByRole('button', { name: /^\s*Close\s*$/ }).first()
          if (await close.count()) await close.click(); else await w.press('Escape')
        }
        await page.waitForTimeout(1500)
      }
      w.notes.push('Add Employee sheet closed: ' + ((await page.getByRole('dialog').count()) === 0))
      await w.settleNow()
    })

    await w.step(7, 'select the building icon again and open Role & Permissions', async () => {
      await w.sidebar([MOD, 'User Management', 'Role & Permissions'])
      await page.getByText('Access Roles', { exact: true }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.snap()
      await retryShot(() => w.shotTop('roles', 520))
    })
  },
}
