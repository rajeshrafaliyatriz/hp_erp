#!/usr/bin/env node
/* Delete every role with the given name in a demo organisation through the Role & Permissions screen (what the org-roles-permissions walk leaves behind when its own cleanup fails).
 *   node hg_cleanup_roles.cjs <who> "<Role name>" */
'use strict'
const lib = require('./hg_browser_lib.cjs')
async function main() {
  const [who, name] = process.argv.slice(2)
  const browser = await lib.launch()
  try {
    const { context, page, flight } = await lib.signedIn(browser, who, { width: 1100, height: 1200 })
    await lib.open(page, flight, '/module/organizational-management/user-management/role-and-permissions')
    await page.getByText('Access Roles').first().waitFor({ state: 'visible', timeout: 420000 })
    for (let n = 0; n < 10; n++) {
      const items = page.getByText(name, { exact: true })
      const count = await items.count()
      console.log(`roles named "${name}" on the list: ${count}`)
      if (!count) break
      await items.first().click()
      await page.getByRole('heading', { name: new RegExp(`${name} Permissions`, 'i') }).waitFor({ state: 'visible', timeout: 30000 })
      const del = page.getByRole('button', { name: /^Delete role$/ }).first()
      if (!(await del.isEnabled())) { console.log('Delete role is disabled for this one (people hold it or it is built in); stopping'); break }
      await del.click()
      const confirm = page.getByRole('alertdialog').getByRole('button', { name: /^Delete role$/ })
      await confirm.waitFor({ state: 'visible', timeout: 15000 })
      await confirm.click()
      await lib.settle(page, flight, { quietMs: 1500 })
      console.log('deleted one')
    }
    await context.close()
  } finally {
    await browser.close()
  }
}
main().catch((e) => { console.error(String(e.stack || e).replace(/token=[^&\s]+/g, 'token=***')); process.exit(1) })
