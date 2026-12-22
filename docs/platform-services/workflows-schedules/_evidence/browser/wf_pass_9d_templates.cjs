// Pass 9d (real Chromium, administrator A): the ready-made workflows for an event and for a department, built and switched on through the screen.
const L = require('./wf_browser_lib.cjs')
const TAG = Date.now().toString().slice(-5)
const results = []
async function step(name, fn) {
  try { const out = await fn(); results.push(['PASS', name]); console.log('PASS', name, out === undefined ? '' : '| ' + (typeof out === 'string' ? out : JSON.stringify(out)).slice(0, 420)) }
  catch (e) { results.push(['FAIL', name]); console.log('FAIL', name, '|', e.message.split('\n')[0].slice(0, 300)) }
}
;(async () => {
  const browser = await L.launch()
  const { page, problems } = await L.signedIn(browser, 'a_admin', 1440)
  const dlg = () => page.locator('[role="dialog"]').last()
  await L.open(page, '/platform-services/workflow', '[role="tablist"]')
  await page.waitForFunction(() => !!document.querySelector('[data-automation]'), null, { timeout: 60000 })
  const openNew = async () => {
    await page.getByRole('button', { name: /New workflow/ }).first().click(); await dlg().waitFor({ timeout: 20000 })
    await page.waitForFunction(() => document.querySelectorAll('[role="dialog"] button').length > 4, null, { timeout: 40000 })
  }
  await step('the ready-made choices are listed in plain words', async () => {
    await openNew()
    return (await page.evaluate(() => [...document.querySelectorAll('[role="dialog"] button')].map((b) => b.innerText.replace(/\s+/g, ' ').trim().slice(0, 70)).filter((t) => t && !/^(Cancel|Close)$/.test(t))))
  })
  await page.screenshot({ path: L.SHOTS + '/p9d-start-1440.png' })
  await page.keyboard.press('Escape'); await L.sleep(800)
  if (!process.env.ONLY_DEPT) await step('"Welcome a new joiner": an event workflow is previewed in a sentence and switched on', async () => {
    await dlg().locator('button', { hasText: /new joiner|new hire|welcome/i }).first().click()
    await dlg().getByLabel(/^Name/).waitFor({ timeout: 15000 })
    await dlg().getByLabel(/^Name/).fill('Welcome pass ' + TAG)
    await L.sleep(2500)
    const sentence = await page.locator('#wfb-sentence').innerText().catch(() => '(no sentence box)')
    await dlg().getByRole('button', { name: /Save and switch on/ }).click()
    await dlg().waitFor({ state: 'detached', timeout: 40000 })
    await page.waitForFunction((t) => [...document.querySelectorAll('[data-automation]')].some((r) => r.innerText.includes('Welcome pass ' + t) && /On/.test(r.innerText)), TAG, { timeout: 30000 })
    return { sentence: sentence.replace(/\s+/g, ' ').slice(0, 160) }
  })
  await step('"Weekly review for a department": asks for the department, previews, switches on', async () => {
    await openNew()
    await dlg().locator('button', { hasText: /department/i }).first().click()
    await dlg().getByLabel(/^Name/).waitFor({ timeout: 15000 })
    await dlg().getByLabel(/^Name/).fill('Dept pass ' + TAG)
    await L.sleep(1500)
    const said = (await dlg().innerText()).replace(/\s+/g, ' ').match(/Choose the department[^.]*\.[^.]*\./)
    await page.waitForFunction(() => { const b = document.getElementById('wfb-scope-ref'); return b && !b.disabled }, null, { timeout: 40000 })
    await dlg().locator('#wfb-scope-ref').scrollIntoViewIfNeeded()
    await page.screenshot({ path: L.SHOTS + '/p9d-before-dept-click-1440.png' })
    await page.evaluate(() => document.getElementById('wfb-scope-ref').click()); await L.sleep(900)
    await page.evaluate(() => { const o = [...document.querySelectorAll('[role="option"]')].find((x) => /WF Dept A1/.test(x.innerText)); o.click() })
    await page.waitForFunction(() => /This will run at[\s\S]{0,400}(AM|PM)/.test(document.querySelector('[role="dialog"]').innerText), null, { timeout: 30000 })
    const reach = (await dlg().innerText()).replace(/\s+/g, ' ').match(/Reaches \d+ people?[^.]*/)
    console.log('   before Save:', JSON.stringify(await page.evaluate(() => ({ buttons: [...document.querySelectorAll('[role="dialog"] button')].filter((b) => /Save|Cancel/.test(b.innerText)).map((b) => b.innerText.trim() + (b.disabled ? ' (disabled)' : '')), alerts: [...document.querySelectorAll('[role="dialog"] [role="alert"], [role="dialog"] [id$="-problem"]')].map((a) => a.innerText.trim().slice(0, 100)).filter(Boolean), tail: document.querySelector('[role="dialog"]').innerText.replace(/\s+/g, ' ').slice(-380) }))))
    await dlg().getByRole('button', { name: /Save and switch on/ }).click()
    await dlg().waitFor({ state: 'detached', timeout: 40000 })
    await page.waitForFunction((t) => [...document.querySelectorAll('[data-automation]')].some((r) => r.innerText.includes('Dept pass ' + t) && /On/.test(r.innerText) && /Department/i.test(r.innerText)), TAG, { timeout: 30000 })
    return { asked: said && said[0].slice(0, 120), reach: reach && reach[0] }
  })
  await page.screenshot({ path: L.SHOTS + '/p9d-list-after-1440.png' })
  console.log('RESULTS', results.filter((r) => r[0] === 'PASS').length, 'pass,', results.filter((r) => r[0] === 'FAIL').length, 'fail')
  console.log('PROBLEMS', JSON.stringify(problems).slice(0, 900))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
