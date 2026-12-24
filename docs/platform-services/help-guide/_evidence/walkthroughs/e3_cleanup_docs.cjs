// e3: remove practice guides from tenant 19's Document Library through the screens. node e3_cleanup_docs.cjs "<title>" ...
const lib = require('./hg_browser_lib.cjs')
async function main() {
  const titles = process.argv.slice(2)
  const browser = await lib.launch()
  try {
    const { context, page, flight } = await lib.signedIn(browser, 'demo19_admin', { width: 1440, height: 1100 })
    await lib.open(page, flight, '/documents')
    await page.getByRole('button', { name: /^Upload$/ }).first().waitFor({ state: 'visible', timeout: 120000 })
    await page.getByRole('button', { name: /^Help Guides$/ }).first().click()
    await lib.settle(page, flight)
    for (const title of titles) {
      for (let i = 0; i < 3; i++) {
        const tile = page.locator('div[role="button"]').filter({ has: page.getByRole('heading', { name: title, exact: true }) }).first()
        if (!(await tile.count())) { console.log('no tile: ' + title); break }
        console.log('tile found: ' + title)
        const bx = await tile.boundingBox()
        await tile.click({ position: { x: 6, y: Math.round(bx.height / 2) } })
        const dlg = page.getByRole('dialog').first()
        await dlg.getByRole('button', { name: /^Help guide$/ }).waitFor({ state: 'visible', timeout: 60000 })
        await dlg.getByRole('button', { name: /^Help guide$/ }).click()
        await page.waitForTimeout(1500)
        const rm = dlg.getByRole('button', { name: /Remove from Help guide/ })
        let n = 0
        while ((await rm.count()) && n++ < 5) {
          await rm.first().click()
          await dlg.getByRole('button', { name: /^Remove$/ }).click()
          await page.waitForTimeout(2500)
          console.log('removed one placement')
        }
        await page.keyboard.press('Escape')
        await page.waitForTimeout(800)
        await tile.click({ button: 'right' })
        await page.waitForTimeout(800)
        await page.screenshot({ path: 'D:/dev/hg-scratch/e3_/cleanup-menu.png' })
        const del = page.getByRole('menuitem', { name: /^Delete$/ })
        console.log('menu items: ' + JSON.stringify(await page.getByRole('menuitem').allInnerTexts()))
        try { await del.click({ timeout: 15000 }) } catch (e) { console.log('plain click failed: ' + String(e.message).slice(0, 700)); await page.screenshot({ path: 'D:/dev/hg-scratch/e3_/cleanup-fail.png' }); await del.click({ force: true, timeout: 15000 }) }
        await page.getByRole('button', { name: /^Remove it$/ }).click({ timeout: 15000 })
        await lib.settle(page, flight)
        await page.waitForTimeout(1500)
        console.log('deleted: ' + title)
      }
    }
    await context.close()
  } catch (e) { console.error(String(e.message || e).slice(0, 1500)); await (async () => {})(); process.exitCode = 1 } finally { await browser.close() }
}
main()
