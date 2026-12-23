/* Walkthrough for guides/document-library/docs-start-here.md (Track E3; rewritten by Track E4 on 23 Dec 2026). Look-only: runs as the demo administrator of G2G Demo Branch 1 (tenant 19), opens the
 * Document Library from the Platform services list (grid icon, Help guide, Platform services, Documents, Open Documents), and looks at its toolbar, search, filters, View menu, the places in the list on the
 * left and the Help guides panel. It uploads, moves and deletes nothing; the only thing it types is a search word, which it clears again. */
module.exports = {
  slug: 'docs-start-here',
  who: 'demo19_admin',
  viewport: { width: 1280, height: 1000 },
  async run(w) {
    const page = w.page
    const main = async () => (await page.locator('main').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 420)
    const listOpen = async (name) => {
      w.log('click', name)
      const rx = new RegExp('^' + name + '$')
      // All categories and All types are the product's own Select (role combobox); View is a menu button
      // a combobox takes no name from its content, so find it by the text it shows
      await page.getByRole('combobox').filter({ hasText: rx }).or(page.getByRole('button', { name: rx })).first().click()
      await page.waitForTimeout(800)
      const opts = (await page.getByRole('option').allInnerTexts().catch(() => [])).concat(await page.getByRole('menuitem').allInnerTexts().catch(() => []), await page.getByRole('menuitemradio').allInnerTexts().catch(() => []))
      w.notes.push(`${name} offers: ${opts.map((t) => t.trim()).filter(Boolean).join(' | ')}`)
      await w.snap()
      await w.press('Escape')
      await page.waitForTimeout(500)
    }

    await w.step(1, 'grid icon, Help guide, then Platform services', async () => {
      await w.open('/dashboard')
      w.log('click', 'Platform services and AI')
      await page.getByRole('button', { name: /Platform services and AI/i }).first().click()
      await page.getByText('Roles and permissions', { exact: true }).first().waitFor({ state: 'visible', timeout: 30000 })
      await page.waitForTimeout(500)
      await w.snap()
      w.log('click', 'Help guide')
      const tile = page.getByRole('link', { name: /^Help guide$/ }).or(page.getByRole('button', { name: /^Help guide$/ })).or(page.getByRole('menuitem', { name: /^Help guide$/ }))
      await tile.last().click()
      await page.getByLabel('Search guides').first().waitFor({ state: 'visible', timeout: 150000 })
      await w.settleNow()
      await w.snap()
      w.log('click', 'Platform services')
      await page.getByRole('link', { name: /Platform services/ }).filter({ hasText: /Platform services/ }).first().click()
      await page.getByText('Total services').first().waitFor({ state: 'visible', timeout: 150000 })
      await w.settleNow()
      const docs = page.getByRole('link', { name: /Documents/ }).first()
      w.notes.push('Documents row is a link: ' + ((await docs.count()) > 0) + ' ' + (await docs.getAttribute('href').catch(() => '')))
      await w.shotTop('services', 640)
    })

    await w.step(2, 'Documents, then Open Documents', async () => {
      const docs = page.getByRole('link', { name: /Documents/ }).first()
      w.log('click', 'Documents')
      await docs.click()
      // the Documents row opens the service's own page first; its button opens the library
      await page.getByRole('link', { name: /Open Documents/ }).or(page.getByRole('button', { name: /Open Documents/ })).first().waitFor({ state: 'visible', timeout: 150000 })
      await w.snap()
      w.notes.push('Documents service page: ' + (await page.locator('main').first().innerText()).replace(/\s+/g, ' ').slice(0, 400))
      w.log('click', 'Open Documents')
      await page.getByRole('link', { name: /Open Documents/ }).or(page.getByRole('button', { name: /Open Documents/ })).first().click()
      await page.getByRole('button', { name: /^Upload$/ }).first().waitFor({ state: 'visible', timeout: 150000 })
      await w.settleNow()
      w.notes.push('landed on ' + page.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0])
    })

    await w.step(3, 'look at the title, the two buttons and the list on the left', async () => {
      await w.settleNow()
      w.notes.push('library text: ' + (await main()))
      const rail = await page.evaluate(() => Array.from(document.querySelectorAll('aside, nav, ul')).map((e) => (e.innerText || '').replace(/\s+/g, ' ').trim()).filter((t) => /My Drive/.test(t) && /Bin/.test(t)).slice(0, 2))
      w.notes.push('left list text: ' + JSON.stringify(rail).slice(0, 500))
      await w.shotMain('library')
    })

    await w.step(4, 'type a word in Search documents', async () => {
      await page.getByPlaceholder(/Search by title/i).first().waitFor({ state: 'visible', timeout: 30000 })
      w.notes.push('search placeholder: ' + (await page.getByPlaceholder(/Search by title/i).first().getAttribute('placeholder')))
      await w.fill('Search documents', 'policy')
      await page.waitForTimeout(2500)
      await w.settleNow()
      w.notes.push('after typing a word: ' + (await main()))
      await w.snap()
      await w.fill('Search documents', '')
      await page.waitForTimeout(1500)
      await w.settleNow()
    })

    await w.step(5, 'All categories and All types', async () => {
      await listOpen('All categories')
      await listOpen('All types')
    })

    await w.step(6, 'View', async () => {
      await listOpen('View')
    })

    await w.step(7, 'Recent, Starred, Shared with me and Bin', async () => {
      for (const name of ['Recent', 'Starred', 'Shared with me', 'Bin']) {
        w.log('click', name)
        await page.getByRole('button', { name: new RegExp('^' + name + '$') }).first().click()
        await w.settleNow()
        await page.waitForTimeout(600)
        await w.snap()
        w.notes.push(`${name}: ${await main()}`)
      }
      await page.getByRole('button', { name: /^My Drive$/ }).first().click()
      await w.settleNow()
    })

    await w.step(8, 'Help guides in the list on the left', async () => {
      w.log('click', 'Help guides')
      await page.getByRole('button', { name: /^Help guides$/ }).first().click()
      await page.getByRole('dialog').first().getByText(/Help guide|Guides/).first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      w.notes.push('help panel: ' + (await page.getByRole('dialog').first().innerText()).replace(/\s+/g, ' ').slice(0, 500))
      await w.sheetTop('help-panel', 620)
      await w.press('Escape')
    })
  },
}
