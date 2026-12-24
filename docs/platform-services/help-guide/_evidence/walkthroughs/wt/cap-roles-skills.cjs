/* Walkthrough for guides/capability-intelligence/cap-roles-skills.md. Runs as the demo administrator of G2G Demo Branch 2 (dev tenant 20; Capability Intelligence is on).
 * Adds one job role, one task of that role and one skill through Roles, Tasks & Skills, looks at them after a reload, then deletes all three again (Delete icon, confirm).
 * The role has its own name (Customer Support Lead) so the fixture used by the Talent guides (Customer Support Executive) is never touched. 22 Dec 2026 (Track D2). */
const { mainReady, escapeRx, pickById } = require('./talent-common.cjs')
const ROLE = 'Customer Support Lead'
const TASK = 'Reply to open customer tickets within one working day'
const SKILL = 'Ticket handling'

module.exports = {
  slug: 'cap-roles-skills',
  who: 'demo20_admin',
  viewport: { width: 1180, height: 1500 },
  async run(w) {
    const page = w.page
    const dialog = () => page.locator('[role=dialog],[role=alertdialog]').last()
    const tab = (name) => page.locator('[role=tab]').filter({ hasText: name }).first()
    const openTab = async (name) => { await tab(name).click({ timeout: 60000 }); await w.settleNow(); await page.waitForTimeout(1200) }
    const stripShot = async (name, h = 360) => {
      const t = await page.getByRole('tablist').first().boundingBox()
      await w.shot(name, null, { clip: { x: Math.max(0, t.x - 8), y: Math.max(0, t.y - 6), width: Math.min(t.width + 16, 1180), height: h } })
    }

    // Delete one tile of a tab. On the card view the Edit and Delete icons are covered until the pointer is over the tile: hover first.
    const deleteTile = async (tabName, text, label) => {
      await openTab(tabName)
      for (let n = 0; n < 3; n++) {
        const del = page.getByRole('button', { name: new RegExp('^Delete ' + escapeRx(label)) }).first()
        if (!(await del.count())) break
        const tile = page.getByText(text, { exact: true }).first()
        await tile.hover().catch(() => {})
        await page.waitForTimeout(1200)
        await del.click({ timeout: 10000 })
        await page.waitForTimeout(2500) // "Checking what depends on it..." runs first
        await dialog().getByRole('button', { name: 'Delete', exact: true }).click()
        await page.waitForTimeout(3000)
        await w.settleNow()
      }
    }

    w.onCleanup(async () => {
      await w.open('/module/capability-intelligence/capability-library')
      await page.getByRole('button', { name: 'Add Job Role' }).first().waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      await deleteTile('Skill', SKILL, SKILL)
      await deleteTile('Job Role Task', TASK, TASK)
      await deleteTile('Job Role', ROLE, ROLE)
    })

    await w.step(1, 'open Roles, Tasks & Skills from the sidebar', async () => {
      await w.open('/dashboard')
      // what the reader sees first: the sidebar shows only icons
      const nav = await page.locator('[aria-label="Primary Navigation"]').first().boundingBox()
      w.notes.push('sidebar first look: ' + (await page.locator('[aria-label="Primary Navigation"]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 200) + ' | width ' + (nav ? Math.round(nav.width) : '?'))
      if (nav) await w.shot('sidebar', null, { clip: { x: nav.x, y: nav.y, width: Math.max(nav.width, 64), height: Math.min(nav.height, 360) } })
      await w.sidebar(['Capability Intelligence', 'Capability Model', 'Roles, Tasks & Skills'])
      await page.getByRole('button', { name: 'Add Job Role' }).first().waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      await w.snap()
      await stripShot('library', 340)
    })

    await w.step(2, 'select Add Job Role', async () => {
      await w.click('Add Job Role', { nth: 0 })
      await dialog().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
    })

    await w.step(3, 'type the Job Role, choose the Department and the Status', async () => {
      await dialog().locator('#lib-jobrole').fill(ROLE); w.log('fill', 'Job Role')
      await dialog().getByRole('combobox').first().click()
      await page.getByRole('option', { name: /^Sales$/ }).first().click(); w.log('choose', 'Department')
      await dialog().getByRole('combobox').filter({ hasText: /Select status/ }).click()
      await page.getByRole('option', { name: /^Active$/ }).first().click(); w.log('choose', 'Status')
      w.notes.push('Add Job Role window text: ' + (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 900))
      await w.shot('role-form', '[role=dialog]')
    })

    await w.step(4, 'select Add Job Role in the window', async () => {
      await w.click('Add Job Role', { within: dialog() })
      await page.getByText('Job role created successfully').first().waitFor({ state: 'visible', timeout: 60000 })
      w.log('see', 'Job role created successfully')
      await w.settleNow()
      await page.getByText(ROLE, { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
      w.notes.push('after Add Job Role, tab labels: ' + (await page.locator('[role=tab]').allInnerTexts()).map((t) => t.replace(/\s+/g, ' ')).join(' | '))
      await stripShot('role-added', 300)
    })

    await w.step(5, 'reload the page', async () => {
      // 23 Dec (Track E4): the Job Role list of the Add Task window comes from the library "meta", which the screen reads when it opens and never again after an add (source: hooks/use-competency-libraries.ts
      // `useLibraryMeta`, components/domain/competency/cm-libraries-taxonomy.tsx). Without this reload the role that was just added is not in that list and the tab numbers stay at 0.
      w.notes.push('tab labels BEFORE the reload: ' + (await page.locator('[role=tab]').allInnerTexts()).map((t) => t.replace(/\s+/g, ' ')).join(' | '))
      await page.reload({ waitUntil: 'domcontentloaded', timeout: 420000 })
      await page.getByRole('button', { name: 'Add Job Role' }).first().waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      w.notes.push('VERIFIED tab labels AFTER the first reload: ' + (await page.locator('[role=tab]').allInnerTexts()).map((t) => t.replace(/\s+/g, ' ')).join(' | '))
      await w.snap()
    })

    await w.step(6, 'open Job Role Task, select Add Task, fill it in', async () => {
      await openTab('Job Role Task')
      await w.click('Add Task', { nth: 0 })
      await dialog().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      w.notes.push('Add Task window text: ' + (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 900))
      await dialog().locator('#lib-task').fill(TASK); w.log('fill', 'Task')
      w.log('choose', 'Department', { option: await pickById(w, 'lib-department', /^Sales$/, { within: dialog() }) })
      await page.waitForTimeout(1500)
      w.log('choose', 'Job Role', { option: await pickById(w, 'lib-jobrole', new RegExp(escapeRx(ROLE)), { within: dialog() }) })
      await w.snap() // the window is gone at the end of the step: the replay must see its labels now
      await w.shot('task-form', '[role=dialog]')
      await w.click('Add Task', { within: dialog() })
      await page.getByText(/created successfully/i).first().waitFor({ state: 'visible', timeout: 20000 }).then(async () => w.notes.push('notice after Add Task: ' + (await page.getByText(/created successfully/i).first().innerText()))).catch(() => w.notes.push('no "created successfully" notice seen after Add Task'))
      await dialog().waitFor({ state: 'hidden', timeout: 60000 }).catch(() => {})
      await w.settleNow()
      await page.getByText(TASK, { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
    })

    await w.step(7, 'open Skill, select Add Skill, fill it in', async () => {
      await openTab('Skill')
      await w.click('Add Skill', { nth: 0 })
      await dialog().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      w.notes.push('Add Skill window text: ' + (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 900))
      await dialog().locator('#lib-title').fill(SKILL); w.log('fill', 'Title')
      w.notes.push('Add Skill status box shows before the choice: ' + (await dialog().locator('#lib-status').innerText().catch(() => '?')).replace(/\s+/g, ' '))
      w.log('choose', 'Status', { option: await pickById(w, 'lib-status', /^Active$/, { within: dialog() }) })
      w.notes.push('Add Skill status box shows after the choice: ' + (await dialog().locator('#lib-status').innerText().catch(() => '?')).replace(/\s+/g, ' '))
      await w.snap()
      await w.shot('skill-form', '[role=dialog]')
      await w.click('Add Skill', { within: dialog() })
      await page.getByText(/created successfully/i).first().waitFor({ state: 'visible', timeout: 20000 }).then(async () => w.notes.push('notice after Add Skill: ' + (await page.getByText(/created successfully/i).first().innerText()))).catch(() => w.notes.push('no "created successfully" notice seen after Add Skill'))
      await dialog().waitFor({ state: 'hidden', timeout: 60000 }).catch(() => {})
      await w.settleNow()
      await page.getByText(SKILL, { exact: true }).first().waitFor({ state: 'visible', timeout: 60000 })
    })

    await w.step(8, 'reload and look at the three tabs', async () => {
      await page.reload({ waitUntil: 'domcontentloaded', timeout: 420000 })
      await page.getByRole('button', { name: 'Add Job Role' }).first().waitFor({ state: 'visible', timeout: 420000 })
      await mainReady(w)
      w.notes.push('VERIFIED tab labels after reload: ' + (await page.locator('[role=tab]').allInnerTexts()).map((t) => t.replace(/\s+/g, ' ')).join(' | '))
      for (const [name, text] of [['Job Role', ROLE], ['Job Role Task', TASK], ['Skill', SKILL]]) {
        await openTab(name)
        const seen = await page.getByText(text, { exact: true }).count()
        w.notes.push('VERIFIED after reload, tab ' + name + ' shows "' + text + '": ' + (seen > 0))
      }
      await openTab('Job Role')
    })
  },
}
