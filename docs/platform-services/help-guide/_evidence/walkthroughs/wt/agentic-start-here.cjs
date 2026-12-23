/* Walkthrough for guides/agentic-ai/agentic-start-here.md (Track E3; rewritten by Track E4 on 23 Dec 2026). Look-only: runs as the demo administrator of G2G Demo Branch 1 (tenant 19) after Agentic AI was
 * switched on for that organisation through the Modules screen (e3_enable_modules.cjs; listed in tracks/E-content.md "Left behind").
 * THE AGENTIC AI MODULE IS NOT IN THE SIDEBAR: the sidebar hides it in code (hooks/use-sidebar-navigation.ts SIDEBAR_HIDDEN_ACCESS_LINKS). Its screens are reached from the grid icon (Platform services and AI):
 * the column "AI and insights" has a row "Agent Management" that opens a list of the screens (components/shell/gtg-platform-services-launcher.tsx). So every step here opens the grid panel, opens
 * Agent Management and picks the screen. It runs no agent, presses no Analyse / Run / Create / Deploy button (they call a paid AI model) and saves nothing. */
const { mainReady } = require('./e3-common.cjs')

module.exports = {
  slug: 'agentic-start-here',
  who: 'demo19_admin',
  viewport: { width: 1280, height: 1100 },
  async run(w) {
    const page = w.page
    const openAgentList = async () => {
      const panel = page.getByRole('dialog', { name: /Platform services/i })
      const am = panel.getByRole('button', { name: /Agent Management/ }).first()
      // the panel may still be open from the step before: a second click on the grid icon would shut it
      if (!(await am.isVisible().catch(() => false))) {
        w.log('click', 'Platform services and AI')
        await page.getByRole('button', { name: /Platform services and AI/i }).first().click()
      }
      await am.waitFor({ state: 'visible', timeout: 60000 })
      if ((await am.getAttribute('aria-expanded').catch(() => null)) !== 'true') {
        w.log('click', 'Agent Management')
        await am.click()
      }
      await page.waitForTimeout(800)
    }
    const info = () => page.evaluate(() => {
      const vis = (el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 }
      const norm = (t) => String(t || '').replace(/\s+/g, ' ').trim()
      const pick = (sel) => [...new Set(Array.from(document.querySelectorAll(sel)).filter(vis).map((e) => norm(e.getAttribute('aria-label') || e.innerText)).filter(Boolean))]
      const m = document.querySelector('main')
      const full = norm(m ? m.innerText : '')
      const flags = (full.match(/[^.!?]{0,80}\b(coming soon|not available|not ready|unfinished|in progress|beta|preview|placeholder|no [a-z ]{3,30} yet|nothing [a-z ]{3,30} yet|does not have access|could not be loaded|not set up|not configured)\b[^.!?]{0,80}/gi) || []).slice(0, 6)
      return { h: pick('main h1, main h2, main h3'), tabs: pick('main [role=tab]'), buttons: pick('main button').slice(0, 22), text: full.slice(0, 900), flags }
    })
    const winTop = (name, height = 700) => w.shot(name, null, { clip: { x: 0, y: 0, width: (page.viewportSize() || { width: 1280 }).width, height } })

    await w.step(1, 'grid icon, Agent Management', async () => {
      await w.open('/dashboard')
      // what the reader sees first: the sidebar has no Agentic AI icon
      const nav0 = await page.locator('[aria-label="Primary Navigation"]').first().boundingBox()
      w.notes.push('sidebar first look: ' + (await page.locator('[aria-label="Primary Navigation"]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 300))
      const sideNames = await page.locator('[aria-label="Primary Navigation"] button').evaluateAll((els) => els.map((e) => (e.getAttribute('aria-label') || e.innerText || '').replace(/\s+/g, ' ').trim()).filter(Boolean))
      w.notes.push('sidebar buttons: ' + sideNames.join(' | '))
      await openAgentList()
      await w.snap()
      w.notes.push('grid panel with Agent Management open: ' + (await page.locator('body').innerText()).replace(/\s+/g, ' ').match(/Platform services.{0,700}/)?.[0])
      await w.shot('panel', null, { clip: { x: 0, y: 0, width: (page.viewportSize() || { width: 1280 }).width, height: 620 } })
      await w.press('Escape')
    })

    const screens = [
      [2, 'Agentic Library', 'library'],
      [3, 'Agent Dashboard', 'dashboard'],
      [4, 'Create Agent', 'create'],
      [5, 'Run Log', null],
      [6, 'Analytics', null],
    ]
    for (const [n, label, shot] of screens) {
      await w.step(n, 'open ' + label + ' from Agent Management', async () => {
        const before = page.url()
        await openAgentList()
        const item = page.getByRole('dialog', { name: /Platform services/i }).getByRole('button', { name: new RegExp('^' + label + '$') }).filter({ visible: true }).first()
        await item.waitFor({ state: 'visible', timeout: 30000 })
        await w.snap()
        w.log('click', label)
        await item.click()
        await page.waitForFunction((b) => location.href !== b, before, { timeout: 300000 }).catch(() => {})
        await mainReady(w)
        await page.waitForTimeout(2000)
        const i = await info()
        w.notes.push(`step ${n} [${label}] url=${page.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0]} h=${JSON.stringify(i.h)} tabs=${JSON.stringify(i.tabs)} buttons=${JSON.stringify(i.buttons)} flags=${JSON.stringify(i.flags)} text="${i.text}"`)
        if (shot) await winTop(shot)
      })
    }
  },
}
