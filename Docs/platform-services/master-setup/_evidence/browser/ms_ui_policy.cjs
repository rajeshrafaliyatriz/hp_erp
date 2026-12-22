/* Configure a leave policy THROUGH THE REAL SCREEN, the way a person does (Master Setup proof, 21 Dec 2026).
 *
 *   MS_WEB=http://localhost:3080 node ms_ui_policy.cjs <org letter a|b|c|d> <leave type tab> <example label> [when: Today | "Next leave year"] [opening: rules | left]
 *
 * Example:   node ms_ui_policy.cjs a "Casual Leave" "Once a year" Today rules
 *
 * It signs in as the organisation's administrator (a session file OUTSIDE the repository), opens /platform-services/master-setup, opens Leave policy, picks the example, reads the
 * "What this does" sentences, saves, turns the policy on and chooses how people begin, taking a screenshot at each step. It prints what is on screen and the Master Setup API calls the
 * page made; never a token and never a URL query. A step that cannot be done stops the script with the visible text, so nothing is "assumed" to have worked.
 */
const path = require('path')
const { open, text, waitText, settle, WEB } = require('./ms_browser_lib.cjs')

const [org = 'a', typeTab = 'Casual Leave', example = 'Once a year', when = 'Today', opening = 'rules'] = process.argv.slice(2)
const OUT = path.join(__dirname, 'shots')
const WIDTH = Number(process.env.MS_WIDTH || 1440)
const shot = (page, name) => page.screenshot({ path: path.join(OUT, `ui-${org}-${name}-${WIDTH}.png`), fullPage: false })
const lines = async (page, from = 0, to = 40) => (await text(page, 6000)).split('\n').slice(from, to).join(' | ')

;(async () => {
  const { browser, page, log } = await open(`${org}_admin`, WIDTH, WIDTH < 600 ? 844 : 900)
  let step = 'start'
  try {
    step = 'open the page'
    await page.goto(WEB + '/platform-services/master-setup', { waitUntil: 'domcontentloaded', timeout: 180000 })
    if (!(await waitText(page, 'Leave policy', 150000))) throw new Error('the list never showed Leave policy')
    await settle(page)
    await shot(page, '1-list')

    step = 'open Leave policy'
    await page.getByText('Leave policy').first().click()
    if (!(await waitText(page, 'Start from an example', 120000)) && !(await waitText(page, 'Days arrive', 5000))) throw new Error('the Leave policy form never opened')
    await settle(page)

    step = `choose the leave type ${typeTab}`
    await page.locator('[role="tab"], button').filter({ hasText: new RegExp('^' + typeTab) }).first().click()
    await settle(page)
    console.log('BEFORE EXAMPLE: ' + (await lines(page, 0, 18)))

    step = `pick the example ${example}`
    // The examples are radios inside labels, listed before the form's own "Days arrive" choice of the same words.
    const exampleLabel = page.locator('label', { hasText: example }).first()
    await exampleLabel.click()
    await page.waitForTimeout(1500)
    await settle(page)
    await shot(page, '2-example')
    const sentence = await lines(page, 0, 60)
    console.log('AFTER EXAMPLE: ' + sentence.slice(0, 1400))

    // Changes to the example, made the way a person makes them: press a choice, or type a number into a labelled box.
    //   MS_TWEAKS='[{"click":"Allow below zero"},{"fill":["Days below zero allowed","3"]}]'
    for (const tweak of JSON.parse(process.env.MS_TWEAKS || '[]')) {
      step = 'tweak ' + JSON.stringify(tweak)
      if (tweak.click) await page.locator('label', { hasText: tweak.click }).first().click()
      if (tweak.fill) await page.getByLabel(tweak.fill[0], { exact: true }).fill(tweak.fill[1])
      await page.waitForTimeout(900)
    }
    if (process.env.MS_TWEAKS) {
      await page.waitForTimeout(1200)
      await settle(page)
      await shot(page, '2b-tweaked')
      const preview = (await text(page, 6000)).split(String.fromCharCode(10))
      const at = preview.findIndex((l) => /What this does/.test(l))
      console.log('AFTER TWEAKS: ' + preview.slice(at, at + 14).join(' | ').slice(0, 900))
    }

    step = 'choose when it starts'
    await page.getByLabel('From when').selectOption({ label: when === 'Today' ? 'Today' : /Next leave year/ })
    await settle(page)
    await shot(page, '3-when')

    step = 'save'
    await page.getByRole('button', { name: 'Save', exact: true }).last().click()
    // Saving the first policy of an organisation that is not turned on opens the "Turn on" sheet by itself; on a phone, or for a later change, a confirm dialog comes first.
    if (!(await waitText(page, 'Saved.', 60000)) && !(await waitText(page, 'Turn on Leave policy', 5000))) throw new Error('no "Saved." line after Save; screen: ' + (await lines(page, 0, 30)))
    await shot(page, '4-saved')
    console.log('SAVED: ' + (await text(page, 2000)).split('\n').filter((l) => /Saved\./.test(l)).join(' | '))

    step = 'turn on: the sheet'
    if (!(await waitText(page, 'Turn on Leave policy', 60000))) {
      await page.getByRole('button', { name: /^Turn on/ }).first().click()
      if (!(await waitText(page, 'Turn on Leave policy', 60000))) throw new Error('the Turn on sheet never opened; screen: ' + (await lines(page, 0, 30)))
    }
    await settle(page)
    await page.waitForTimeout(1500)
    const sheet = page.locator('[role="dialog"]').first()
    console.log('TURN-ON SHEET: ' + (await sheet.innerText()).replace(/\n+/g, ' | ').slice(0, 1800))
    await shot(page, '5-turn-on-sheet')

    step = `choose how people begin: ${opening}`
    const wanted = opening === 'rules' ? 'The new rules, as if they had applied since the leave year began' : 'The days people have left now'
    await sheet.locator('label', { hasText: wanted }).first().click()
    await page.waitForTimeout(800)
    await shot(page, '6-opening-chosen')
    console.log('CHOSEN: ' + wanted)
    await sheet.getByRole('button', { name: /^Turn on for/ }).click()
    if (!(await waitText(page, ' is on for ', 90000))) throw new Error('no "is on for" line after turning on; screen: ' + (await lines(page, 0, 30)))
    await settle(page)
    await shot(page, '7-on')
    console.log('TURNED ON: ' + (await text(page, 2500)).split('\n').filter((l) => / is on for |On from|Scheduled/.test(l)).join(' | '))
  } catch (e) {
    console.log(`ERROR at "${step}": ` + String(e).slice(0, 500))
    try { await shot(page, 'error') } catch (e2) { /* ignore */ }
    console.log('SCREEN: ' + (await lines(page, 0, 40)).slice(0, 1800))
  }
  console.log('api:', log.api.filter((x) => x.includes('master-setup')).join(' ; '))
  console.log('errors:', log.errors.slice(0, 6).join(' ; ') || 'none')
  await browser.close()
})()
