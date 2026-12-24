#!/usr/bin/env node
/* One-off set-up for the walkthroughs: switch a module ON for a demo organisation through the product's own Modules screen (/settings/module-configuration), exactly as an administrator would.
 *   node hg_enable_module.cjs <who> "<Module title>" [--off]
 * Why: the synthetic organisations 19 and 20 come with only Main Dashboard, Organizational Management and Capability Intelligence, so Task Management has no screens to walk until it is switched on.
 * The change is recorded in tracks/C-content.md. `--off` switches it off again. Prints no token. Closes the browser it opens. */
'use strict'
const lib = require('./hg_browser_lib.cjs')

async function main() {
  const args = process.argv.slice(2)
  const off = args.includes('--off')
  const [who, title] = args.filter((a) => !a.startsWith('--'))
  const browser = await lib.launch()
  try {
    const { context, page, flight } = await lib.signedIn(browser, who)
    await lib.open(page, flight, '/settings/module-configuration')
    const verb = off ? 'Switch off' : 'Switch on'
    const sw = page.getByRole('switch', { name: `${verb} ${title}` }).or(page.getByLabel(`${verb} ${title}`)).first()
    if (!(await sw.count())) {
      const already = await page.getByLabel(`${off ? 'Switch on' : 'Switch off'} ${title}`).count()
      console.log(already ? `${title} is already ${off ? 'off' : 'on'} for ${who}'s organisation; nothing to do` : `no switch named "${verb} ${title}" on the screen`)
      await context.close()
      return
    }
    await sw.click()
    const save = page.getByRole('button', { name: /^Save 1 change$/ })
    await save.waitFor({ state: 'visible', timeout: 30000 })
    await save.click()
    // switching OFF asks first ("Switch off 1 module?"; confirm button "Switch off 1"); added 23 Dec by Track E4, source components/settings/module-configuration-page.tsx
    if (off) await page.getByRole('button', { name: /^Switch off 1$/ }).click({ timeout: 30000 })
    await page.getByText(/^Saved\./).first().waitFor({ state: 'visible', timeout: 120000 })
    console.log(`${title}: switched ${off ? 'off' : 'on'} for the organisation of ${who}`)
    await context.close()
  } finally {
    await browser.close()
  }
}
main().catch((e) => { console.error(String(e.stack || e).replace(/token=[^&\s]+/g, 'token=***')); process.exit(1) })
