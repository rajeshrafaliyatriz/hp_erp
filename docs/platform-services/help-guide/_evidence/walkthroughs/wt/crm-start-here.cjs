/* Walkthrough for guides/sales-and-marketing/crm-start-here.md (Track E3; rewritten by Track E4 on 23 Dec 2026). Look-only: runs as the demo administrator of G2G Demo Branch 1 (tenant 19) after Sales & Marketing
 * Intelligence was switched on for that organisation through the Modules screen (e3_enable_modules.cjs; listed in tracks/E-content.md "Left behind").
 * The sidebar of this module is rearranged in code (the Signals tabs, Contacts, Products, Services, Outreach and Agent Run History are folded away), so the walk does not trust a list of names: step 1 opens the module and
 * every group of its menu and writes down every item, and the next steps open the first screens that really are in the menu (through the sidebar, group by group),
 * writing down what each screen says. It creates, sends and saves nothing. */
const { exploreMenu, mainReady, sidebarLogged } = require('./e3-common.cjs')

module.exports = {
  slug: 'crm-start-here',
  who: 'demo19_admin',
  viewport: { width: 1280, height: 1100 },
  async run(w) {
    const page = w.page
    // 23 Dec (Track E4, 12:50): with the machine at 95% CPU three clicks in a row (Leads, Opportunities, Organizations) had not changed the address after 90 s each, so the replay failed. The six routes are
    // therefore opened in a SECOND TAB of the same signed-in window while the walk goes on (the tab clicks nothing, it only asks for the addresses), and every step waits up to 5 minutes for the address to change.
    const warmTab = await page.context().newPage()
    ;(async () => {
      const lib = require('../hg_browser_lib.cjs')
      for (const r of ['/gtm/command-center', '/gtm/playbooks', '/module/crm/marketing/leads', '/module/crm/sales/opportunities', '/module/crm/marketing/organizations', '/module/crm/sales/quotes']) {
        try { await warmTab.goto(lib.WEB + r, { waitUntil: 'domcontentloaded', timeout: 900000 }) } catch (e) { /* the walk itself decides whether the route works */ }
      }
    })()
    w.onCleanup(async () => { await warmTab.close().catch(() => {}) })
    let items = []
    await w.step(1, 'select Sales & Marketing Intelligence in the sidebar', async () => {
      await w.open('/dashboard')
      // what the reader sees first: the sidebar shows only icons
      const nav0 = await page.locator('[aria-label="Primary Navigation"]').first().boundingBox()
      if (nav0) await w.shot('sidebar', null, { clip: { x: nav0.x, y: nav0.y, width: Math.max(nav0.width, 64), height: Math.min(nav0.height, 520) } })
      w.notes.push('sidebar first look: ' + (await page.locator('[aria-label="Primary Navigation"]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 300) + ' | width ' + (nav0 ? Math.round(nav0.width) : '?'))
      items = await exploreMenu(w, 'Sales & Marketing Intelligence')
      await page.getByText('Command Center').first().waitFor({ state: 'visible', timeout: 60000 }).catch(() => w.notes.push('menu text "Command Center" not seen'))
      await w.settleNow()
      const box = await page.locator('[aria-label="Primary Navigation"]').first().boundingBox()
      await w.shot('menu', null, { clip: { x: box.x, y: box.y, width: box.width, height: Math.min(box.height, 760) } })
    })

    // the real screens of the menu, in menu order: a screen is a sidebar button WITHOUT aria-expanded (a group has it); at most eight, once each. The path of each is its chain of groups.
    const stack = []
    const screens = []
    const seen = new Set()
    for (const x of items) {
      stack[x.depth] = x.name
      stack.length = x.depth + 1
      if (x.expanded === null && !seen.has(x.name)) { seen.add(x.name); screens.push({ name: x.name, path: ['Sales & Marketing Intelligence', ...stack.slice(0, x.depth), x.name] }) }
    }
    // E4 (23 Dec): the shared queue is long and every first visit of a CRM route is slow, so six screens are visited, in this order; the others are named from the menu list of step 1
    const WANT = ['Command Center', 'Playbooks', 'Leads', 'Opportunities & Deals', 'Organizations', 'Quotes']
    const links = WANT.map((name) => screens.find((x) => x.name === name)).filter(Boolean)
    w.notes.push('screens that will be opened: ' + links.map((l) => l.path.slice(1).join(' > ')).join(' | '))
    let n = 2
    for (const item of links) {
      const step = n++
      await w.step(step, 'open ' + item.path.slice(1).join(' > '), async () => {
        const before = page.url()
        // F3 (23 Dec): the same clicks as w.sidebar(), with what a reader sees written down (sidebar width, whether the item is on screen before the first click, which group had to be opened)
        try { w.notes.push(`SIDEBAR step ${step} [${item.path.slice(1).join(' > ')}]: ${await sidebarLogged(w, item.path)}`) } catch (e) { w.notes.push(`step ${step}: could not open ${item.path.slice(1).join(' > ')}: ${String(e.message).slice(0, 120)}`); return }
        await page.waitForFunction((b) => location.href !== b, before, { timeout: 300000 }).catch(() => {})
        await mainReady(w)
        await page.waitForTimeout(2000)
        const info = await page.evaluate(() => {
          const vis = (el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 }
          const norm = (t) => String(t || '').replace(/\s+/g, ' ').trim()
          const pick = (sel) => [...new Set(Array.from(document.querySelectorAll(sel)).filter(vis).map((e) => norm(e.getAttribute('aria-label') || e.innerText)).filter(Boolean))]
          const m = document.querySelector('main')
          const full = norm(m ? m.innerText : '')
          const flags = (full.match(/[^.!?]{0,80}\b(coming soon|not available|not ready|unfinished|in progress|beta|preview|placeholder|no [a-z ]{3,30} yet|nothing [a-z ]{3,30} yet|does not have access|could not be loaded|not set up|not configured)\b[^.!?]{0,80}/gi) || []).slice(0, 6)
          return { h: pick('main h1, main h2, main h3'), tabs: pick('main [role=tab]'), buttons: pick('main button').slice(0, 22), text: full.slice(0, 900), flags }
        })
        w.notes.push(`step ${step} [${item.path.slice(1).join(' > ')}] url=${page.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0]} h=${JSON.stringify(info.h)} tabs=${JSON.stringify(info.tabs)} buttons=${JSON.stringify(info.buttons)} flags=${JSON.stringify(info.flags)} text="${info.text}"`)
        if (item.name === 'Opportunities & Deals') {
          // F3 (23 Dec): the cold reader saw five board columns and had to scroll sideways for Closed Won and Closed Lost: write down which stage headers lie inside the visible part of the board
          const board = await page.evaluate(() => {
            const region = document.querySelector('[aria-label="Opportunity pipeline board"]')
            if (!region) return null
            const r = region.getBoundingClientRect()
            const heads = Array.from(region.querySelectorAll('span.font-semibold')).map((h) => { const b = h.getBoundingClientRect(); return { t: (h.innerText || '').replace(/\s+/g, ' ').trim(), inView: b.left >= r.left - 1 && b.right <= r.right + 1 } }).filter((x) => x.t)
            return { windowWidth: window.innerWidth, regionWidth: Math.round(r.width), scrollWidth: region.scrollWidth, scrollsSideways: region.scrollWidth > region.clientWidth + 1, stages: heads }
          })
          w.notes.push('BOARD step ' + step + ': ' + JSON.stringify(board))
        }
        if (step <= 7) await w.shot(String(item.name).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 24), null, { clip: { x: 0, y: 0, width: (page.viewportSize() || { width: 1280 }).width, height: 700 } })
      })
    }
  },
}
