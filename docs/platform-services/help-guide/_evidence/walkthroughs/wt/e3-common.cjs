/* Helpers shared by Track E3's walkthroughs (22 Dec 2026): put a practice guide into the Help guide of a demo organisation through the product's own Document Library, and take it out again.
 * Everything goes through the screens (Upload dialog, Help guide tab, right-click Delete). The practice PDFs are copies of guides this effort already built, read from output/pdf/ and uploaded
 * under their real title, so the pictures of the Help guide screen look like the finished product. They are kept for ONE organisation only (a non-master organisation's guide is tenant-scope). */
const fs = require('fs')
const path = require('path')


/** A document or folder tile of the Document Library grid. Clicking the NAME does nothing (the name only renames on a double click); the tile itself opens the item, so click its left padding. */
const tile = (page, name) => page.locator('div[role="button"]').filter({ has: page.getByRole('heading', { name, exact: true }) }).first()
async function clickTile(page, name) {
  const t = tile(page, name)
  await t.waitFor({ state: 'visible', timeout: 60000 })
  const box = await t.boundingBox()
  await t.click({ position: { x: 6, y: Math.round(box.height / 2) } })
}

const OUT_PDF = path.resolve(__dirname, '..', '..', '..', 'output', 'pdf')

/** Upload `<slug>.pdf` from output/pdf under `title`.pdf, placed on `module` (and optionally a screen label such as "Organization Setup › Department Management"). */
async function uploadGuide(w, { slug, title, module: moduleName, screen = '', kind, summary }) {
  const page = w.page
  const dialog = () => page.getByRole('dialog').first()
  const buffer = fs.readFileSync(path.join(OUT_PDF, slug + '.pdf'))
  await w.open('/documents')
  await page.getByRole('button', { name: /^Upload$/ }).first().waitFor({ state: 'visible', timeout: 420000 })
  await page.getByRole('button', { name: /^Upload$/ }).first().click()
  await dialog().getByRole('button', { name: /Upload files/i }).waitFor({ state: 'visible', timeout: 30000 })
  await page.getByLabel('Choose files to upload').setInputFiles({ name: title + '.pdf', mimeType: 'application/pdf', buffer })
  await dialog().getByText('Also publish as a Help guide').waitFor({ state: 'visible', timeout: 60000 })
  await dialog().getByText('Also publish as a Help guide').click()
  await dialog().getByLabel('Module', { exact: true }).waitFor({ state: 'visible', timeout: 30000 })
  await dialog().getByLabel('Module', { exact: true }).selectOption({ label: moduleName })
  if (screen) await dialog().getByLabel(/^Screen/).selectOption({ label: screen })
  await dialog().getByLabel('Kind of help').selectOption({ label: kind })
  await dialog().getByLabel('What can the reader do?').fill(summary)
  await dialog().getByRole('button', { name: /^Upload$/ }).click()
  await dialog().waitFor({ state: 'hidden', timeout: 120000 }).catch(() => {})
  await w.settleNow()
}

/** Take every practice guide in `titles` off the Help guide and delete its document (to the Bin). Safe to call when some are already gone. */
async function removeGuides(w, titles) {
  const page = w.page
  const dialog = () => page.getByRole('dialog').first()
  await w.open('/documents')
  await page.getByRole('button', { name: /^Upload$/ }).first().waitFor({ state: 'visible', timeout: 420000 })
  const folder = page.getByRole('button', { name: /^Help Guides$/ }).first()
  if (await folder.count()) { await folder.click(); await w.settleNow() }
  for (const title of titles) {
    for (let i = 0; i < 3; i++) {
      if (!(await tile(page, title).count())) break
      // first take it off the Help guide (a click on the tile opens the detail window), then delete the document
      await clickTile(page, title)
      await dialog().getByRole('button', { name: /^Help guide$/ }).waitFor({ state: 'visible', timeout: 60000 })
      await dialog().getByRole('button', { name: /^Help guide$/ }).click()
      const rm = dialog().getByRole('button', { name: /Remove from Help guide/ })
      await rm.first().waitFor({ state: 'visible', timeout: 30000 }).catch(() => {})
      while (await rm.count()) {
        await rm.first().click()
        await dialog().getByRole('button', { name: /^Remove$/ }).click()
        await dialog().getByText(/Removed from the Help guide/).first().waitFor({ state: 'visible', timeout: 60000 }).catch(() => {})
        await page.waitForTimeout(800)
      }
      await page.keyboard.press('Escape')
      await page.waitForTimeout(500)
      await tile(page, title).click({ button: 'right' })
      await page.getByRole('menuitem', { name: /^Delete$/ }).click()
      await page.getByRole('button', { name: /^Remove it$/ }).click()
      await w.settleNow()
      await page.waitForTimeout(1200)
    }
  }
}

/** Wait until <main> holds real text (a static skeleton does not count: settle() cannot see one). */
async function mainReady(w, minChars = 80, timeout = 420000) {
  const page = w.page
  const until = Date.now() + timeout
  for (;;) {
    const n = await page.evaluate(() => { const m = document.querySelector('main'); return m ? m.innerText.trim().length : 0 }).catch(() => 0)
    if (n >= minChars) break
    if (Date.now() > until) throw new Error('main never filled with text')
    await page.waitForTimeout(1000)
  }
  await w.settleNow()
}

/** F3 (23 Dec): the same clicks as `w.sidebar(labels)`, with what a reader sees written down: the width of the sidebar before the first click (72 = icons only), whether the last item is already on
 *  screen, and for every label whether it had to be clicked (a group is opened only when the next label is not on screen). Returns one sentence for the replay notes. */
async function sidebarLogged(w, labels) {
  const nav = w.page.locator('[aria-label="Primary Navigation"]').first()
  const esc = (t) => String(t).replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
  const rxFor = (t) => new RegExp('^\\s*' + esc(t) + '(\\.\\s*Click to open.*|\\s*)$', 'i')
  const exact = (t) => new RegExp('^\\s*' + esc(t) + '\\s*$', 'i')
  const find = (t) => nav.getByRole('link', { name: rxFor(t) }).or(nav.getByRole('button', { name: rxFor(t) })).or(nav.getByText(exact(t))).filter({ visible: true }).first()
  const facts = []
  const box = await nav.boundingBox().catch(() => null)
  facts.push('sidebar width before the first click ' + (box ? Math.round(box.width) : '?'))
  const last = labels[labels.length - 1]
  facts.push(`"${last}" on screen before any click: ${(await find(last).count()) > 0}`)
  for (let i = 0; i < labels.length; i++) {
    const item = find(labels[i])
    await item.waitFor({ state: 'visible', timeout: 60000 })
    w.log('sidebar', labels[i])
    if (i === labels.length - 1) { await item.click(); facts.push(`clicked "${labels[i]}"`); break }
    const already = await find(labels[i + 1]).count()
    if (!already) { await item.click(); await w.settleNow(); facts.push(`clicked "${labels[i]}" ("${labels[i + 1]}" was not on screen)`) }
    else facts.push(`did not click "${labels[i]}" ("${labels[i + 1]}" was on screen already)`)
  }
  return facts.join('; ')
}

/** One look-only step: open a screen through the sidebar (labels = the chain of names), wait for real content, write down what it says (headings, buttons, first lines), optionally take a picture of the top of <main>. */
async function look(w, n, title, labels, { shot = null, height = 700, ready = null } = {}) {
  await w.step(n, title, async () => {
    const before = w.page.url()
    try { w.notes.push(`SIDEBAR step ${n} [${labels.join(' > ')}]: ${await sidebarLogged(w, labels)}`) } catch (e) {
      // E4 (23 Dec): an item that is not in this organisation's sidebar is a fact for the guide, not a failed walk
      w.notes.push(`step ${n} [${labels.join(' > ')}] NOT FOUND IN THE SIDEBAR: ${String(e.message).slice(0, 120)}`)
      return
    }
    // E4 (23 Dec): a slow first visit of a route left the OLD screen on show while the notes were written (the Overview notes held the Main Dashboard) and the picture was cut; wait for the address to change first
    await w.page.waitForFunction((b) => location.href !== b, before, { timeout: 300000 }).catch(() => {})
    if (ready) await w.page.getByText(ready).first().waitFor({ state: 'visible', timeout: 420000 })
    await mainReady(w)
    await w.page.waitForTimeout(2000)
    const info = await w.page.evaluate(() => {
      const vis = (el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 }
      const norm = (t) => String(t || '').replace(/\s+/g, ' ').trim()
      const pick = (sel) => [...new Set(Array.from(document.querySelectorAll(sel)).filter(vis).map((e) => norm(e.getAttribute('aria-label') || e.innerText)).filter(Boolean))]
      const m = document.querySelector('main')
      const full = norm(m ? m.innerText : '')
      // E4 (23 Dec): longer excerpt, and every sentence that says a screen is unfinished, empty or refused, so a start-here guide can say so plainly
      const flags = (full.match(/[^.!?]{0,80}(coming soon|not available|not ready|unfinished|in progress|beta|preview|placeholder|no [a-z ]{3,30} yet|nothing [a-z ]{3,30} yet|does not have access|could not be loaded|not set up|not configured)[^.!?]{0,80}/gi) || []).slice(0, 6)
      return { h: pick('main h1, main h2, main h3'), tabs: pick('main [role=tab]'), buttons: pick('main button').slice(0, 20), text: full.slice(0, 900), flags }
    })
    w.notes.push(`step ${n} [${labels.join(' > ')}] h=${JSON.stringify(info.h)} tabs=${JSON.stringify(info.tabs)} buttons=${JSON.stringify(info.buttons)} flags=${JSON.stringify(info.flags)} text="${info.text}"`)
    // the top of the whole window (header, sidebar and screen), not a crop of <main>, whose box moved while the sidebar opened
    if (shot) await w.shot(shot, null, { clip: { x: 0, y: 0, width: (w.page.viewportSize() || { width: 1280 }).width, height } })
  })
}

/** E4: open a module in the sidebar, then every GROUP under it, and write down every item. The sidebar draws groups AND screens as <button>s (there are no links): a group has aria-expanded, a screen has none,
 *  so only a button with aria-expanded="false" is clicked here (clicking a screen would leave the page). Returns the items: { kind, name, expanded, depth }. */
const MODULE_NAMES = ['Main Dashboard', 'Organizational Management', 'Capability Intelligence', 'Talent Management', 'LMS', 'HRIT Management', 'Task Management', 'Agentic AI', 'Sales & Marketing Intelligence', 'Support', 'Reports']
async function exploreMenu(w, moduleName) {
  await w.sidebar([moduleName])
  await w.settleNow()
  const nav = w.page.locator('[aria-label="Primary Navigation"]').first()
  const read = () => w.page.evaluate(() => {
    const n = document.querySelector('[aria-label="Primary Navigation"]')
    if (!n) return []
    const vis = (el) => { const r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0 }
    return Array.from(n.querySelectorAll('a, button')).filter(vis).map((e) => {
      let depth = 0
      for (let p = e.parentElement; p && p !== n; p = p.parentElement) if (p.className && typeof p.className === 'string' && /(^|\s)ml-4(\s|$)/.test(p.className)) depth++
      return { kind: e.tagName.toLowerCase(), name: (e.getAttribute('aria-label') || e.innerText || '').replace(/\s+/g, ' ').trim().slice(0, 90), expanded: e.getAttribute('aria-expanded'), depth, href: e.tagName === 'A' ? (e.getAttribute('href') || '').split('?')[0] : '' }
    }).filter((x) => x.name)
  })
  const isOtherModule = (x) => /Click to open/.test(x.name) || (MODULE_NAMES.includes(x.name) && x.name !== moduleName) || /sidebar|navigation/i.test(x.name)
  let items = await read()
  const opened = new Set()
  for (let round = 0; round < 4; round++) {
    const groups = items.filter((x) => x.kind === 'button' && x.expanded === 'false' && !isOtherModule(x) && !opened.has(x.name))
    if (!groups.length) break
    for (const g of groups) {
      opened.add(g.name)
      const gi = nav.getByRole('button', { name: g.name, exact: true }).filter({ visible: true }).first()
      if (await gi.count()) { await gi.click().catch(() => {}); await w.page.waitForTimeout(500) }
    }
    items = await read()
  }
  items = items.filter((x) => !isOtherModule(x))
  w.notes.push('FULL MENU of ' + moduleName + ' (g = group, s = screen, number = depth): ' + items.map((x) => `${x.expanded === null ? 's' : 'g'}${x.depth}:${x.name}`).join(' | '))
  return items
}

/** Look at the Help guide screen as ANOTHER demo person (a second window of the same browser: no second browser, no second lock) and return what the guide list says. Read-only. */
async function peekHelpGuide(w, who) {
  const lib = require('../hg_browser_lib.cjs')
  const browser = w.page.context().browser()
  const { context, page, flight } = await lib.signedIn(browser, who, { width: 1440, height: 1100 })
  try {
    await lib.open(page, flight, '/platform-services/help-guide')
    await page.getByLabel('Search guides').first().waitFor({ state: 'visible', timeout: 150000 })
    await page.waitForTimeout(3000)
    await lib.settle(page, flight)
    // 23 Dec (Track F3): the rail (every module with its number of guides) and the title of every guide in the list, not only the first 500 characters of the page
    const rail = (await page.getByLabel('Modules and guide activity').innerText().catch(() => '?')).replace(/\s+/g, ' ').slice(0, 500)
    const titles = await page.getByRole('group', { name: /^All guides$|Search results/ }).getByRole('button').allInnerTexts().catch(() => [])
    return `${(await page.locator('main').first().innerText()).replace(/\s+/g, ' ').slice(0, 300)} || RAIL: ${rail} || GUIDES (${titles.length}): ${titles.map((t) => t.replace(/\s+/g, ' ').trim().slice(0, 70)).join(' ; ')}`
  } finally { await context.close() }
}

module.exports = { uploadGuide, removeGuides, mainReady, look, exploreMenu, sidebarLogged, tile, clickTile, peekHelpGuide, OUT_PDF }
