/* Walkthrough for guides/organizational-management/org-guided-setup.md. Read-only: nothing on the Guided Setup screen is saved unless a step button is used, and this walk uses none of the saving ones. */
module.exports = {
  slug: 'org-guided-setup',
  who: 'demo19_admin',
  viewport: { width: 1100, height: 1200 },
  async run(w) {
    const page = w.page
    const rail = () => page.getByRole('list', { name: 'Setup progress' })
    const content = () => page.locator('div.mx-auto.max-w-6xl').first()
    const top = async (name, height) => { const b = await content().boundingBox(); await w.shot(name, null, { clip: { x: b.x, y: b.y, width: b.width, height } }) }

    await w.step(1, 'open Guided Setup by its address', async () => {
      await w.open('/organization/setup') // not in the demo administrator's sidebar (no view right on that row), so it is opened by its address
      await page.getByRole('heading', { name: /Set up your organisation/i }).waitFor({ state: 'visible', timeout: 120000 })
      await rail().waitFor({ state: 'visible' })
    })

    await w.step(2, 'read the list on the left', async () => {
      await w.settleNow()
      await top('checklist', 640)
    })

    let target = null
    await w.step(3, 'select the first step that is not done', async () => {
      const items = rail().getByRole('listitem')
      const n = await items.count()
      for (let i = 0; i < n; i++) {
        const text = (await items.nth(i).innerText()) + ' ' + (await items.nth(i).textContent())
        if (!/\bDone\b/.test(text) && !/Review & finish/.test(text)) { target = items.nth(i); break }
      }
      if (!target) throw new Error('every step is already done in this organisation; pick another starting state')
      w.log('click', (await target.locator('span.text-sm').first().innerText()).trim())
      await target.getByRole('button').click()
      await w.settleNow()
      await top('step', 640)
    })

    await w.step(4, 'select the action button of that step', async () => {
      const heading = page.locator('section h2').first()
      await heading.waitFor({ state: 'visible' })
      const action = page.locator('section').getByRole('button').filter({ hasNotText: /Open|Back|Skip/ }).first()
      const label = (await action.innerText()).trim()
      w.log('click', label)
      await action.click()
      await w.settleNow()
      await page.goBack()
      await page.getByRole('heading', { name: /Set up your organisation/i }).waitFor({ state: 'visible', timeout: 60000 })
    })

    await w.step(5, 'select Continue', async () => {
      await w.click('Continue')
      await w.settleNow()
    })

    await w.step(6, 'open Review & finish', async () => {
      await rail().getByRole('button', { name: /Review & finish/i }).click()
      w.log('click', 'Review & finish')
      await page.getByText('Where you have got to').waitFor({ state: 'visible' })
      await top('review', 640)
      await page.getByRole('button', { name: /Finish and go to the dashboard/i }).waitFor({ state: 'visible' })
    })
  },
}
