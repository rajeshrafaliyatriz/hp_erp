/* Walkthrough for guides/task-management/task-calendar.md. Runs as the demo administrator of G2G Demo Branch 2 (tenant 20). Adds one event with no attendees and no reminder, then deletes it. */
const TITLE = 'Weekly support review'
module.exports = {
  slug: 'task-calendar',
  who: 'demo20_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const dialog = () => page.getByRole('dialog').first()
    page.on('dialog', (d) => { void d.accept() }) // the event's Delete asks with the browser's confirm()

    w.onCleanup(async () => {
      await w.press('Escape').catch(() => {})
      const chip = page.getByText(TITLE).first()
      if (!(await chip.count())) return
      await chip.click()
      await page.getByRole('button', { name: /^Delete$/ }).first().click()
      await w.settleNow()
    })

    await w.step(1, 'open Task Calendar from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Task Management', 'Task Calendar'])
      await page.getByRole('heading', { name: 'Task Calendar' }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.shotTop('calendar', 460)
    })

    await w.step(2, 'My Calendar, Shared Calendar or List View', async () => {
      await page.getByRole('button', { name: /^My Calendar$/ }).first().click().catch(async () => { await page.getByText('My Calendar').first().click() })
      await page.getByRole('option', { name: /List View/ }).first().waitFor({ state: 'visible', timeout: 20000 })
      await w.snap() // the list of views while it is open
      await w.press('Escape')
    })

    await w.step(3, 'choose month, week or day', async () => {
      await w.click('week')
      await w.click('month')
    })

    await w.step(4, 'use the arrows and Today', async () => {
      await w.click('Today')
    })

    await w.step(5, 'Add Event, Title, Create Event', async () => {
      await w.click('Add Event')
      await dialog().waitFor({ state: 'visible' })
      await w.snap() // the New Event window as it opens (Starts, Ends and Create Event are on it)
      await w.fill('Title', TITLE, { within: dialog() })
      await w.shotDialog('event')
      await w.click('Create Event', { within: dialog() })
      await page.getByText(TITLE).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
    })

    await w.step(6, 'Add Task is on the same row', async () => {})
  },
}
