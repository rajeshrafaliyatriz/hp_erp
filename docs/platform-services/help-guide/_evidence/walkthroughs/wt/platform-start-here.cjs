/* Walkthrough for guides/platform-services/platform-start-here.md (Track E3). Look-only: runs as the demo administrator of G2G Demo Branch 1 (tenant 19) and opens each Platform Services tile
 * through the grid icon or the bar behind the arrow beside the bell, writing down what each screen says. It creates and saves nothing. */
module.exports = {
  slug: 'platform-start-here',
  who: 'demo19_admin',
  viewport: { width: 1280, height: 1000 },
  async run(w) {
    const page = w.page
    // 23 Dec (Track E4): the first visit to /intelligence took 317 s on 22 Dec and timed a whole walk out on 23 Dec (7 minutes without a navigation). Warm the slow routes in a SECOND TAB of the same
    // signed-in window while the walk goes on with the first tiles, so the compile is done by the time a step needs the route. The tab only opens the addresses; it clicks nothing.
    const warmTab = await page.context().newPage()
    ;(async () => {
      const lib = require('../hg_browser_lib.cjs')
      for (const r of ['/intelligence', '/platform-services/decentralized-knowledge-graph', '/platform-services/scheduler', '/module/300/ai-stack']) {
        try { await warmTab.goto(lib.WEB + r, { waitUntil: 'domcontentloaded', timeout: 900000 }) } catch (e) { /* the walk itself decides whether the route works */ }
      }
    })()
    w.onCleanup(async () => { await warmTab.close().catch(() => {}) })
    const bar = () => page.getByRole('navigation', { name: 'Platform services' })
    const main = async () => (await page.locator('main').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 1100)

    const openBar = async () => {
      // some screens (Intelligence) carry no bar: go back to the dashboard first
      if (!(await page.getByRole('button', { name: /Toggle platform services/i }).count())) await w.open('/dashboard')
      if (await bar().getByRole('link').first().isVisible().catch(() => false)) return
      w.log('click', 'Toggle platform services')
      await page.getByRole('button', { name: /Toggle platform services/i }).first().click()
      await bar().getByRole('link').first().waitFor({ state: 'visible', timeout: 30000 })
      await page.waitForTimeout(500)
    }
    // 23 Dec (Track E4): every tile is opened from a fresh dashboard, because the bar is scoped to the module of the screen it is opened on (a bar opened on a Platform Services page or after
    // Role & Permissions lacks Master setup), and the reader's first look at the bar is the one on the dashboard.
    const viaBar = async (name, url, readyText) => {
      await w.open('/dashboard')
      await w.snap() // F3: the dashboard is where the guide says to start (its sidebar icon Main Dashboard and the arrow beside the bell are on this screen)
      await openBar()
      w.log('click', name)
      await bar().getByRole('link', { name: new RegExp('^' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$') }).first().click()
      await page.waitForURL(new RegExp(url), { timeout: 900000, waitUntil: 'commit' })
      await page.getByText(readyText).filter({ visible: true }).first().waitFor({ state: 'visible', timeout: 900000 })
      await w.settleNow()
      await page.waitForTimeout(800)
      await w.snap()
      w.notes.push(`${name}: ${await main()}`)
    }

    await w.step(1, 'select the grid icon Platform services and AI', async () => {
      await w.open('/dashboard')
      w.log('click', 'Platform services and AI')
      await page.getByRole('button', { name: /Platform services and AI/i }).first().click()
      await page.getByText('Roles and permissions', { exact: true }).first().waitFor({ state: 'visible', timeout: 30000 })
      await page.waitForTimeout(600)
      await w.snap()
      w.notes.push('launcher text: ' + (await page.locator('body').innerText()).replace(/\s+/g, ' ').match(/Platform services.{0,260}/)?.[0])
      await w.shot('launcher', null, { clip: { x: 0, y: 0, width: 1280, height: 500 } })
      await w.press('Escape')
    })

    await w.step(2, 'select the arrow beside the bell, Toggle platform services', async () => {
      await openBar()
      const box = await bar().boundingBox()
      await w.shot('bar', null, { clip: { x: 0, y: 0, width: 1280, height: Math.round(box.y + box.height + 22) } })
      w.notes.push('bar items: ' + (await bar().innerText()).replace(/\s+/g, ' '))
    })

    await w.step(3, 'Roles and permissions from the grid icon', async () => {
      w.log('click', 'Platform services and AI')
      await page.getByRole('button', { name: /Platform services and AI/i }).first().click()
      await page.getByText('Roles and permissions', { exact: true }).first().waitFor({ state: 'visible', timeout: 30000 })
      await w.snap()
      w.log('click', 'Roles and permissions')
      await page.getByText('Roles and permissions', { exact: true }).first().click()
      await page.waitForURL(/role-and-permissions/, { timeout: 240000 })
      await page.getByText(/Role.{0,3}Permissions/i).filter({ visible: true }).first().waitFor({ state: 'visible', timeout: 240000 })
      await w.settleNow()
      w.notes.push('Roles and permissions went to: ' + page.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0] + ' | ' + (await main()))
      // Mobile app rights, the other tile of the same group
      w.log('click', 'Platform services and AI')
      await page.getByRole('button', { name: /Platform services and AI/i }).first().click()
      await page.getByText('Mobile app rights', { exact: true }).first().waitFor({ state: 'visible', timeout: 30000 })
      await w.snap()
      w.log('click', 'Mobile app rights')
      await page.getByText('Mobile app rights', { exact: true }).first().click()
      await page.waitForTimeout(3000)
      await w.settleNow()
      await w.snap()
      w.notes.push('Mobile app rights went to: ' + page.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0] + ' | ' + (await main()))
      // 23 Dec (Track F3): Roles and permissions is a screen of Organizational Management, so the bar opened here is that module's bar. Write down what it holds, open Workflows from it (a reader who goes on
      // from this screen does so) and then do what the guide says: the first icon of the sidebar, Main Dashboard, and the arrow beside the bell again.
      w.notes.push('VERIFIED sidebar on the Roles and permissions screen: ' + (await page.locator('[aria-label="Primary Navigation"]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 200) + ' | icons: ' + JSON.stringify(await page.locator('[aria-label="Primary Navigation"] button').evaluateAll((els) => els.map((e) => (e.getAttribute('aria-label') || e.innerText || '').replace(/\s+/g, ' ').trim()).filter(Boolean).slice(0, 8))))
      if (!(await bar().getByRole('link').first().isVisible().catch(() => false))) {
        w.log('click', 'Toggle platform services')
        await page.getByRole('button', { name: /Toggle platform services/i }).first().click()
        await bar().getByRole('link').first().waitFor({ state: 'visible', timeout: 30000 })
        await page.waitForTimeout(500)
      }
      w.notes.push('VERIFIED bar on the Roles and permissions screen: ' + (await bar().innerText()).replace(/\s+/g, ' ') + ' | Master setup in it: ' + (await bar().getByRole('link', { name: /^Master setup$/ }).count()))
      try {
        w.log('click', 'Workflows')
        await bar().getByRole('link', { name: /^Workflows$/ }).first().click()
        await page.waitForURL(/\/workflow/, { timeout: 600000, waitUntil: 'commit' })
        await page.getByText('Run history').filter({ visible: true }).first().waitFor({ state: 'visible', timeout: 600000 })
        await w.settleNow()
        w.notes.push('VERIFIED Workflows opened from the bar of a module screen: ' + page.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0] + ' | tabs: ' + JSON.stringify((await page.locator('main [role=tab]').filter({ visible: true }).allInnerTexts()).map((t) => t.trim())) + ' | the link at the top left reads: ' + JSON.stringify((await page.locator('main a').filter({ visible: true }).first().innerText().catch(() => '?')).trim()))
      } catch (e) { w.notes.push('Workflows from the module bar: ' + String(e.message).slice(0, 160)) }
      await w.sidebar(['Main Dashboard'])
      await page.waitForURL(/\/dashboard/, { timeout: 600000 })
      await w.settleNow()
      const openOnArrival = await bar().getByRole('link').first().isVisible().catch(() => false)
      await openBar() // the arrow beside the bell, as the guide says (it does nothing when the bar is open already)
      await w.snap()
      w.notes.push('VERIFIED after the first sidebar icon (Main Dashboard): ' + page.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0] + ' | the bar was open on arrival: ' + openOnArrival + ' | bar now: ' + (await bar().innerText()).replace(/\s+/g, ' '))
    })

    await w.step(4, 'Workflows', async () => {
      // the bar is scoped to the module of the screen it was opened on (?module=organization after Role & Permissions), and Master setup belongs to HRMS only: start again from the dashboard
      await w.open('/dashboard')
      await viaBar('Workflows', '/workflow', 'Run history')
      await w.shotTop('workflows', 420)
    })
    await w.step(5, 'Communication', async () => { await viaBar('Communication', '/communication', 'Rules'); await w.shotTop('communication', 420) })
    await w.step(6, 'Onboarding, Process builder, Field settings', async () => {
      await viaBar('Onboarding', '/onboarding', 'Organisation setup')
      await viaBar('Process builder', '/add-process', 'New process')
      await viaBar('Field settings', '/fields-configuration', 'Add employee')
    })
    await w.step(7, 'Master setup', async () => { await viaBar('Master setup', '/master-setup', 'Leave policy'); await w.shotTop('master-setup', 1000) })
    await w.step(8, 'Intelligence', async () => {
      // 23 Dec (Track F3): on a Platform services screen the Intelligence item of the bar is called "Platform Services Intelligence" (another page); plain "Intelligence" is in the dashboard's bar. Look at the first
      // (it only reads the bar, nothing is clicked), then open Intelligence the way the guide says: from the dashboard.
      try {
        await w.open('/platform-services/communication')
        await page.getByText('Rules').filter({ visible: true }).first().waitFor({ state: 'visible', timeout: 600000 })
        await openBar()
        w.notes.push('VERIFIED bar on a Platform services screen: ' + (await bar().innerText()).replace(/\s+/g, ' '))
        await w.snap()
      } catch (e) { w.notes.push('bar on a Platform services screen: could not be read: ' + String(e.message).slice(0, 160)) }
      await viaBar('Intelligence', '/intelligence', 'Organisation overview')
      w.notes.push('VERIFIED Intelligence screen: Toggle platform services buttons = ' + (await page.getByRole('button', { name: /Toggle platform services/i }).count()) + ' | the bar is open on arrival: ' + (await bar().getByRole('link').first().isVisible().catch(() => false)))
    })
    await w.step(9, 'Schedules, AI Stack, Knowledge Graph', async () => {
      await viaBar('Schedules', '/scheduler', 'System jobs')
      const failedBefore = w.problems.requests.length
      await viaBar('AI Stack', '/ai-stack', 'AI Stack')
      await page.waitForTimeout(4000)
      await w.settleNow()
      await w.snap() // the module's AI Stack title ("Main Dashboard AI Stack") shows after its data has loaded
      w.notes.push('VERIFIED AI Stack (from the dashboard bar) address: ' + page.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0] + ' | requests the server refused while it loaded: ' + JSON.stringify(w.problems.requests.slice(failedBefore)))
      await viaBar('Knowledge Graph', '/decentralized-knowledge-graph', 'Sync health')
      // The Knowledge Graph page never finishes loading ("Loading sync health...", 403 on its modules call; 156 s on 22 Dec, 150 s not settled on 23 Dec), so a step that ends there can never settle.
      // Say so in the notes, then end the step on the Platform services list, which settles and shows the status of every tile.
      w.notes.push('Knowledge Graph still says after 20 s: ' + (await main()))
      // F3: the guide says the Platform services list is behind the link at the top left of a tile's page: use that link
      const topLeft = page.locator('main a').filter({ visible: true }).first()
      w.notes.push('VERIFIED the link at the top left of the Knowledge Graph page reads: ' + JSON.stringify((await topLeft.innerText().catch(() => '?')).trim()))
      await topLeft.click()
      await page.waitForURL(/\/platform-services\/?(\?|$)/, { timeout: 900000 })
      await page.getByText('Total services').first().waitFor({ state: 'visible', timeout: 900000 })
      await w.settleNow()
      await w.snap()
      w.notes.push('Platform services list: ' + (await page.locator('main').first().innerText()).replace(/\s+/g, ' ').slice(0, 1500))
    })
  },
}
