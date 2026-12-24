/* Walkthrough for guides/support/support-tickets.md. Runs as the demo administrator of G2G Demo Branch 1 (tenant 19), where the Support module was switched on for the walk (dev only,
 * tblmenumaster_g2g row 456 widened from '6' to '6,19' and put back afterwards; see 00-PROGRESS.md 24 Dec 2026). Outgoing e-mail and SMS are switched off for tenant 19 (checked on the
 * Settings screen: "Sending is switched off for this organisation."). Creates one ticket with no organisation, no contact and no assignee, closes it and writes its solution; the cleanup
 * deletes every ticket with that title (select the row, Delete) so the list is empty again. */
const TITLE = 'Printer on floor 2 is offline'
const SOLUTION = 'Restarted the print service and added the printer again.'
module.exports = {
  slug: 'support-tickets',
  who: 'demo19_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const dialog = () => page.getByRole('dialog').first()
    page.on('dialog', (d) => { void d.accept() }) // Delete asks with the browser's confirm()

    w.onCleanup(async () => {
      await w.open('/module/crm/support/tickets')
      await page.getByRole('button', { name: /Add Ticket/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await page.waitForTimeout(3000)
      for (let n = 0; n < 6; n++) {
        const row = page.getByRole('row').filter({ hasText: TITLE }).first()
        if (!(await row.count())) break
        await row.getByRole('checkbox').first().check()
        await page.getByRole('button', { name: /^Delete$/ }).first().click()
        await page.waitForTimeout(3500)
        await w.settleNow()
        w.notes.push('cleanup: deleted one ticket titled "' + TITLE + '"')
      }
    })

    await w.step(1, 'open Tickets from the Support icon', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Support', 'Tickets'])
      await page.getByRole('button', { name: /Add Ticket/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.shotTop('list', 520)
    })

    await w.step(2, 'select Add Ticket', async () => {
      await w.click('Add Ticket')
      await dialog().waitFor({ state: 'visible' })
      await w.snap()
    })

    await w.step(3, 'type the Title', async () => {
      await w.fill('Title', TITLE, { within: dialog() })
    })

    await w.step(4, 'choose the Priority', async () => {
      await w.choose('Priority', 'High', { within: dialog() })
      await w.shotDialog('form')
    })

    await w.step(5, 'type the Description and select Create Ticket', async () => {
      await w.fill('Description', 'The shared printer shows offline since the morning.', { within: dialog() })
      await w.click('Create Ticket', { within: dialog() })
      await page.getByText('Ticket created.').first().waitFor({ state: 'visible', timeout: 60000 }).catch(() => w.notes.push('step 5: the notice "Ticket created." was not seen (it may have gone already)'))
      await page.getByRole('row').filter({ hasText: TITLE }).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.shotTop('created', 520)
    })

    await w.step(6, 'open the ticket', async () => {
      await page.getByText(TITLE).first().click()
      await page.getByText('Ticket Details').first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.shotTop('detail', 560)
    })

    await w.step(7, 'change the status to Closed', async () => {
      await w.choose('Change ticket status', 'Closed')
      await page.getByText(/Closed\s*·/).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.click('History')
      await page.getByText(/Open\s*→\s*Closed/).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.shotTop('history', 520)
    })

    await w.step(8, 'Edit, type the Solution, Save Changes', async () => {
      await w.click('Details')
      await w.click('Edit')
      await dialog().waitFor({ state: 'visible' })
      await w.fill('Solution', SOLUTION, { within: dialog() })
      await w.snap() // the Edit Ticket window with its Save Changes button
      await w.shotDialog('edit')
      await w.click('Save Changes', { within: dialog() })
      await page.getByText(SOLUTION).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      const t = (await page.locator('main').innerText()).replace(/\s+/g, ' ')
      w.notes.push('after Save Changes the detail reads: ' + t.slice(t.indexOf('Ticket Details'), t.indexOf('Ticket Details') + 330))
    })
  },
}
