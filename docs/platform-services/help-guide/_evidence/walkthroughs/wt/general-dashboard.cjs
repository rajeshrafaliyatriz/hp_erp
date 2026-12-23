/* Walkthrough for guides/general/general-dashboard.md (Track E3). Read-only: runs as the demo administrator of G2G Demo Branch 1 (tenant 19), opens the Main Dashboard, narrows it by Department,
 * resets it, and looks at one Action Center row that has no effect. It does not press any "Hide" button (those keep a choice).
 * 23 Dec 2026 (Track F1, after a cold reader): step 3 also writes down the Department list (two "Sales"), step 5 selects the Blocked Tasks row and records that nothing happens, new step 7 reads the
 * blocks below Intelligence, step 8 is Quick Actions (it no longer follows Run Payroll: that click is not part of the guide). */
module.exports = {
  slug: 'general-dashboard',
  who: 'demo19_admin',
  viewport: { width: 1440, height: 1400 },
  async run(w) {
    const page = w.page
    // a picture taken while the dev server reloads the page fails with "createTreeWalker ... not of type Node" (23 Dec 2026): wait and take it again, up to three times
    const retryShot = async (fn) => { for (let i = 0; ; i++) { try { return await fn() } catch (e) { if (i >= 2 || !/createTreeWalker|Execution context was destroyed|not of type 'Node'|Target (page|closed)/i.test(String(e && e.message))) throw e; await page.waitForTimeout(8000); await w.settleNow() } } }
    const main = () => page.locator('main').first()
    const pathOf = () => page.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0]

    await w.step(1, 'select Main Dashboard in the sidebar', async () => {
      await w.open('/dashboard')
      await page.getByText('Workforce & Attendance Overview').first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      w.log('sidebar', 'Main Dashboard')
      await page.locator('[aria-label="Primary Navigation"]').getByRole('link', { name: /Main Dashboard/ }).or(page.locator('[aria-label="Primary Navigation"]').getByRole('button', { name: /Main Dashboard/ })).first().click()
      await w.settleNow()
      await retryShot(() => w.shotTop('top', 700))
    })

    await w.step(2, 'read What to do next', async () => {
      const card = page.getByText('What to do next').first()
      await card.waitFor({ state: 'visible', timeout: 60000 })
      w.notes.push('what-to-do-next area: ' + (await main().innerText()).replace(/\s+/g, ' ').slice(0, 420))
      w.log('click', 'See all setup steps')
      w.notes.push('"See all setup steps" present: ' + ((await page.getByText('See all setup steps').count()) > 0))
    })

    await w.step(3, 'narrow the figures with Department and Center, then Refresh', async () => {
      const before = (await main().innerText()).replace(/\s+/g, ' ')
      const m1 = /Total Employees\s*(\d+)/.exec(before)
      w.notes.push('Total Employees before: ' + (m1 && m1[1]))
      // write down what the Department list holds: choose() with '*' opens the list, notes every option and takes the first real one (All Departments, which is already chosen)
      await w.choose('Department', '*')
      await w.settleNow()
      await w.choose('Department', 'Sales')
      await w.click('Refresh')
      await w.settleNow()
      const after = (await main().innerText()).replace(/\s+/g, ' ')
      const m2 = /Total Employees\s*(\d+)/.exec(after)
      w.notes.push('Total Employees after choosing a department: ' + (m2 && m2[1]))
      await retryShot(() => w.shotTop('filters', 340))
      // back to all departments
      await w.choose('Department', 'All Departments')
      await w.click('Refresh')
      await w.settleNow()
      w.notes.push('Center options: ' + (await page.getByRole('button', { name: /Center/ }).first().innerText().catch(() => '')))
    })

    await w.step(4, 'read the six cards', async () => {
      for (const t of ['Total Employees', 'Attendance Today', 'Pending Approvals', 'Overdue Tasks', 'Compliance Rate', 'Blocked Tasks']) await page.getByText(t, { exact: true }).first().waitFor({ state: 'visible', timeout: 30000 })
      w.notes.push('cards text: ' + (await main().innerText()).replace(/\s+/g, ' ').slice(0, 900))
    })

    await w.step(5, 'read Action Center and select the Blocked Tasks row', async () => {
      await page.getByText('Action Center').first().scrollIntoViewIfNeeded()
      w.notes.push('action-center rows: ' + (await page.getByText('Action Center').first().locator('xpath=ancestor::*[contains(@class,"rounded")][1]').innerText().catch(() => '')).replace(/\s+/g, ' '))
      const ac = page.getByText('Action Center').first().locator('xpath=ancestor::*[contains(@class,"rounded")][1]')
      const b = await ac.boundingBox()
      await w.shot('action-center', null, { clip: { x: b.x, y: b.y, width: b.width, height: Math.min(b.height, 330) } })
      // look only: select the Blocked Tasks row and write down what happens (nothing: the page stays, no message)
      const before = pathOf()
      const row = ac.getByText('Blocked Tasks', { exact: true }).first()
      w.log('click', 'Blocked Tasks')
      await row.click()
      await page.waitForTimeout(4000)
      await w.settleNow()
      w.notes.push('Blocked Tasks row: page before ' + before + ', after ' + pathOf() + ', dialogs ' + (await page.getByRole('dialog').count()))
      if (pathOf() !== before) { await page.goBack(); await w.settleNow() }
      await w.snap()
    })

    await w.step(6, 'read Intelligence', async () => {
      await page.getByText('Intelligence', { exact: true }).first().scrollIntoViewIfNeeded()
      w.notes.push('intelligence cards: ' + (await page.getByText('Intelligence', { exact: true }).first().locator('xpath=ancestor::*[contains(@class,"rounded")][1]').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 600))
      const links = await page.getByRole('link', { name: /Open in Organization/ }).count()
      w.notes.push('"Open in Organization" links: ' + links)
      w.log('click', 'Open in Organization')
    })

    await w.step(7, 'read the blocks below Intelligence', async () => {
      const names = ['Talent Acquisition Funnel', 'Learning Progress Overview', 'Upcoming Events', 'Module Summary', 'Recent Activity', 'Top Departments by Headcount', 'HR workflows']
      for (const n of names) {
        // scroll each heading into view; a heading that is not found is reported by the replay as a missing bold name, it does not stop the walk
        const h = page.getByText(n).first()
        await h.scrollIntoViewIfNeeded({ timeout: 20000 }).catch(() => w.notes.push('block heading not found: ' + n))
      }
      const full = (await main().innerText()).replace(/\s+/g, ' ')
      const at = full.indexOf('Talent Acquisition Funnel')
      w.notes.push('blocks below Intelligence: ' + full.slice(at, at + 1800))
      await w.snap()
    })

    await w.step(8, 'look at Quick Actions', async () => {
      const qa = page.getByText('Quick Actions', { exact: true }).first().locator('xpath=ancestor::*[contains(@class,"rounded")][1]')
      await qa.scrollIntoViewIfNeeded()
      const states = await qa.getByRole('button').evaluateAll((els) => els.map((e) => `${(e.innerText || '').trim()}:${e.disabled ? 'off' : 'on'}`))
      w.notes.push('quick actions: ' + states.join(' | '))
      await w.shot('quick-actions', qa, { pad: 4 })
    })
  },
}
