/* Master Setup > Probation and notice THROUGH THE REAL SCREEN (22 Dec 2026).
 *   MS_WEB=http://localhost:3080 node ms_ui_probation.cjs explore <who e.g. c_admin>
 *   MS_WEB=...                   node ms_ui_probation.cjs save    <who> <months|none> <notice days>
 * Opens /platform-services/master-setup?module=talent as that person, opens "Probation and notice", prints what the screen says (never a token or a URL query), takes screenshots.
 * `save` types the two numbers into their labelled boxes, picks "Today", presses Save and prints the confirmation and the "What this does" sentences.
 */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')

const [mode = 'explore', who = 'c_admin', months = '6', notice = '60'] = process.argv.slice(2)
const OUT = path.join(__dirname, 'shots')
const WIDTH = Number(process.env.MS_WIDTH || 1440)
const shot = (page, name) => page.screenshot({ path: path.join(OUT, `ui-probation-${mode}-${who}-${name}-${WIDTH}.png`), fullPage: false })
const lines = async (page, from = 0, to = 40) => (await text(page, 8000)).split(String.fromCharCode(10)).slice(from, to).join(' | ')

;(async () => {
  const { browser, page, log } = await open(who, WIDTH, WIDTH < 600 ? 844 : 900)
  let step = 'start'
  try {
    step = 'open the page'
    await page.goto(WEB + '/platform-services/master-setup' + (process.env.MS_MODULE === '' ? '' : '?module=' + (process.env.MS_MODULE || 'talent')), { waitUntil: 'domcontentloaded', timeout: 180000 })
    if (!(await waitText(page, 'Probation and notice', 150000))) throw new Error('the list never showed Probation and notice; screen: ' + (await lines(page, 0, 30)))
    await settle(page)
    console.log('LIST: ' + (await lines(page, 0, 30)).slice(0, 900))
    await shot(page, '1-list')

    step = 'open Probation and notice'
    await page.getByText('Probation and notice').first().click()
    if (!(await waitText(page, 'Months of probation for a new joiner', 120000))) throw new Error('the form never opened; screen: ' + (await lines(page, 0, 40)))
    await settle(page)
    await page.waitForTimeout(1500)
    console.log('FORM: ' + (await lines(page, 0, 60)).slice(0, 1800))
    await shot(page, '2-form')

    if (mode === 'applies') {
      step = 'open Applies to'
      await page.getByRole('button', { name: /^Applies to/ }).first().click()
      await page.waitForTimeout(1500)
      await settle(page)
      console.log('APPLIES TO: ' + (await lines(page, 0, 80)).slice(900, 3200))
      await shot(page, '5-applies')
    }

    if (mode === 'category') {
      // an exception for one employee category: months and notice are the 3rd and 4th arguments, the category label comes from MS_CATEGORY (default Contract)
      step = 'open Applies to'
      await page.getByRole('button', { name: /^Applies to/ }).first().click()
      await page.waitForTimeout(1200)
      const sheet = page.locator('[role="dialog"]').first()
      step = 'choose A category'
      await sheet.getByText('A category', { exact: true }).click()
      await page.waitForTimeout(500)
      const pick = sheet.locator('select, [role="combobox"]').first()
      if ((await pick.evaluate((e) => e.tagName)) === 'SELECT') await pick.selectOption({ label: process.env.MS_CATEGORY || 'Contract' })
      else { await pick.click(); await page.getByRole('option', { name: process.env.MS_CATEGORY || 'Contract' }).first().click() }
      await page.waitForTimeout(400)
      await shot(page, '5-exception-chosen')
      await sheet.getByRole('button', { name: 'Add exception' }).click()
      await page.waitForTimeout(2500)
      await settle(page)
      console.log('AFTER ADD: ' + (await lines(page, 0, 80)).slice(700, 2600))
      await shot(page, '6-exception-added')
      const close = page.getByRole('button', { name: 'Close' })
      if (await close.count()) await close.last().click().catch(() => {})
      await page.waitForTimeout(800)
      step = 'type the numbers for the category'
      const use = page.getByRole('button', { name: 'Use these values' })
      if (await use.count()) { await use.first().click(); await page.waitForTimeout(400) }
      await page.getByLabel('Months of probation for a new joiner').fill(months)
      await page.getByLabel('Days of notice').fill(notice)
      await page.waitForTimeout(1800)
      await settle(page)
      await shot(page, '7-category-typed')
      step = 'save'
      await page.getByRole('button', { name: 'Save', exact: true }).last().click()
      if (!(await waitText(page, 'Saved.', 60000))) throw new Error('no "Saved." line; screen: ' + (await lines(page, 0, 30)))
      await settle(page)
      await shot(page, '8-category-saved')
      console.log('SAVED: ' + (await text(page, 4000)).split(String.fromCharCode(10)).filter((l) => /Saved\.|probation|notice/i.test(l)).slice(0, 8).join(' | '))
    }

    if (mode === 'save') {
      step = 'use the starting values if offered'
      const use = page.getByRole('button', { name: 'Use these values' })
      if (await use.count()) { await use.first().click(); await page.waitForTimeout(500) }

      step = 'type the probation months'
      const m = page.getByLabel('Months of probation for a new joiner')
      await m.fill(months === 'none' ? '' : months)
      step = 'type the notice days'
      await page.getByLabel('Days of notice').fill(notice)
      await page.waitForTimeout(1800)
      await settle(page)
      const body = (await text(page, 8000)).split(String.fromCharCode(10))
      const at = body.findIndex((l) => /What this does/.test(l))
      console.log('PREVIEW: ' + body.slice(at, at + 10).join(' | ').slice(0, 700))
      await shot(page, '3-typed')

      step = 'choose when it starts'
      const when = page.getByLabel('From when')
      if (await when.count()) await when.selectOption({ label: 'Today' })
      await settle(page)

      step = 'save'
      await page.getByRole('button', { name: 'Save', exact: true }).last().click()
      if (!(await waitText(page, 'Saved.', 60000))) throw new Error('no "Saved." line after Save; screen: ' + (await lines(page, 0, 30)))
      await settle(page)
      await shot(page, '4-saved')
      console.log('SAVED: ' + (await text(page, 3000)).split(String.fromCharCode(10)).filter((l) => /Saved\.|probation|notice|Notice/i.test(l)).slice(0, 8).join(' | '))
    }
  } catch (e) {
    console.log(`ERROR at "${step}": ` + String(e).slice(0, 500))
    try { await shot(page, 'error') } catch (e2) { /* ignore */ }
    console.log('SCREEN: ' + (await lines(page, 0, 40)).slice(0, 1800))
  }
  console.log('api:', log.api.filter((x) => x.includes('master-setup') || x.includes('offboarding')).join(' ; '))
  console.log('errors:', log.errors.slice(0, 6).join(' ; ') || 'none')
  await browser.close()
})()
