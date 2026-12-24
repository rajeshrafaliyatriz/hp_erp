/* Walkthrough for guides/talent-management/talent-start-here.md. Runs as the demo administrator of G2G Demo Branch 2 (dev tenant 20). Only looks: it opens the Talent Management
 * menu, the Recruitment tabs, the Create New menu of three tabs, the More Actions menu and the Interview panels sheet (opened and closed, no panel is saved), the row menu of an offer, and the
 * Onboarding screen with its More Actions menu. It creates nothing.
 * 23 Dec 2026 (Track F1, after a cold reader): step 4 now opens More Actions > Interview panels, step 5 opens the row menu of an offer when the list has one. */
const { mainReady } = require('./talent-common.cjs')
module.exports = {
  slug: 'talent-start-here',
  who: 'demo20_admin',
  viewport: { width: 1180, height: 1100 },
  async run(w) {
    const page = w.page
    // a picture taken while the dev server reloads the page fails with "createTreeWalker ... not of type Node" (23 Dec 2026): wait and take it again, up to three times
    const retryShot = async (fn) => { for (let i = 0; ; i++) { try { return await fn() } catch (e) { if (i >= 2 || !/createTreeWalker|Execution context was destroyed|not of type 'Node'|Target (page|closed)/i.test(String(e && e.message))) throw e; await page.waitForTimeout(8000); await w.settleNow() } } }
    const nav = () => page.locator('[aria-label="Primary Navigation"]').first()

    await w.step(1, 'open the Talent Management menu in the sidebar', async () => {
      await w.open('/dashboard')
      const mod = nav().getByRole('button', { name: /^Talent Management\.\s*Click to open/i }).first()
      await mod.waitFor({ state: 'visible', timeout: 300000 })
      w.log('sidebar', 'Talent Management')
      await mod.click()
      await nav().getByText('Recruitment', { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.shot('menu', null, { clip: { x: 0, y: 0, width: 330, height: 500 } })
    })

    await w.step(2, 'open Recruitment and look at its tabs', async () => {
      await w.sidebar(['Talent Management', 'Recruitment'])
      await page.getByRole('button', { name: /Create New/ }).waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      await w.snap()
      await retryShot(() => w.shotTop('tabs', 560))
    })

    await w.step(3, 'open the Create New menu', async () => {
      await w.click('Create New')
      await page.getByRole('menuitem', { name: 'New Job Opening' }).waitFor({ state: 'visible', timeout: 30000 }); await w.snap(); w.log('see', 'New Job Opening')
      await w.press('Escape')
    })

    await w.step(4, 'open the Candidates tab and its Create New menu', async () => {
      await w.click('Candidates')
      await page.getByRole('button', { name: 'Table' }).waitFor({ state: 'visible', timeout: 60000 })
      await w.snap()
      w.notes.push('Candidates tab: Candidate Apply / Schedule Interview as plain buttons: ' + (await page.getByRole('button', { name: /^\s*(Candidate Apply|Schedule Interview)\s*$/ }).count()))
      await w.click('Create New')
      await page.getByRole('menuitem', { name: 'Schedule Interview' }).waitFor({ state: 'visible', timeout: 30000 }); await page.getByRole('menuitem', { name: 'Candidate Apply' }).waitFor({ state: 'visible', timeout: 30000 }); await w.snap(); w.log('see', 'Candidate Apply'); w.log('see', 'Schedule Interview')
      await w.press('Escape')
    })

    await w.step(5, 'open More Actions and the Interview panels sheet', async () => {
      await w.click('More Actions')
      await page.getByRole('menuitem', { name: /Interview panels/ }).first().waitFor({ state: 'visible', timeout: 30000 }); await w.snap(); w.log('see', 'Interview panels')
      w.notes.push('More Actions menu: ' + (await page.getByRole('menuitem').allInnerTexts()).map((t) => t.replace(/\s+/g, ' ').trim()).join(' | '))
      await w.click('Interview panels', { exact: false })
      const dlg = page.getByRole('dialog').first()
      await dlg.getByText(/Panel members/).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.snap()
      w.log('see', 'Panel members')
      w.notes.push('Interview panels sheet: ' + (await dlg.innerText()).replace(/\s+/g, ' ').slice(0, 700))
      await retryShot(() => w.sheetTop('panels', 820))
      // look only: nothing is typed and Create panel is not pressed
      await w.press('Escape')
      await page.getByRole('dialog').first().waitFor({ state: 'hidden', timeout: 30000 }).catch(() => {})
      await w.settleNow()
    })

    await w.step(6, 'open the Offers tab, its Create New menu and the row menu of an offer', async () => {
      await w.click('Offers')
      await w.settleNow()
      await w.snap()
      await w.click('Create New')
      await page.getByRole('menuitem', { name: 'Create Offer' }).waitFor({ state: 'visible', timeout: 30000 }); await w.snap(); w.log('see', 'Create Offer')
      await w.press('Escape')
      const rowBtn = page.getByRole('button', { name: /Actions for the offer/ }).first()
      if (await rowBtn.count()) {
        await rowBtn.click()
        await page.getByRole('menuitem').first().waitFor({ state: 'visible', timeout: 30000 })
        await w.snap()
        w.notes.push('Offers row menu: ' + (await page.getByRole('menuitem').allInnerTexts()).map((t) => t.replace(/\s+/g, ' ').trim()).join(' | '))
        await w.press('Escape')
      } else w.notes.push('Offers row menu: no offer on the list, nothing to open')
      // the row action "Accept offer" exists only while an offer is not accepted; the walk of talent-offer checks it on a real row
    })

    await w.step(7, 'open Onboarding and the More Actions menu', async () => {
      await w.sidebar(['Talent Management', 'Onboarding'])
      await page.getByRole('button', { name: /More Actions/ }).waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      await w.click('More Actions')
      await page.getByRole('menuitem', { name: 'Start from accepted offer' }).waitFor({ state: 'visible', timeout: 30000 }); await w.snap(); w.log('see', 'Start from accepted offer')
      await retryShot(() => w.shotTop('onboarding', 420))
      await w.press('Escape')
    })

    await w.step(8, 'look at the rest of the Talent Management menu', async () => {
      if (!(await nav().getByText('Offboarding', { exact: true }).count())) await nav().getByRole('button', { name: /^Talent Management\.\s*Click to open/i }).first().click()
      await nav().getByText('Offboarding', { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
    })
  },
}
