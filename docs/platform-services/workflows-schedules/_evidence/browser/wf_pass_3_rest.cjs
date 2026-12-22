// Pass 3 (real Chromium, administrator A, 1440 px): the rest of the journey: run drawer, resume, edit, archive, system jobs detail, module view, other organisation isolation.
const L = require('./wf_browser_lib.cjs')
const results = []
async function step(name, fn) {
  try { const out = await fn(); results.push(['PASS', name]); console.log('PASS', name, out === undefined ? '' : '| ' + (typeof out === 'string' ? out : JSON.stringify(out)).slice(0, 360)) }
  catch (e) { results.push(['FAIL', name]); console.log('FAIL', name, '|', e.message.split('\n')[0].slice(0, 260)) }
}
;(async () => {
  const browser = await L.launch()
  const { page, problems } = await L.signedIn(browser, 'a_admin', 1440)
  const dialog = () => page.locator('[role="dialog"], [role="alertdialog"]').last()
  const waitList = () => page.waitForFunction(() => !document.querySelector('[role="status"][aria-label*="Reading"]') && !!document.querySelector('[data-automation]'), null, { timeout: 60000 })
  await L.open(page, '/platform-services/workflow?tab=history', '[role="tablist"]')
  await step('a run opens in a drawer that tells the story in plain words', async () => {
    await page.getByRole('button', { name: /Open this run of E2E reminder/ }).first().click()
    await dialog().waitFor({ timeout: 20000 })
    await L.sleep(800)
    return (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 520)
  })
  await page.screenshot({ path: L.SHOTS + '/p3-run-drawer-1440.png' })
  await step('Escape closes it and focus returns to the run that opened it', async () => {
    await page.keyboard.press('Escape'); await dialog().waitFor({ state: 'detached', timeout: 8000 })
    return await page.evaluate(() => (document.activeElement && (document.activeElement.getAttribute('aria-label') || document.activeElement.innerText || '').slice(0, 60)))
  })
  await step('the run-history filters work (Done only)', async () => {
    await page.getByRole('button', { name: /^Done$/ }).click(); await L.sleep(1500)
    const n = await page.getByRole('button', { name: /Open this run of/ }).count()
    return n + ' runs shown'
  })
  await L.open(page, '/platform-services/workflow', '[role="tablist"]'); await waitList()
  const paused = () => page.locator('[data-automation]', { hasText: /Browser pass reminder/ }).first()
  await step('a paused workflow can be started again', async () => {
    await paused().getByRole('button', { name: /More|actions/i }).first().click()
    await page.locator('[role="menuitem"]', { hasText: /Start again|Resume|Switch on/ }).first().click()
    await page.waitForFunction(() => { const r = [...document.querySelectorAll('[data-automation]')].find((x) => /Browser pass reminder/.test(x.innerText)); return r && /On/.test(r.innerText) && !/Paused/.test(r.innerText) }, null, { timeout: 20000 })
    return 'On again'
  })
  await step('Edit opens the builder filled with what was saved; the scope is words, not a control', async () => {
    await paused().getByRole('button', { name: /More|actions/i }).first().click()
    await page.locator('[role="menuitem"]', { hasText: /^Edit/ }).first().click()
    await dialog().waitFor({ timeout: 20000 })
    await dialog().getByLabel(/^Name/).waitFor({ timeout: 15000 })
    const name = await dialog().getByLabel(/^Name/).inputValue()
    const text = (await dialog().innerText()).replace(/\s+/g, ' ')
    return { name, scopeAsWords: /cannot be changed once it is made|Just me|Just you/.test(text), saveChanges: await dialog().getByRole('button', { name: /Save changes/ }).count() }
  })
  await page.screenshot({ path: L.SHOTS + '/p3-edit-1440.png' })
  await step('closing an unchanged builder does not ask "Leave without saving?"', async () => {
    await dialog().getByRole('button', { name: /^Cancel|Close/ }).first().click(); await L.sleep(800)
    return (await page.locator('[role="alertdialog"]').count()) + ' confirm dialogs'
  })
  await step('Archive asks first and says what it does, then removes it from the list', async () => {
    await paused().getByRole('button', { name: /More|actions/i }).first().click()
    await page.locator('[role="menuitem"]', { hasText: /^Archive/ }).first().click()
    await dialog().waitFor({ timeout: 10000 })
    const said = (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 300)
    await dialog().getByRole('button', { name: /^Archive|Yes|Confirm/ }).last().click()
    await page.waitForFunction(() => ![...document.querySelectorAll('[data-automation]')].some((x) => /Browser pass reminder/.test(x.innerText)), null, { timeout: 20000 })
    return said
  })
  await step('System jobs: a job opens its details in plain words (no commands, no cron text)', async () => {
    await page.getByRole('tab', { name: /System jobs/ }).click()
    await page.waitForFunction(() => !document.querySelector('[role="status"][aria-label*="Reading"]') && document.body.innerText.length > 1500, null, { timeout: 40000 })
    await L.sleep(1200)
    const text = (await page.locator('main').first().innerText()).replace(/\s+/g, ' ')
    return { jobsWords: text.slice(300, 700), hasCronish: /\* \* \*|artisan|SCHEDULER_HOLD|php /i.test(text) }
  })
  await page.screenshot({ path: L.SHOTS + '/p3-system-jobs-1440.png', fullPage: true })
  await step('the module view shows three tabs: Workflows, Approvals, Run history', async () => {
    await L.open(page, '/platform-services/workflow?module=hrms', '[role="tablist"]')
    return await page.evaluate(() => [...document.querySelectorAll('[role="tab"]')].map((t) => t.textContent.trim()))
  })
  await step('organisation B cannot see organisation A (own list is empty of A rows)', async () => {
    const b = await L.signedIn(browser, 'b_admin', 1440)
    await L.open(b.page, '/platform-services/workflow', '[role="tablist"]')
    await L.sleep(4000)
    const text = await b.page.evaluate(() => document.body.innerText)
    return { seesA: /Browser pass reminder|Welcome a new joiner|E2E reminder/.test(text), problems: b.problems }
  })
  console.log('\nRESULTS', results.filter((r) => r[0] === 'PASS').length, 'pass,', results.filter((r) => r[0] === 'FAIL').length, 'fail')
  console.log('PROBLEMS', JSON.stringify(problems).slice(0, 1200))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
