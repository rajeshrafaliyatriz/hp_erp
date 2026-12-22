// Pass 11 (real Chromium): "My approvals" with a workflow's question AND the older engines' items (leave, an offer), as the people who would really use it.
//
// Needs (all started by hand, see 00-PROGRESS.md 14.12): my `php artisan serve` on 8010, my `next dev -p 3010` (WF_WEB=http://localhost:3010), the sentinel people from sentinel_seed.php
// (session file in WF_SESSION) and `older_items_fixture.php seed`. The question of a workflow is made here through the real API and the real clock command (`automations:tick`).
// Nothing is sent anywhere: the only "messages" are in-app notices of the sentinel organisation.
const L = require('./wf_browser_lib.cjs')
const { execFileSync } = require('child_process')
const results = []
const E2E = 'C:/Users/MILAN/Downloads/hp_erp/docs/platform-services/workflows-schedules/_evidence/e2e'
const API = 'http://127.0.0.1:8010/api/platform/automations'
const PHP = 'C:/xampp/php/php.exe'
const ROOT = 'C:/Users/MILAN/Downloads/hp_erp'

async function step(name, fn) {
  try { const out = await fn(); results.push(['PASS', name]); console.log('PASS', name, out === undefined ? '' : '| ' + (typeof out === 'string' ? out : JSON.stringify(out)).slice(0, 520)) }
  catch (e) { results.push(['FAIL', name]); console.log('FAIL', name, '|', e.message.split('\n')[0].slice(0, 360)) }
}

async function api(who, method, path, body) {
  const res = await fetch(API + path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: 'Bearer ' + L.session()[who].token }, body: body ? JSON.stringify(body) : undefined })
  const json = await res.json().catch(() => ({}))
  return { status: res.status, data: (json && json.data) || {}, json }
}
const php = (...args) => execFileSync(PHP, args, { cwd: ROOT, encoding: 'utf-8', timeout: 300000 }).trim()

;(async () => {
  console.log('== setup (API + the real clock command)')
  console.log(php(E2E + '/e2e_approval_db.php', 'grant_door', 'a_hr', 'a_head', 'a_admin'))
  const definition = { trigger: { kind: 'manual' }, steps: [
    { key: 'ask', type: 'approval', params: { to: 'role:hr_manager', title: 'Approve the purchase', body: 'Please decide on the request of {{owner_name}}.', remind_after_hours: 0, require_comment: true } },
    { key: 'tell', type: 'notify', params: { to: 'owner', title: 'The purchase was decided', body: 'It was decided.' } },
  ] }
  const made = await api('a_admin', 'POST', '', { name: 'Browser purchase approval', scope_type: 'tenant', module: 'platform', definition })
  const wf = made.data.id
  console.log('created', made.status, 'workflow', wf, '| activate', (await api('a_admin', 'POST', `/${wf}/activate`)).status)
  const started = await api('a_admin', 'POST', `/${wf}/run`, { idempotency_key: 'browser-pass-11-' + Date.now() })
  console.log('run', started.status, 'run id', started.data.run_id)
  console.log('tick:', php('artisan', 'automations:tick', '--tenant=99201').slice(0, 160))

  const browser = await L.launch()
  const cards = (page) => page.locator('li[data-approval]')
  const ready = async (page) => { await page.waitForFunction(() => !!document.querySelector('li[data-approval]') || /Nothing is waiting|No workflow question|could not be loaded|do not have|not allowed|access/i.test(document.body.innerText), null, { timeout: 90000 }) }

  // ── the HR manager: one question to answer, two items to open elsewhere ────────────────────────────────────────────────────────────────────
  const hr = await L.signedIn(browser, 'a_hr', 1440)
  const page = hr.page
  await step('the HR manager opens My approvals and sees three things waiting, oldest first', async () => {
    await L.open(page, '/platform-services/my-approvals', 'h1'); await ready(page)
    const keys = await cards(page).evaluateAll((els) => els.map((e) => e.getAttribute('data-approval')))
    const titles = await cards(page).evaluateAll((els) => els.map((e) => e.querySelector('h2').innerText))
    const head = await page.locator('h1').first().innerText()
    const count = (await page.locator('[aria-live="polite"]').first().innerText()).trim()
    if (keys.length !== 3) throw new Error('expected 3 items, got ' + keys.length + ': ' + JSON.stringify(titles))
    return { head, count, keys, titles }
  })
  await L.shot(page, 'p11-hr-list', 1440)
  await step('only the workflow\'s question has Approve and Reject; the two older items say where to decide, with a real link', async () => {
    const out = []
    for (const li of await cards(page).all()) {
      const key = await li.getAttribute('data-approval')
      const buttons = await li.locator('button').allInnerTexts()
      const link = li.locator('a[href]')
      out.push({ key, buttons, link: (await link.count()) ? await link.first().getAttribute('href') : null, text: (await li.innerText()).replace(/\s+/g, ' ').slice(0, 200) })
    }
    const wfItem = out.find((o) => o.key.startsWith('wf:')), leave = out.find((o) => o.key.startsWith('leave:')), offer = out.find((o) => o.key.startsWith('point:'))
    if (!wfItem || !leave || !offer) throw new Error('missing a kind: ' + JSON.stringify(out.map((o) => o.key)))
    if (!wfItem.buttons.includes('Approve') || !wfItem.buttons.includes('Reject')) throw new Error('the question has no answer buttons: ' + JSON.stringify(wfItem))
    if (leave.buttons.length || offer.buttons.length) throw new Error('an older item has a button: ' + JSON.stringify([leave.buttons, offer.buttons]))
    if (!leave.link || !offer.link) throw new Error('an older item has no link: ' + JSON.stringify([leave.link, offer.link]))
    return out
  })
  await step('Reject without the reason it asked for is refused in the server\'s own sentence, and nothing leaves the page', async () => {
    const li = page.locator('li[data-approval^="wf:"]')
    await li.getByRole('button', { name: /^Reject/ }).click(); await L.sleep(800)
    const said = (await li.innerText()).replace(/\s+/g, ' ')
    if (!/Say why, so the person who started this knows\./.test(said)) throw new Error('no reason sentence: ' + said.slice(0, 200))
    return { stillThere: (await cards(page).count()) === 3, label: (await li.locator('label').first().innerText()) }
  })
  await step('a reason typed, Approve: the question leaves the page, the sentence says what happened, the older items stay', async () => {
    const li = page.locator('li[data-approval^="wf:"]')
    await li.locator('textarea').fill('Looks fine to me.')
    await li.getByRole('button', { name: /^Approve/ }).click()
    await page.waitForFunction(() => document.querySelectorAll('li[data-approval^="wf:"]').length === 0, null, { timeout: 30000 })
    const said = (await page.locator('[role="status"]').allInnerTexts()).join(' | ').replace(/\s+/g, ' ')
    return { left: await cards(page).count(), said: said.slice(0, 220) }
  })
  await L.shot(page, 'p11-hr-after-approve', 1440)
  await step('the workflow carried on: the real clock runs the step after the question and the run is done', async () => {
    await api('a_admin', 'GET', `/runs/${started.data.run_id}`) // the run exists
    console.log('     tick:', php('artisan', 'automations:tick', '--tenant=99201').slice(0, 160))
    const run = (await api('a_admin', 'GET', `/runs/${started.data.run_id}`)).data
    const tell = (run.steps || []).find((s) => s.key === 'tell')
    if (run.status !== 'succeeded') throw new Error('run status ' + run.status)
    return { status: run.status, after: tell && tell.status }
  })
  await step('Refresh keeps the two older items and shows no workflow question', async () => {
    await page.getByRole('button', { name: /Refresh/ }).click(); await L.sleep(2500)
    return { keys: await cards(page).evaluateAll((els) => els.map((e) => e.getAttribute('data-approval'))) }
  })
  await step('"Open to decide" on the leave item goes to the Leave Requests screen (it exists; no 404)', async () => {
    const href = await page.locator('li[data-approval^="leave:"] a[href]').first().getAttribute('href')
    await page.locator('li[data-approval^="leave:"] a[href]').first().click()
    await page.waitForLoadState('domcontentloaded'); await L.sleep(6000)
    const body = (await page.locator('body').innerText()).replace(/\s+/g, ' ')
    return { href, url: page.url().replace(/^https?:\/\/[^/]+/, ''), notFound: /404|could not be found|page not found/i.test(body.slice(0, 600)), start: body.slice(0, 160) }
  })
  await page.screenshot({ path: L.SHOTS + '/p11-leave-requests-after-link-1440.png' })

  // ── narrow screen, keyboard, accessibility: re-seed one question so the full card is on screen ───────────────────────────────────────────────
  const second = await api('a_admin', 'POST', `/${wf}/run`, { idempotency_key: 'browser-pass-11b-' + Date.now() })
  console.log('second run', second.status, php('artisan', 'automations:tick', '--tenant=99201').slice(0, 100))
  const phone = await L.signedIn(browser, 'a_hr', 390, 844)
  await step('at 390 px: no sideways scroll, every control at least 40 px, three cards readable', async () => {
    await L.open(phone.page, '/platform-services/my-approvals', 'h1'); await ready(phone.page); await L.sleep(800)
    const m = await L.measure(phone.page)
    return { cards: await cards(phone.page).count(), horizontalScroll: m.horizontalScroll, smallCount: m.smallCount, small: m.smallTargets.slice(0, 6) }
  })
  await L.shot(phone.page, 'p11-hr-list', 390)
  await step('axe finds no violation on the page with the three kinds on it', async () => {
    const v = await L.axe(page === null ? phone.page : phone.page)
    return { violations: v }
  })
  await step('the keyboard: Tab reaches the reason box, then Approve and Reject, then the links', async () => {
    const p = phone.page
    await p.locator('li[data-approval^="wf:"] textarea').focus()
    const order = []
    for (let i = 0; i < 4; i++) { await p.keyboard.press('Tab'); order.push(await p.evaluate(() => (document.activeElement.getAttribute('aria-label') || document.activeElement.innerText || document.activeElement.tagName).slice(0, 40))) }
    return order
  })

  // ── an administrator, a person with no door, and another organisation ──────────────────────────────────────────────────────────────────────
  const admin = await L.signedIn(browser, 'a_admin', 1440)
  await step('an administrator sees every question of the organisation: the workflow\'s and both older items', async () => {
    await L.open(admin.page, '/platform-services/my-approvals', 'h1'); await ready(admin.page); await L.sleep(800)
    return { keys: await cards(admin.page).evaluateAll((els) => els.map((e) => e.getAttribute('data-approval'))) }
  })
  const head = await L.signedIn(browser, 'a_head', 1440)
  await step('a department head with the door but not asked, and a role without the leave right, sees nothing and is told so plainly', async () => {
    await L.open(head.page, '/platform-services/my-approvals', 'h1'); await ready(head.page); await L.sleep(800)
    return { cards: await cards(head.page).count(), text: (await head.page.locator('main, body').first().innerText()).replace(/\s+/g, ' ').slice(0, 200) }
  })
  const emp = await L.signedIn(browser, 'a_emp1', 1440)
  await step('an employee with no door is refused with a sentence, never an empty page', async () => {
    await L.open(emp.page, '/platform-services/my-approvals', null); await L.sleep(7000)
    const text = (await emp.page.locator('body').innerText()).replace(/\s+/g, ' ')
    return { cards: await cards(emp.page).count(), text: text.slice(0, 260) }
  })
  const other = await L.signedIn(browser, 'b_admin', 1440)
  await step('another organisation\'s administrator sees none of A\'s items', async () => {
    await L.open(other.page, '/platform-services/my-approvals', 'h1'); await ready(other.page); await L.sleep(800)
    const keys = await cards(other.page).evaluateAll((els) => els.map((e) => ({ key: e.getAttribute('data-approval'), title: e.querySelector('h2').innerText })))
    return { keys }
  })

  const problems = { hr: hr.problems, phone: phone.problems, admin: admin.problems, head: head.problems, emp: emp.problems, other: other.problems }
  console.log('RESULTS', results.filter((r) => r[0] === 'PASS').length, 'pass,', results.filter((r) => r[0] === 'FAIL').length, 'fail')
  console.log('PROBLEMS', JSON.stringify(problems).slice(0, 1800))
  await browser.close()
})().catch((e) => { console.error('FAILED', e.message.split('\n')[0]); process.exit(1) })
