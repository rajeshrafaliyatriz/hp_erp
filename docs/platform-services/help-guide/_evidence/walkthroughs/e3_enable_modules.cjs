// Track E3 helper: switch several modules on (or off) for one demo organisation in ONE session, through the product's Modules screen. node e3_enable_modules.cjs <who> [--off] "<Module>" ... (picture goes to D:/dev/hg-scratch/e3_/)
const lib = require('./hg_browser_lib.cjs')
async function main() {
  const args = process.argv.slice(2)
  const off = args.includes('--off')
  const [who, ...titles] = args.filter((a) => !a.startsWith('--'))
  const browser = await lib.launch()
  try {
    const { context, page, flight } = await lib.signedIn(browser, who)
    await lib.open(page, flight, '/settings/module-configuration')
    const verb = off ? 'Switch off' : 'Switch on'
    const names = await page.evaluate(() => Array.from(document.querySelectorAll('[role=switch]')).map((e) => e.getAttribute('aria-label') || e.innerText))
    console.log('switches: ' + JSON.stringify(names))
    let n = 0
    for (const title of titles) {
      const sw = page.getByRole('switch', { name: `${verb} ${title}` }).or(page.getByLabel(`${verb} ${title}`)).first()
      if (!(await sw.count())) { console.log(`no switch "${verb} ${title}" (already ${off ? 'off' : 'on'}, or a different name)`); continue }
      await sw.click(); n++
    }
    if (n) {
      const save = page.getByRole('button', { name: new RegExp(`^Save ${n} changes?$`) })
      await save.waitFor({ state: 'visible', timeout: 30000 })
      await save.click()
      // switching OFF asks first ("Switch off N modules?"; its confirm button reads "Switch off N"); without this click the save never happens and "Saved." never shows (found 23 Dec by Track E4, source module-configuration-page.tsx)
      if (off) await page.getByRole('button', { name: new RegExp(`^Switch off ${n}$`) }).click({ timeout: 30000 })
      await page.getByText(/^Saved\./).first().waitFor({ state: 'visible', timeout: 120000 })
      console.log(`saved ${n} change(s) for ${who}`)
    }
    await page.screenshot({ path: 'D:/dev/hg-scratch/e3_/modcfg-' + who + '.png' })
    await context.close()
  } finally { await browser.close() }
}
main().catch((e) => { console.error(String(e.stack || e).replace(/token=[^&\s]+/g, 'token=***')); process.exit(1) })
