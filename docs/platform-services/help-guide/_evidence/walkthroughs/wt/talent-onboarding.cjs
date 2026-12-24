/* Walkthrough for guides/talent-management/talent-onboarding.md. Runs as the demo administrator of G2G Demo Branch 2 (dev tenant 20).
 * PRECONDITION (setup of the previous guide, not done here): talent-offer left an ACCEPTED offer for Meera Sample and the new employee record. Run talent-offer first.
 * Guide steps: start onboarding from the accepted offer, look at the preboarding checklist, mark one task complete, add a task, look at the journey stages, find the journey in the list.
 * Cleanup (22 Dec 2026, Track D2): delete the journey (Browse all journeys > Delete), then suspend the new employee (Employee Directory > row menu > Suspend Access: the directory has no delete). */
const { mainReady } = require('./talent-common.cjs')

const CAND = { first: 'Meera', last: 'Sample', email: 'meera.sample@g2g-demo.example' }
const NEW_TASK = 'Send the welcome message'

module.exports = {
  slug: 'talent-onboarding',
  who: 'demo20_admin',
  viewport: { width: 1280, height: 1200 },
  async run(w) {
    const page = w.page
    const dialog = () => page.getByRole('dialog').last()
    page.on('dialog', (d) => { void d.accept() }) // the Suspend confirmation of the Employee Directory is the browser's own confirm()

    const purgeJourneys = async () => {
      // delete the journey(s) of Meera Sample left by earlier runs (the picture of the list must show only this run's journey)
      await w.open('/module/talent-management/onboarding')
      await page.getByRole('button', { name: /More Actions/ }).waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      for (let n = 0; n < 4; n++) {
        await page.getByRole('button', { name: /More Actions/ }).click()
        await page.getByRole('menuitem', { name: 'Browse all journeys' }).click()
        await dialog().waitFor({ state: 'visible', timeout: 60000 })
        await w.settleNow()
        const del = page.getByRole('button', { name: new RegExp('^Delete ' + CAND.first + ' ' + CAND.last) }).first()
        try { await del.waitFor({ state: 'visible', timeout: 15000 }) } catch { await w.press('Escape'); break }
        await del.click()
        await page.getByRole('dialog').filter({ hasText: 'Delete this onboarding journey?' }).getByRole('button', { name: 'Delete', exact: true }).click()
        await page.waitForTimeout(3500)
        await w.settleNow()
        await w.press('Escape').catch(() => {})
        await page.waitForTimeout(800)
      }
    }
    await purgeJourneys()

    w.onCleanup(async () => {
      await purgeJourneys()
      // 2. suspend the employee record the accepted offer created (the directory has no delete)
      await w.open('/module/organizational-management/user-management/employee-directory')
      await page.getByRole('button', { name: /Add Employee/i }).first().waitFor({ state: 'visible', timeout: 420000 })
      await page.getByLabel(/Search Employee/i).fill(`${CAND.first} ${CAND.last}`, { timeout: 5000 }).catch(() => {})
      await w.settleNow()
      await page.waitForTimeout(2500)
      const row = page.getByRole('row').filter({ hasText: CAND.email }).first()
      if (await row.count()) {
        w.notes.push('cleanup: employee row before Suspend: ' + (await row.innerText()).replace(/\s+/g, ' ').slice(0, 200))
        await row.getByRole('button').last().click()
        await page.getByRole('menuitem', { name: /Suspend Access/i }).click()
        await page.waitForTimeout(3000)
        await w.settleNow()
        w.notes.push('cleanup: employee suspended')
      } else w.notes.push('cleanup: no employee row found for the example e-mail')
    })

    await w.step(1, 'open Onboarding from the sidebar', async () => {
      await w.open('/dashboard')
      await w.sidebar(['Talent Management', 'Onboarding'])
      await page.getByRole('button', { name: /More Actions/ }).waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
    })

    await w.step(2, 'More Actions, Start from accepted offer', async () => {
      await w.click('More Actions')
      await page.getByRole('menuitem', { name: 'Start from accepted offer' }).waitFor({ state: 'visible', timeout: 30000 })
      await w.snap() // the menu is only on screen now
      await page.getByRole('menuitem', { name: 'Start from accepted offer' }).click()
      w.log('click', 'Start from accepted offer')
      await dialog().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      w.notes.push('Start dialog text before choosing: ' + (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 300))
    })

    await w.step(3, 'choose the Accepted offer', async () => {
      // 24 Dec 2026: the product cannot delete an offer, a candidate or (for the walk) a suspended employee, and earlier runs and readers use up the accepted offers, so the walk takes the FIRST
      // accepted offer that has no journey yet (any candidate will do) and cleans up after THAT person.
      await w.choose('Accepted offer', '*', { within: dialog() })
      await page.waitForTimeout(1500)
      const afterText = (await dialog().innerText()).replace(/\s+/g, ' ')
      w.notes.push('Start dialog text after choosing: ' + afterText.slice(0, 500))
      const m = /Candidate\s+([A-Z][a-z]+)\s+([A-Z][a-z]+)/.exec(afterText)
      if (m) { CAND.first = m[1]; CAND.last = m[2]; CAND.email = m[1].toLowerCase() + '.' + m[2].toLowerCase() + '@g2g-demo.example'; w.notes.push('person of this run: ' + m[1] + ' ' + m[2]) }
      await w.shot('start-dialog', '[role=dialog]', { pad: 8 })
    })

    await w.step(4, 'select Start onboarding', async () => {
      await w.click('Start onboarding', { within: dialog() })
      await dialog().waitFor({ state: 'hidden', timeout: 90000 }).catch(() => {})
      await w.settleNow()
      await page.getByText('Preboarding Tasks').first().waitFor({ state: 'visible', timeout: 60000 })
      await page.waitForTimeout(4000)
      await w.settleNow()
      w.notes.push('After Start onboarding, top of main: ' + ((await page.locator('main').first().innerText()).replace(/\s+/g, ' ').slice(0, 700)))
      await w.shotTop('started', 520)
    })

    await w.step(5, 'look at the Preboarding Tasks list', async () => {
      const rows = page.getByRole('row').filter({ has: page.getByRole('checkbox', { name: /^Select (?!all)/ }) })
      await rows.first().waitFor({ state: 'visible', timeout: 60000 })
      const texts = await rows.allInnerTexts()
      w.notes.push(`VERIFIED Preboarding Tasks rows (${texts.length}): ` + texts.map((t) => t.replace(/\s+/g, ' ').trim()).join(' || '))
      w.log('see', 'Preboarding Tasks')
      const card = await w.card('Preboarding Tasks').boundingBox()
      await w.shot('tasks', null, { clip: { x: Math.max(0, card.x - 6), y: Math.max(0, card.y - 6), width: Math.min(card.width + 12, 1180), height: 620 } })
    })

    await w.step(6, 'open the first task\'s menu and choose Mark Complete', async () => {
      const row = page.getByRole('row').filter({ has: page.getByRole('checkbox', { name: /^Select (?!all)/ }) }).first()
      await row.getByRole('button').last().click()
      await page.getByRole('menuitem', { name: 'Mark Complete' }).waitFor({ state: 'visible', timeout: 30000 })
      await w.snap()
      await page.getByRole('menuitem', { name: 'Mark Complete' }).click()
      w.log('click', 'Mark Complete')
      await page.waitForTimeout(3500)
      await w.settleNow()
      const first = page.getByRole('row').filter({ has: page.getByRole('checkbox', { name: /^Select (?!all)/ }) }).first()
      w.notes.push('VERIFIED first task row after Mark Complete: ' + (await first.innerText()).replace(/\s+/g, ' ').trim())
    })

    await w.step(7, 'select Add Task, type the task, select Add task', async () => {
      await w.click('Add Task', { nth: 0 })
      await dialog().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      w.notes.push('Add Task sheet starts with: ' + JSON.stringify(await dialog().locator('input,textarea').evaluateAll((els) => els.map((e) => [e.placeholder, e.value]))))
      await dialog().getByPlaceholder('e.g. Upload Identity Proof').fill(NEW_TASK); w.log('fill', 'Task')
      await w.shot('add-task', '[role=dialog]', { pad: 6 })
      await w.click('Add task', { within: dialog() })
      await dialog().waitFor({ state: 'hidden', timeout: 90000 }).catch(() => {})
      await w.settleNow()
      await page.getByText(NEW_TASK).first().waitFor({ state: 'visible', timeout: 60000 })
    })

    await w.step(8, 'open the Onboarding Journey tab', async () => {
      await w.click('Onboarding Journey', { nth: 0 })
      await w.settleNow()
      await page.waitForTimeout(2000)
      w.notes.push('Onboarding Journey tab text: ' + ((await page.locator('main').first().innerText()).replace(/\s+/g, ' ').slice(0, 900)))
      await w.shotTop('journey-tab', 640)
    })

    await w.step(9, 'reload, More Actions, Browse all journeys', async () => {
      await page.reload({ waitUntil: 'domcontentloaded', timeout: 420000 })
      await page.getByRole('button', { name: /More Actions/ }).waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      await w.click('More Actions')
      await page.getByRole('menuitem', { name: 'Browse all journeys' }).waitFor({ state: 'visible', timeout: 30000 })
      await w.snap()
      await page.getByRole('menuitem', { name: 'Browse all journeys' }).click()
      w.log('click', 'Browse all journeys')
      await dialog().waitFor({ state: 'visible', timeout: 60000 })
      const row = page.getByRole('row').filter({ hasText: CAND.last }).first()
      await row.waitFor({ state: 'visible', timeout: 90000 })
      w.notes.push('VERIFIED journey row after reload: ' + (await row.innerText()).replace(/\s+/g, ' ').trim())
      await w.shot('journeys', '[role=dialog]')
      await w.press('Escape')
    })
  },
}
