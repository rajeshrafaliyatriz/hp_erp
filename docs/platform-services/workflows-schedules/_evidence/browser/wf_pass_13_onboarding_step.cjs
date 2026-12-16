// Pass 13 (real Chromium, administrator A): the Talent step "Start onboarding for the new hire" in the builder and in Run history, as a person would meet it.
//
// Run AFTER e2e_onboarding_step.py (which leaves the workflow "E2E start onboarding" ON with its runs, and the sentinel people and fixtures); servers as in pass 11.
//   - the ready-made workflow is offered in plain words; its drawer shows the step with nothing to fill in, and a sentence that says what it does;
//   - the builder offers a person only the one fact of a hire they can write a condition on (the e-mail address), never the offer number;
//   - for a workflow aimed at ONE DEPARTMENT the step is not offered (it changes shared records); for the whole organisation it is;
//   - Save and switch on makes it and the list says it is On;
//   - Run history shows what the real runs did, in the server's own sentences: started, nothing new, no offer, not in this organisation.
const L = require('./wf_browser_lib.cjs')
const results = []
async function step(name, fn) {
  try { const out = await fn(); results.push(['PASS', name]); console.log('PASS', name, out === undefined ? '' : '| ' + (typeof out === 'string' ? out : JSON.stringify(out)).slice(0, 700)) }
  catch (e) { results.push(['FAIL', name]); console.log('FAIL', name, '|', e.message.split('\n')[0].slice(0, 500)) }
}
const TEMPLATE = /Start onboarding when someone is hired/i
const STEP = 'Start onboarding for the new hire'

;(async () => {
  const browser = await L.launch()
  const { page, problems } = await L.signedIn(browser, 'a_admin', 1440)
  const dlg = () => page.locator('[role="dialog"]').last()
  const waitRows = () => page.waitForFunction(() => !document.querySelector('[role="status"][aria-label*="Reading"]') && !!document.querySelector('[data-automation]'), null, { timeout: 90000 })
  const openNew = async () => { await page.getByRole('button', { name: /New workflow/ }).first().click(); await dlg().waitFor({ timeout: 20000 }); await page.waitForFunction(() => /ready-made|scratch/i.test(document.querySelector('[role="dialog"]').innerText), null, { timeout: 30000 }); await L.sleep(800) }
  const discard = async () => {
    await page.keyboard.press('Escape'); await L.sleep(700)
    if (await page.locator('[role="alertdialog"]').count()) await page.locator('[role="alertdialog"]').getByRole('button', { name: /Leave|Discard|Yes/ }).first().click()
    await L.sleep(800)
  }
  await L.open(page, '/platform-services/workflow', '[role="tablist"]'); await waitRows()

  await step('the ready-made workflow is offered in plain words', async () => {
    await openNew()
    const card = dlg().locator('button', { hasText: TEMPLATE }).first()
    await card.waitFor({ timeout: 20000 })
    const text = (await card.innerText()).replace(/\s+/g, ' ')
    if (!/accepted job offer/i.test(text)) throw new Error('its description does not say what it does: ' + text)
    return text.slice(0, 260)
  })
  await L.shot(page, 'p13-template-card', 1440)

  await step('its drawer shows the step by name, with nothing to fill in, and a sentence that says what it does', async () => {
    await dlg().locator('button', { hasText: TEMPLATE }).first().click()
    await dlg().getByLabel(/^Name/).waitFor({ timeout: 20000 }); await L.sleep(1500)
    const name = await dlg().getByLabel(/^Name/).inputValue()
    const text = (await dlg().innerText()).replace(/\s+/g, ' ')
    if (!text.includes(STEP)) throw new Error('the step is not on the form: ' + text.slice(0, 300))
    const params = await dlg().locator('[id^="wfb-step-0-param-"]').count()
    if (params !== 0) throw new Error('the step has ' + params + ' fields; it should have none')
    // Wait for the SENTENCE itself (the server writes it a moment after the form opens); the step's own title would satisfy a looser wait before the sentence exists.
    await page.waitForFunction(() => /When a new person joins,[^.]*start onboarding for the new hire\./.test(document.querySelector('[role="dialog"]').innerText.replace(/\s+/g, ' ')), null, { timeout: 30000 })
    const sentence = ((await dlg().innerText()).replace(/\s+/g, ' ').match(/When a new person joins,[^.]*\./) || [''])[0].trim()   // the summary sentence (capital W and a comma), not the step's help text
    if (!/start onboarding for the new hire/i.test(sentence)) throw new Error('the sentence does not say it: ' + JSON.stringify(sentence))
    return { name, fields: params, sentence }
  })
  await L.shot(page, 'p13-template-drawer', 1440)

  await step('the only fact of a hire a person may write a condition on is the e-mail address: never the offer number or the department', async () => {
    await dlg().getByRole('button', { name: /Add a condition$/ }).first().click(); await L.sleep(1200)
    const selects = await dlg().locator('select').evaluateAll((els) => els.map((e) => [...e.options].map((o) => o.textContent.trim())))
    const facts = selects.find((opts) => opts.includes('Their e-mail address'))
    if (!facts) throw new Error('no fact list with the e-mail address on the form: ' + JSON.stringify(selects))
    const offered = facts.filter((o) => !/^Choose/i.test(o))
    if (offered.some((o) => /offer|department/i.test(o))) throw new Error('an internal fact is offered: ' + JSON.stringify(offered))
    return offered
  })
  await step('axe finds no serious or critical problem inside the drawer', async () => {
    await page.addScriptTag({ path: 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js' })
    const found = await page.evaluate(async () => {
      const r = await window.axe.run(document.querySelector('[role="dialog"]'), { resultTypes: ['violations'] })
      return r.violations.map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.length, first: (v.nodes[0].target || []).join(' ').slice(0, 80) }))
    })
    const bad = found.filter((v) => v.impact === 'serious' || v.impact === 'critical')
    if (bad.length) throw new Error(JSON.stringify(bad))
    return { otherFindings: found }
  })
  await discard()

  await step('a workflow aimed at ONE DEPARTMENT is not offered the step (it changes shared records); one for the whole organisation is', async () => {
    await openNew()
    await dlg().locator('button', { hasText: /from scratch/i }).first().click()
    await dlg().getByLabel(/^Name/).waitFor({ timeout: 15000 })
    await dlg().getByLabel(/^Name/).fill('Scope check ' + Date.now().toString().slice(-5))
    const scope = dlg().locator('select').first()
    const stepMenu = async () => { await dlg().getByRole('button', { name: /^Add a step/ }).click(); await L.sleep(900); const t = await page.locator('body').innerText(); await page.keyboard.press('Escape'); await L.sleep(500); return t }
    await scope.selectOption({ label: 'One department' }); await L.sleep(900)
    const department = await stepMenu()
    await scope.selectOption({ label: 'The whole organisation' }); await L.sleep(900)
    const organisation = await stepMenu()
    const result = { department: { offered: department.includes(STEP), others: department.includes('Tell someone') }, organisation: { offered: organisation.includes(STEP) } }
    if (result.department.offered || !result.department.others || !result.organisation.offered) throw new Error(JSON.stringify(result))
    return result
  })
  await discard()

  await step('Save and switch on makes the ready-made workflow and the list says it is On, in words', async () => {
    await openNew()
    await dlg().locator('button', { hasText: TEMPLATE }).first().click()
    await dlg().getByLabel(/^Name/).waitFor({ timeout: 20000 }); await L.sleep(1500)
    const NAME = 'Browser start onboarding ' + Date.now().toString().slice(-5)
    await dlg().getByLabel(/^Name/).fill(NAME)
    await dlg().getByRole('button', { name: /Save and switch on/ }).click()
    const closed = await dlg().waitFor({ state: 'detached', timeout: 30000 }).then(() => true).catch(() => false)
    if (!closed) throw new Error('the drawer stayed open: ' + (await dlg().innerText()).replace(/\s+/g, ' ').slice(-400))
    await page.waitForFunction((t) => [...document.querySelectorAll('[data-automation]')].some((r) => r.innerText.includes(t) && /On/.test(r.innerText)), NAME, { timeout: 30000 })
    const row = (await page.locator('[data-automation]', { hasText: NAME }).first().innerText()).replace(/\s+/g, ' ')
    if (!/start onboarding for the new hire/i.test(row)) throw new Error('the list does not say what it does: ' + row)
    return row.slice(0, 260)
  })
  await L.shot(page, 'p13-listed-on', 1440)

  // ── Run history: what the real runs of e2e_onboarding_step.py did ─────────────────────────────────────────────────────────────
  await L.open(page, '/platform-services/workflow?tab=history', '[role="tablist"]')
  await page.waitForFunction(() => !!document.querySelector('button[aria-label^="Open this run of E2E start onboarding"]'), null, { timeout: 60000 })
  await L.sleep(1000)
  await step('Run history tells, in the server\'s own sentences, what each hire did: started, nothing new, no offer, not in this organisation', async () => {
    const wanted = {
      started: /Onboarding was started for the new hire\./,
      nothingNew: /Onboarding had already been started for this hire, so nothing new was made\./,
      noOffer: /not hired through an accepted job offer/,
      notFound: /The job offer for this hire was not found in this organisation, so no onboarding was started\./,
    }
    const seen = {}
    const buttons = page.locator('button[aria-label^="Open this run of E2E start onboarding"]')
    const count = await buttons.count()
    for (let i = 0; i < Math.min(count, 8); i++) {
      await buttons.nth(i).click(); await dlg().waitFor({ timeout: 20000 }); await L.sleep(1000)
      const text = (await dlg().innerText()).replace(/\s+/g, ' ')
      for (const [key, re] of Object.entries(wanted)) if (re.test(text)) seen[key] = (text.match(re) || [''])[0]
      if (i === 0) await L.shot(page, 'p13-run-drawer', 1440)
      await page.keyboard.press('Escape'); await L.sleep(600)
    }
    const missing = Object.keys(wanted).filter((k) => !seen[k])
    if (missing.length) throw new Error('not seen in ' + count + ' runs: ' + missing.join(', '))
    return { runsOpened: Math.min(count, 8), sentences: seen }
  })

  // ── the narrow screen ───────────────────────────────────────────────────────────────────────────────────────────────────────────
  const phone = await L.signedIn(browser, 'a_admin', 390, 844)
  await L.open(phone.page, '/platform-services/workflow', '[role="tablist"]')
  await phone.page.waitForFunction(() => !!document.querySelector('[data-automation]'), null, { timeout: 90000 })
  await step('at 390 px the ready-made workflow opens, nothing scrolls sideways, and the ONLY controls under 40 px are the radio buttons inside their large label cards and the shared drawer\'s Close X (finding WS-081)', async () => {
    await phone.page.getByRole('button', { name: /New workflow/ }).first().click(); await phone.page.locator('[role="dialog"]').last().waitFor({ timeout: 20000 }); await L.sleep(900)
    await phone.page.locator('[role="dialog"]').last().locator('button', { hasText: TEMPLATE }).first().click()
    await phone.page.locator('[role="dialog"]').last().getByLabel(/^Name/).waitFor({ timeout: 20000 }); await L.sleep(1500)
    const m = await phone.page.evaluate(() => {
      const root = document.querySelector('[role="dialog"]'); const radios = []; const sharedClose = []; const unexplained = []
      for (const el of root.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea')) {
        const r = el.getBoundingClientRect(); if (r.width === 0 || r.height === 0) continue
        if (r.height >= 40 && r.width >= 40) continue
        const label = `${Math.round(r.width)}x${Math.round(r.height)} ${el.tagName.toLowerCase()} "${(el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 40)}"`
        const card = el.closest('label')
        if (el.tagName === 'INPUT' && el.type === 'radio' && card && card.getBoundingClientRect().height >= 40) radios.push(label + ' (its card is ' + Math.round(card.getBoundingClientRect().height) + ' px tall)')
        else if (el.tagName === 'BUTTON' && /^close$/i.test((el.textContent || '').trim()) && el.className.includes('absolute')) sharedClose.push(label)
        else unexplained.push(label)
      }
      return { radios, sharedClose, unexplained, overflow: root.scrollWidth > root.clientWidth + 1, page: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1 }
    })
    await L.shot(phone.page, 'p13-template-drawer', 390)
    if (m.overflow || m.page) throw new Error('sideways scroll: ' + JSON.stringify(m))
    if (m.unexplained.length) throw new Error('a small control nobody can explain: ' + JSON.stringify(m.unexplained))
    return m
  })

  console.log('RESULTS', results.filter((r) => r[0] === 'PASS').length, 'pass,', results.filter((r) => r[0] === 'FAIL').length, 'fail')
  console.log('PROBLEMS', JSON.stringify({ desktop: problems, phone: phone.problems }).slice(0, 900))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
