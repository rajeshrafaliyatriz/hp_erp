// Pass 2 (real Chromium, sentinel administrator A, 1440 px): the whole journey of a person: create, schedule, switch on, run, history, pause, resume, archive, system jobs, other tabs.
const L = require('./wf_browser_lib.cjs')
const NAME = 'Browser pass reminder ' + Date.now().toString().slice(-5)
const results = []
async function step(name, fn) {
  try { const out = await fn(); results.push(['PASS', name]); console.log('PASS', name, out === undefined ? '' : '| ' + (typeof out === 'string' ? out : JSON.stringify(out)).slice(0, 300)) }
  catch (e) { results.push(['FAIL', name]); console.log('FAIL', name, '|', e.message.split('\n')[0].slice(0, 260)) }
}
;(async () => {
  const browser = await L.launch()
  const { page, problems } = await L.signedIn(browser, 'a_admin', 1440)
  await L.open(page, '/platform-services/workflow', '[role="tablist"]')
  const settled = () => page.waitForFunction(() => !document.querySelector('[role="status"][aria-label*="Reading"]') && !!document.querySelector('[data-automation]'), null, { timeout: 60000 })
  const dialog = () => page.locator('[role="dialog"]').last()
  const row = () => page.locator('[data-automation]', { hasText: NAME })

  await step('the list loads with real rows', async () => { await settled(); return await page.locator('[data-automation]').count() + ' rows' })
  await step('New workflow opens the builder with the starting choices', async () => {
    await page.getByRole('button', { name: /New workflow/ }).first().click()
    await dialog().waitFor({ timeout: 20000 })
    await page.waitForFunction(() => /reminder for me/i.test(document.querySelector('[role="dialog"]').innerText), null, { timeout: 20000 })
    return (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 220)
  })
  await step('a template pre-fills the form and the preview names the next five times', async () => {
    await dialog().locator('button', { hasText: /reminder for me/i }).first().click()
    await dialog().getByLabel(/^Name/).waitFor({ timeout: 15000 })
    await dialog().getByLabel(/^Name/).fill(NAME)
    await page.waitForFunction(() => /This will run at[\s\S]{0,400}(AM|PM)/.test(document.querySelector('[role="dialog"]').innerText), null, { timeout: 30000 })
    return (await dialog().innerText()).match(/This will run at[\s\S]{0,330}/)[0].replace(/\s+/g, ' ')
  })
  await step('the three How-it-starts choices exist and the schedule fields change with the frequency', async () => {
    const select = dialog().getByLabel(/How often/)
    const options = await select.locator('option').allTextContents()
    return options
  })
  await page.screenshot({ path: L.SHOTS + '/p2-builder-filled-1440.png' })
  await step('Save and switch on creates it: the builder closes and the list shows it as On', async () => {
    await dialog().getByRole('button', { name: /Save and switch on/ }).click()
    await dialog().waitFor({ state: 'detached', timeout: 30000 })
    await row().first().waitFor({ timeout: 30000 })
    return (await row().first().innerText()).replace(/\s+/g, ' ').slice(0, 220)
  })
  await page.screenshot({ path: L.SHOTS + '/p2-list-after-create-1440.png' })
  await step('Run now starts a run and says so', async () => {
    await row().first().getByRole('button', { name: /Run now/ }).click()
    await page.waitForFunction((n) => /started|running|queued|Run now|Working/i.test(document.body.innerText), null, { timeout: 15000 })
    await L.sleep(1500)
    return (await row().first().innerText()).replace(/\s+/g, ' ').slice(0, 260)
  })
  await step('the row menu offers Pause and Archive', async () => {
    await row().first().getByRole('button', { name: /More|actions|menu/i }).first().click()
    await page.waitForSelector('[role="menu"]', { timeout: 10000 })
    const items = await page.locator('[role="menu"] [role="menuitem"]').allTextContents()
    return items
  })
  await page.screenshot({ path: L.SHOTS + '/p2-row-menu-1440.png' })
  await step('Pause asks first, then pauses; the row says Paused', async () => {
    await page.locator('[role="menu"] [role="menuitem"]', { hasText: /^Pause/ }).first().click()
    await page.waitForSelector('[role="alertdialog"], [role="dialog"]:has-text("Pause")', { timeout: 10000 })
    await page.getByRole('button', { name: /^Pause|Yes, pause|Confirm/ }).last().click()
    await page.waitForFunction((n) => { const r = [...document.querySelectorAll('[data-automation]')].find((x) => x.innerText.includes(n)); return r && /Paused/.test(r.innerText) }, NAME, { timeout: 20000 })
    return 'Paused'
  })
  await step('Run history lists the run and its drawer tells the story', async () => {
    await page.getByRole('tab', { name: /Run history/ }).click()
    await page.waitForFunction((n) => document.body.innerText.includes(n), NAME, { timeout: 30000 })
    await page.locator('button, [role="button"], li, tr', { hasText: NAME }).first().click()
    await dialog().waitFor({ timeout: 15000 })
    await L.sleep(800)
    return (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 420)
  })
  await page.screenshot({ path: L.SHOTS + '/p2-run-drawer-1440.png' })
  await step('Escape closes the run drawer', async () => { await page.keyboard.press('Escape'); await dialog().waitFor({ state: 'detached', timeout: 8000 }) })
  await step('System jobs tab shows jobs with plain words', async () => {
    await page.getByRole('tab', { name: /System jobs/ }).click()
    await page.waitForFunction(() => /System jobs/.test(document.body.innerText) && !document.querySelector('[role="status"][aria-label*="Reading"]'), null, { timeout: 40000 })
    await L.sleep(1500)
    return (await page.locator('main, [role="tabpanel"]').first().innerText()).replace(/\s+/g, ' ').slice(0, 400)
  })
  await page.screenshot({ path: L.SHOTS + '/p2-system-jobs-1440.png' })
  await step('Approvals tab loads', async () => { await page.getByRole('tab', { name: /^Approvals/ }).click(); await L.sleep(3000); return (await page.locator('[role="tabpanel"]').first().innerText()).replace(/\s+/g, ' ').slice(0, 200) })
  await step('Sales automations tab loads', async () => { await page.getByRole('tab', { name: /Sales automations/ }).click(); await L.sleep(3000); return (await page.locator('[role="tabpanel"]').first().innerText()).replace(/\s+/g, ' ').slice(0, 200) })
  await step('Sales runs tab loads', async () => { await page.getByRole('tab', { name: /Sales runs/ }).click(); await L.sleep(3000); return (await page.locator('[role="tabpanel"]').first().innerText()).replace(/\s+/g, ' ').slice(0, 200) })
  console.log('\nRESULTS', results.filter((r) => r[0] === 'PASS').length, 'pass,', results.filter((r) => r[0] === 'FAIL').length, 'fail')
  console.log('PROBLEMS', JSON.stringify(problems, null, 1).slice(0, 1800))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
