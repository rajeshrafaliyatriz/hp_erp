/* Walkthrough for guides/organizational-management/org-employees.md. Adds one synthetic person to G2G Demo Branch 1 (outbound e-mail is closed for this organisation, so the screen hands back a
 * set-password link and nothing is sent; that link is never screenshotted or logged), then suspends the person again. There is no delete on this screen. */
const FIRST = 'Asha'
const LAST = 'Patel'
const CLEAN_EMAIL = 'asha.patel@g2g-demo.example'
const UNIQUE_EMAIL = `asha.patel.${new Date().toISOString().replace(/\D/g, '').slice(2, 12)}@g2g-demo.example`

module.exports = {
  slug: 'org-employees',
  who: 'demo19_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const sheet = () => page.getByRole('dialog').first()
    page.on('dialog', (d) => { void d.accept() }) // the Suspend confirmation is the browser's own confirm()
    // earlier runs left suspended people called Asha Patel (the directory has no delete), so the row is found by this run's own e-mail address
    const row = () => page.getByRole('row').filter({ hasText: UNIQUE_EMAIL }).first()

    w.onCleanup(async () => {
      await page.getByLabel(/Search Employee/i).fill(`${FIRST} ${LAST}`).catch(() => {})
      await w.settleNow()
      const r = row()
      if (!(await r.count())) return
      await r.getByRole('button').last().click()
      await page.getByRole('menuitem', { name: /Suspend Access/i }).click()
    })

    await w.step(1, 'open Employee Directory from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Organizational Management', 'User Management'])
      await w.snap() // the group's name is only on screen while its list is open: read the screen now, not after the last click
      await w.sidebar(['User Management', 'Employee Directory'])
      await page.getByRole('button', { name: /Add Employee/i }).first().waitFor({ state: 'visible', timeout: 120000 })
      await w.shotMain('directory')
    })

    await w.step(2, 'select Add Employee', async () => {
      await w.click('Add Employee')
      await sheet().waitFor({ state: 'visible', timeout: 240000 }) // the first visit after a server restart compiles the sheet
    })

    await w.step(3, 'fill First Name, Last Name and Corporate Email', async () => {
      await w.fill('First Name', FIRST)
      await w.fill('Last Name', LAST)
      await w.fill('Corporate Email', CLEAN_EMAIL)
      await w.sheetTop('personal', 640)
      // the walk uses a one-off address so it can be repeated; the picture above shows the clean one
      await page.getByLabel(/Corporate Email/i).fill(UNIQUE_EMAIL)
    })

    await w.step(4, 'select Next Step', async () => {
      await w.click('Next Step', { within: sheet() })
    })

    await w.step(5, 'choose the Department', async () => {
      await w.choose('Center', 'Adajan', { within: sheet() })
      await w.choose('Department', 'Sales', { within: sheet() })
    })

    await w.step(6, 'choose the User Profile', async () => {
      await w.choose('User Profile', 'Employee', { within: sheet() })
      await w.sheetTop('employment', 640)
    })

    await w.step(7, 'select Next Step three times, to Attendance', async () => {
      for (let i = 0; i < 3; i++) await w.click('Next Step', { within: sheet() })
    })

    await w.step(8, 'Attendance: look at the three choices, choose Set later, then Next Step', async () => {
      // 23 Dec 2026: the step now opens on a choice, "How their week is set": A shift / Custom hours / Set later (the other session's Shift + Attendance merge). Which one is on when it opens depends on the
      // organisation (a default shift, a week most people have, or neither). The guide's main path is Set later (the same in every organisation); the walk ALSO visits the other two so the notes in
      // the guide are checked on this screen.
      const days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']
      const box = (d) => sheet().getByRole('checkbox', { name: new RegExp(d, 'i') }).first()
      const radio = (n) => sheet().getByRole('radio', { name: n, exact: true })
      const on = []
      for (const n of ['A shift', 'Custom hours', 'Set later']) if ((await radio(n).getAttribute('aria-checked')) === 'true') on.push(n)
      w.notes.push('VERIFIED step 8 the choice that is on when Attendance opens: ' + on.join(', '))
      await w.snap()
      w.log('click', 'Set later')
      await radio('Set later').click()
      await sheet().getByText(/No hours are set/i).waitFor({ state: 'visible', timeout: 30000 })
      await w.settleNow()
      await w.snap()
      await w.sheetTop('attendance', 600) // the picture: Set later chosen, no red line yet
      // the other two choices, for the guide's note
      w.log('click', 'A shift')
      await radio('A shift').click()
      await w.settleNow()
      await w.snap()
      w.notes.push('VERIFIED step 8 under A shift: ' + (await sheet().innerText()).replace(/\s+/g, ' ').trim().slice(-260))
      w.log('click', 'Custom hours')
      await radio('Custom hours').click()
      await w.settleNow()
      await w.snap()
      for (const d of days) if (await box(d).isChecked()) await box(d).uncheck() // the days are plain tick boxes
      await sheet().getByRole('button', { name: /Next Step/i }).click()
      await sheet().getByText(/Select at least one working day/i).waitFor({ state: 'visible', timeout: 15000 })
      w.notes.push('VERIFIED step 8 Custom hours, no day ticked, Next Step: stays on Attendance and says: Select at least one working day.')
      await w.click('Monday', { within: sheet() })
      await w.click('Apply Monday to Tue–Fri', { within: sheet() })
      w.notes.push('VERIFIED step 8 the red "Select at least one working day." line is still there after Monday is ticked: ' + ((await sheet().getByText(/Select at least one working day/i).count()) > 0))
      // back to the main path
      w.log('click', 'Set later')
      await radio('Set later').click()
      await sheet().getByText(/No hours are set/i).waitFor({ state: 'visible', timeout: 30000 })
      await w.click('Next Step', { within: sheet() })
      await sheet().getByText(/Not set/i).first().waitFor({ state: 'visible', timeout: 30000 })
      w.notes.push('VERIFIED step 9 Review shows the Attendance schedule as: Not set')
    })

    await w.step(9, 'select Create Employee', async () => {
      await w.snap() // Review: Attendance, Schedule, Not set
      await w.click('Create Employee', { within: sheet() })
      await w.waitText(`${FIRST} ${LAST} created`)
    })

    await w.step(10, 'find the new person in the list', async () => {
      await w.fill('Search Employee', `${FIRST} ${LAST}`)
      await row().waitFor({ state: 'visible', timeout: 30000 })
      await w.shot('new-person', row(), { pad: 6 })
      // after a reload the person must still be there, with the department and profile that were chosen
      await page.reload({ waitUntil: 'domcontentloaded' })
      await page.getByRole('button', { name: /Add Employee/i }).first().waitFor({ state: 'visible', timeout: 120000 })
      await w.settleNow()
      await w.fill('Search Employee', `${FIRST} ${LAST}`)
      await w.settleNow()
      await row().waitFor({ state: 'visible', timeout: 30000 })
      w.notes.push('VERIFIED after reload the row reads: ' + (await row().innerText()).replace(/@\S+/g, '@...').replace(/\s+/g, ' ').trim().slice(0, 300))
    })
  },
}
