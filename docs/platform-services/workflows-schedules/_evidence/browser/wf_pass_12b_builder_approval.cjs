// Pass 12b (real Chromium, administrator A): the builder's "Ask someone to approve" step, drawn from the registry's field list, as a person would use it.
//   - the step is offered and named in plain words;
//   - "Who decides" offers ONLY words an approval accepts: for a workflow that starts when somebody presses Run (it is about nobody) a person and a role; for one that starts when a
//     person joins (it is about that person) also their manager and their department head; never "Me", "The person it is about" or a department;
//   - Details, "Remind them after (hours)" and "A reason is needed to reject" are drawn as the right kind of control;
//   - the sentence under "What should happen?" says it in words; Save and switch on makes it; the list says "On"; the server stored the step with the words chosen.
// (First attempt, kept in the evidence folder as _run1: my expectation of four words was wrong for a workflow that is about nobody, and the form refused to save with no start chosen.)
const L = require('./wf_browser_lib.cjs')
const results = []
const TAG = Date.now().toString().slice(-5)
async function step(name, fn) {
  try { const out = await fn(); results.push(['PASS', name]); console.log('PASS', name, out === undefined ? '' : '| ' + (typeof out === 'string' ? out : JSON.stringify(out)).slice(0, 700)) }
  catch (e) { results.push(['FAIL', name]); console.log('FAIL', name, '|', e.message.split('\n')[0].slice(0, 500)) }
}
;(async () => {
  const browser = await L.launch()
  const { page, problems } = await L.signedIn(browser, 'a_admin', 1440)
  const dlg = () => page.locator('[role="dialog"]').last()
  const whoSelect = () => dlg().locator('select').filter({ has: page.locator('option', { hasText: /Choose who/ }) }).last()
  const whoOptions = async () => (await whoSelect().locator('option').allTextContents()).map((o) => o.trim()).filter((o) => o && !/^Choose who/.test(o))
  await L.open(page, '/platform-services/workflow', '[role="tablist"]')
  await page.waitForFunction(() => !!document.querySelector('[data-automation]') || /No workflows|Nothing/.test(document.body.innerText), null, { timeout: 90000 })
  await page.getByRole('button', { name: /New workflow/ }).first().click(); await page.waitForSelector('[role="dialog"]'); await L.sleep(1500)
  await dlg().locator('button', { hasText: /from scratch/i }).first().click()
  await dlg().getByLabel(/^Name/).waitFor({ timeout: 15000 })
  const NAME = 'Browser approval builder ' + TAG
  await dlg().getByLabel(/^Name/).fill(NAME)
  await dlg().locator('select').first().selectOption({ label: 'The whole organisation' }); await L.sleep(500)
  await dlg().locator('input[type=radio]').nth(0).check({ force: true }); await L.sleep(800)   // "I press Run": about nobody

  await step('"Add a step" offers "Ask someone to approve" among the steps, with its one-line help', async () => {
    await dlg().getByRole('button', { name: /^Add a step/ }).click(); await L.sleep(900)
    const text = await page.locator('body').innerText()
    if (!text.includes('Ask someone to approve')) throw new Error('not offered')
    return (text.match(/Ask someone to approve[^\n]*\n?[^\n]*/) || [''])[0].replace(/\s+/g, ' ').slice(0, 200)
  })
  await L.shot(page, 'p12-add-step-menu', 1440)
  await step('choosing it draws its fields in plain words', async () => {
    await page.getByText('Ask someone to approve', { exact: false }).last().click(); await L.sleep(1500)
    const labels = await page.evaluate(() => [...document.querySelectorAll('[role="dialog"] label, [role="dialog"] legend')].map((l) => l.textContent.replace(/\s+/g, ' ').trim()))
    const missing = ['Who decides', 'What they are asked', 'Details', 'Remind them after (hours)', 'A reason is needed to reject'].filter((w) => !labels.some((l) => l.startsWith(w)))
    if (missing.length) throw new Error('missing: ' + missing.join(', '))
    return 'all five fields are there'
  })
  await L.shot(page, 'p12-approval-fields', 1440)
  await step('for a workflow about nobody, "Who decides" offers a person and a role, and never Me, the person it is about, or a department', async () => {
    const options = await whoOptions()
    if (JSON.stringify(options) !== JSON.stringify(['A specific person', 'Everyone with a role'])) throw new Error('offered: ' + JSON.stringify(options))
    return options
  })
  await step('the controls are what they are: a multi-line box, a one-line box, a number box, and an on/off switch', async () => {
    const kinds = await page.evaluate(() => {
      const control = (text) => {
        const l = [...document.querySelectorAll('[role="dialog"] label')].find((x) => x.textContent.trim().startsWith(text)); if (!l) return null
        const el = (l.getAttribute('for') && document.getElementById(l.getAttribute('for'))) || l.querySelector('input, textarea, select')
        return el ? el.tagName.toLowerCase() + (el.type ? ':' + el.type : '') + (el.getAttribute('role') ? ':' + el.getAttribute('role') : '') : 'none'
      }
      return { details: control('Details'), title: control('What they are asked'), hours: control('Remind them after'), reason: control('A reason is needed') }
    })
    if (!/^textarea/.test(kinds.details) || kinds.title !== 'input:text' || kinds.hours !== 'input:number' || kinds.reason !== 'input:checkbox:switch') throw new Error(JSON.stringify(kinds))
    return kinds
  })
  await step('a role can be chosen, and the sentence under "What should happen?" says it in words', async () => {
    await whoSelect().selectOption({ label: 'Everyone with a role' }); await L.sleep(700)
    await dlg().locator('select').filter({ has: page.locator('option', { hasText: /Choose a role/ }) }).last().selectOption({ label: 'HR manager' })
    await page.waitForFunction(() => /ask an HR manager to approve/i.test(document.querySelector('[role="dialog"]').innerText), null, { timeout: 30000 })
    return ((await dlg().innerText()).replace(/\s+/g, ' ').match(/[^.]*ask an HR manager to approve[^.]*\./i) || [''])[0].trim().slice(0, 200)
  })
  await step('for a workflow about a person who joins, "Who decides" ALSO offers their manager and their department head, and still nothing else', async () => {
    await dlg().locator('input[type=radio]').nth(1).check({ force: true }); await L.sleep(1200)    // "Something happens"
    await dlg().locator('#wfb-event').click(); await L.sleep(1000)
    const offered = (await page.locator('[role="option"]').allInnerTexts()).map((o) => o.replace(/\s+/g, ' ').trim())
    const joins = offered.find((o) => /joins/i.test(o))
    if (!joins) throw new Error('no "joins" event offered; offered: ' + JSON.stringify(offered.slice(0, 20)))
    await page.locator('[role="option"]', { hasText: /joins/i }).first().click(); await L.sleep(1200)
    const options = await whoOptions()
    const expected = ['Their manager', 'Their department head', 'A specific person', 'Everyone with a role']
    if (JSON.stringify(options) !== JSON.stringify(expected)) throw new Error('offered: ' + JSON.stringify(options))
    return { event: joins.trim(), options }
  })
  await step('filling it (their manager, a title, details, a reminder, a reason needed): the sentence says it in words', async () => {
    await whoSelect().selectOption({ label: 'Their manager' }); await L.sleep(500)
    await dlg().getByLabel(/^What they are asked/).fill('Approve the new joiner')
    await dlg().getByLabel(/^Details/).fill('Please look at the plan for {{subject_name}}.')
    await dlg().getByLabel(/^Remind them after/).fill('24')
    await dlg().getByLabel(/^A reason is needed/).check({ force: true })
    // the sentence is the server's (a short moment after the change); it must stop saying "HR manager" (the role chosen earlier) and name the person's manager
    await page.waitForFunction(() => { const t = document.querySelector('[role="dialog"]').innerText; return /ask [^.]*manager to approve/i.test(t) && !/HR manager to approve/i.test(t) }, null, { timeout: 30000 })
    return ((await dlg().innerText()).replace(/\s+/g, ' ').match(/[^.]*manager to approve[^.]*\./i) || [''])[0].trim().slice(0, 220)
  })
  await L.shot(page, 'p12-approval-filled', 1440)
  await step('Save and switch on makes it, and the list shows it on', async () => {
    await dlg().getByRole('button', { name: /Save and switch on/ }).click()
    const closed = await dlg().waitFor({ state: 'detached', timeout: 30000 }).then(() => true).catch(() => false)
    if (!closed) throw new Error('the drawer stayed open: ' + (await dlg().innerText()).replace(/\s+/g, ' ').slice(-400))
    await page.waitForFunction((t) => [...document.querySelectorAll('[data-automation]')].some((r) => r.innerText.includes(t) && /On/.test(r.innerText)), NAME, { timeout: 30000 })
    return 'listed and on'
  })
  await L.shot(page, 'p12-approval-listed', 1440)
  await step('the server stored an approval step with exactly the words chosen', async () => {
    const headers = { Accept: 'application/json', Authorization: 'Bearer ' + L.session().a_admin.token }
    const list = await (await fetch('http://127.0.0.1:8010/api/platform/automations?q=' + encodeURIComponent(NAME), { headers })).json()
    const row = ((list.data || {}).rows || []).find((r) => r.name === NAME)
    if (!row) throw new Error('not in the list: ' + JSON.stringify(list).slice(0, 300))
    const one = await (await fetch('http://127.0.0.1:8010/api/platform/automations/' + row.id, { headers })).json()
    const approval = ((((one.data || {}).definition || {}).steps) || []).find((s) => s.type === 'approval')
    if (!approval) throw new Error('no approval step stored: ' + JSON.stringify((one.data || {}).definition).slice(0, 300))
    const p = approval.params
    if (p.to !== 'subject_manager' || p.title !== 'Approve the new joiner' || String(p.remind_after_hours) !== '24' || !(p.require_comment === true || p.require_comment === 1 || p.require_comment === '1') || !String(p.body).includes('{{subject_name}}')) throw new Error(JSON.stringify(p))
    return p
  })
  console.log('RESULTS', results.filter((r) => r[0] === 'PASS').length, 'pass,', results.filter((r) => r[0] === 'FAIL').length, 'fail')
  console.log('PROBLEMS', JSON.stringify(problems).slice(0, 700))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
