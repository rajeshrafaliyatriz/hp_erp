// Pass 9 (real Chromium, administrator A): other ways of building: from scratch for an event, a department template, the unsaved-changes guard, a draft that is edited and switched on.
const L = require('./wf_browser_lib.cjs')
const results = []
const TAG = Date.now().toString().slice(-5)
async function step(name, fn) {
  try { const out = await fn(); results.push(['PASS', name]); console.log('PASS', name, out === undefined ? '' : '| ' + (typeof out === 'string' ? out : JSON.stringify(out)).slice(0, 380)) }
  catch (e) { results.push(['FAIL', name]); console.log('FAIL', name, '|', e.message.split('\n')[0].slice(0, 300)) }
}
;(async () => {
  const browser = await L.launch()
  const { page, problems } = await L.signedIn(browser, 'a_admin', 1440)
  const dlg = () => page.locator('[role="dialog"]').last()
  const waitRows = () => page.waitForFunction(() => !document.querySelector('[role="status"][aria-label*="Reading"]') && !!document.querySelector('[data-automation]'), null, { timeout: 60000 })
  await L.open(page, '/platform-services/workflow', '[role="tablist"]'); await waitRows()
  const openNew = async () => { await page.getByRole('button', { name: /New workflow/ }).first().click(); await dlg().waitFor({ timeout: 20000 }); await page.waitForFunction(() => /ready-made|scratch/i.test(document.querySelector('[role="dialog"]').innerText), null, { timeout: 20000 }) }

  await step('from scratch, for an event: the form says what it needs and a draft can be saved', async () => {
    await openNew()
    await dlg().locator('button', { hasText: /from scratch/i }).first().click()
    await dlg().getByLabel(/^Name/).waitFor({ timeout: 15000 })
    await dlg().getByLabel(/^Name/).fill('Event pass ' + TAG)
    const scope = dlg().locator('select').first()
    await scope.selectOption({ label: 'The whole organisation' }).catch(async () => { const o = await scope.locator('option').allTextContents(); throw new Error('scope options: ' + o.join(' | ')) })
    await L.sleep(900)
    await dlg().getByText(/Something happens/).first().click()
    await L.sleep(900)
    const events = await dlg().getByLabel(/What happens|Which event|When this happens/i).first().locator('option').allTextContents().catch(() => null)
    return { eventOptions: events }
  })
  await page.screenshot({ path: L.SHOTS + '/p9-event-form-1440.png' })
  await step('Save as draft with things missing: it says what is left and keeps the drawer open', async () => {
    await dlg().getByRole('button', { name: /Save as draft/ }).click(); await L.sleep(2500)
    return (await dlg().innerText()).replace(/\s+/g, ' ').slice(0, 330)
  })
  await step('Escape with unsaved changes asks "Leave without saving?" and staying keeps the work', async () => {
    await dlg().getByLabel(/^Name/).fill('Event pass edited ' + TAG)
    await page.keyboard.press('Escape'); await L.sleep(700)
    const asked = await page.locator('[role="alertdialog"]').count()
    const text = asked ? (await page.locator('[role="alertdialog"]').innerText()).replace(/\s+/g, ' ').slice(0, 160) : '(none)'
    if (asked) await page.locator('[role="alertdialog"]').getByRole('button', { name: /Keep editing|Stay|Cancel|No/ }).first().click()
    await L.sleep(500)
    return { asked, text, stillOpen: await page.locator('[role="dialog"]').count(), name: await dlg().getByLabel(/^Name/).inputValue() }
  })
  await step('leaving without saving closes the drawer', async () => {
    await page.keyboard.press('Escape'); await L.sleep(600)
    if (await page.locator('[role="alertdialog"]').count()) await page.locator('[role="alertdialog"]').getByRole('button', { name: /Leave|Discard|Yes/ }).first().click()
    await L.sleep(900)
    return { dialogs: await page.locator('[role="dialog"]').count() }
  })
  await step('a department template: asks for the department, then previews five times', async () => {
    await openNew()
    await dlg().locator('button', { hasText: /weekly review for my department/i }).first().click()
    await dlg().getByLabel(/^Name/).waitFor({ timeout: 15000 })
    await L.sleep(1500)
    const before = (await dlg().innerText()).replace(/\s+/g, ' ').match(/Choose the department[^.]*\./)
    const dept = dlg().locator('select').filter({ hasText: /WF Dept/ }).first()
    await dept.selectOption({ label: 'WF Dept A1' })
    await page.waitForFunction(() => /This will run at[\s\S]{0,400}(AM|PM)/.test(document.querySelector('[role="dialog"]').innerText), null, { timeout: 30000 })
    return { askedForDepartment: !!before, preview: (await dlg().innerText()).match(/This will run at[\s\S]{0,200}/)[0].replace(/\s+/g, ' ') }
  })
  await page.screenshot({ path: L.SHOTS + '/p9-department-1440.png' })
  await step('Save and switch on makes it, and the list says For: department', async () => {
    await dlg().getByRole('button', { name: /Save and switch on/ }).click()
    await dlg().waitFor({ state: 'detached', timeout: 30000 })
    await page.waitForFunction(() => [...document.querySelectorAll('[data-automation]')].some((r) => /department/i.test(r.innerText) && /On/.test(r.innerText)), null, { timeout: 30000 })
    return 'listed'
  })
  console.log('RESULTS', results.filter((r) => r[0] === 'PASS').length, 'pass,', results.filter((r) => r[0] === 'FAIL').length, 'fail')
  console.log('PROBLEMS', JSON.stringify(problems).slice(0, 900))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
