// Card 3: baseline screenshots and strict state checks for My approvals.
// The older_unavailable state uses a browser-only response override so the real
// endpoint and seeded workflow item remain present while the partial-read state
// can be inspected without breaking a database table.
const L = require('./wf_browser_lib.cjs')
const { execFileSync } = require('child_process')

const ROOT = 'C:/Users/MILAN/Downloads/hp_erp'
const E2E = ROOT + '/Docs/platform-services/workflows-schedules/_evidence/e2e'
const PHP = 'C:/xampp/php/php.exe'
const API = 'http://127.0.0.1:8010/api/platform/automations'
const SECTION = 'section[aria-label="My approvals"]'
const PREFIX = process.env.WF_SHOT_PREFIX || 'before'
const results = []

const php = (...args) => execFileSync(PHP, args, { cwd: ROOT, encoding: 'utf-8', timeout: 300000 }).trim()
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))
const normal = (text) => text.replace(/\s+/g, ' ').trim()
const cardShot = (page, state, width) => L.shot(page, `unslop-my-approvals-${PREFIX}-${state}`, width)

async function api(who, method, path, body) {
  const res = await fetch(API + path, {
    method,
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: 'Bearer ' + L.session()[who].token },
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  const json = await res.json().catch(() => ({}))
  return { status: res.status, data: json.data || {}, json }
}

async function check(name, fn) {
  try {
    const value = await fn()
    results.push(['PASS', name])
    console.log('PASS', name, value === undefined ? '' : '| ' + JSON.stringify(value).slice(0, 700))
    return value
  } catch (error) {
    results.push(['FAIL', name])
    console.log('FAIL', name, '|', String(error.message || error).split('\n')[0].slice(0, 500))
    throw error
  }
}

async function settle(page) {
  await page.waitForFunction((selector) => {
    const section = document.querySelector(selector)
    return Boolean(section) && section.getAttribute('aria-busy') !== 'true' && !/Loading/.test(section.innerText)
  }, SECTION, { timeout: 90000 })
  await sleep(500)
}

async function sectionText(page) {
  return normal(await page.locator(SECTION).innerText())
}

async function assertAxeClean(page, label) {
  await page.addScriptTag({ path: 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js' })
  const violations = await page.evaluate(async (selector) => {
    const result = await window.axe.run(document.querySelector(selector), { resultTypes: ['violations'] })
    return result.violations.map((v) => ({ id: v.id, impact: v.impact, targets: v.nodes.slice(0, 3).map((n) => n.target) }))
  }, SECTION)
  if (violations.length) throw new Error(label + ' axe violations: ' + JSON.stringify(violations))
  return { violations: 0 }
}

async function assertMobile(page, label) {
  const data = await page.evaluate((selector) => {
    const root = document.querySelector(selector)
    const small = []
    for (const el of root.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea')) {
      const box = el.getBoundingClientRect()
      if (box.width === 0 || box.height === 0) continue
      if (box.width < 40 || box.height < 40) small.push(`${Math.round(box.width)}x${Math.round(box.height)} ${el.tagName.toLowerCase()}`)
    }
    return { controls: root.querySelectorAll('button, a[href], textarea').length, small, overflow: root.scrollWidth > root.clientWidth + 1 }
  }, SECTION)
  if (data.small.length || data.overflow) throw new Error(label + ' mobile layout: ' + JSON.stringify(data))
  return data
}

;(async () => {
  console.log('== setup')
  if (process.env.WF_SKIP_SETUP !== '1') console.log(php(E2E + '/e2e_approval_db.php', 'grant_door', 'a_hr', 'a_admin', 'b_admin'))
  const definition = {
    trigger: { kind: 'manual' },
    steps: [
      { key: 'ask', type: 'approval', params: { to: 'role:hr_manager', title: 'Approve the purchase', body: 'Please decide on the request of {{owner_name}}.', remind_after_hours: 0, require_comment: true } },
      { key: 'tell', type: 'notify', params: { to: 'owner', title: 'The purchase was decided', body: 'It was decided.' } },
    ],
  }
  const existing = await api('a_admin', 'GET', '')
  const existingRow = (existing.data.rows || []).find((row) => row.name === 'Card 3 My approvals baseline')
  let workflowId = existingRow && existingRow.id
  let started = { data: { run_id: existingRow && existingRow.last_run && existingRow.last_run.id } }
  if (!workflowId) {
    const made = await api('a_admin', 'POST', '', { name: 'Card 3 My approvals baseline', scope_type: 'tenant', module: 'platform', definition })
    if (made.status !== 201 && made.status !== 200) throw new Error('workflow create status ' + made.status + ': ' + JSON.stringify(made.json))
    workflowId = made.data.id
    const activated = await api('a_admin', 'POST', `/${workflowId}/activate`)
    if (activated.status !== 200) throw new Error('activate status ' + activated.status + ': ' + JSON.stringify(activated.json))
    started = await api('a_admin', 'POST', `/${workflowId}/run`, { idempotency_key: 'card3-baseline-' + Date.now() })
    if (started.status !== 201 && started.status !== 200 && started.status !== 202) throw new Error('run status ' + started.status + ': ' + JSON.stringify(started.json))
  }
  console.log('using workflow', workflowId, 'run', started.data.run_id)
  if (process.env.WF_SKIP_SETUP !== '1') console.log('tick:', php('artisan', 'automations:tick', '--tenant=99201').slice(0, 220))

  const browser = await L.launch()
  const hr1440 = await L.signedIn(browser, 'a_hr', 1440, 900)
  await L.open(hr1440.page, '/platform-services/my-approvals', SECTION)
  await settle(hr1440.page)
  await check('1440 list has workflow question and older read-only items', async () => {
    const keys = await hr1440.page.locator('li[data-approval]').evaluateAll((els) => els.map((el) => el.getAttribute('data-approval')))
    if (keys.length !== 3 || !keys.some((key) => key.startsWith('wf:')) || !keys.some((key) => key.startsWith('leave:')) || !keys.some((key) => key.startsWith('point:'))) throw new Error(JSON.stringify(keys))
    await assertAxeClean(hr1440.page, '1440 list')
    const file = await cardShot(hr1440.page, 'list', 1440)
    return { keys, file }
  })

  const hr390 = await L.signedIn(browser, 'a_hr', 390, 844)
  await L.open(hr390.page, '/platform-services/my-approvals', SECTION)
  await settle(hr390.page)
  await check('390 list is readable without overflow', async () => {
    const mobile = await assertMobile(hr390.page, '390 list')
    await assertAxeClean(hr390.page, '390 list')
    const file = await cardShot(hr390.page, 'list', 390)
    return { mobile, file }
  })

  const empty1440 = await L.signedIn(browser, 'b_admin', 1440, 900)
  await L.open(empty1440.page, '/platform-services/my-approvals', SECTION)
  await settle(empty1440.page)
  await check('1440 empty state is explicit', async () => {
    const text = await sectionText(empty1440.page)
    if (!text.includes('Nothing is waiting for you.') || await empty1440.page.locator('li[data-approval]').count() !== 0) throw new Error(text)
    await assertAxeClean(empty1440.page, '1440 empty')
    const file = await cardShot(empty1440.page, 'empty', 1440)
    return { text: text.slice(0, 220), file }
  })

  const empty390 = await L.signedIn(browser, 'b_admin', 390, 844)
  await L.open(empty390.page, '/platform-services/my-approvals', SECTION)
  await settle(empty390.page)
  await check('390 empty state does not overflow', async () => {
    const mobile = await assertMobile(empty390.page, '390 empty')
    await assertAxeClean(empty390.page, '390 empty')
    const file = await cardShot(empty390.page, 'empty', 390)
    return { mobile, file }
  })

  async function unavailablePage(width) {
    const signed = await L.signedIn(browser, 'a_hr', width, width === 390 ? 844 : 900)
    await signed.page.route('**/api/platform/automations/inbox', async (route) => {
      const response = await route.fetch({ url: route.request().url().replace('127.0.0.1:8000', '127.0.0.1:8010') })
      const payload = await response.json()
      payload.data.older_unavailable = true
      await route.fulfill({ response, contentType: 'application/json', body: JSON.stringify(payload) })
    })
    await L.open(signed.page, '/platform-services/my-approvals', SECTION)
    await settle(signed.page)
    return signed
  }

  const unavailable1440 = await unavailablePage(1440)
  await check('1440 older unavailable state is visible', async () => {
    const text = await sectionText(unavailable1440.page)
    if (!text.includes('Older requests (leave, offers and similar) could not be listed just now')) throw new Error(text)
    await assertAxeClean(unavailable1440.page, '1440 older unavailable')
    const file = await cardShot(unavailable1440.page, 'older-unavailable', 1440)
    return { text: text.slice(0, 300), file }
  })

  const unavailable390 = await unavailablePage(390)
  await check('390 older unavailable state does not overflow', async () => {
    const mobile = await assertMobile(unavailable390.page, '390 older unavailable')
    await assertAxeClean(unavailable390.page, '390 older unavailable')
    const file = await cardShot(unavailable390.page, 'older-unavailable', 390)
    return { mobile, file }
  })

  const decision1440 = await L.signedIn(browser, 'a_hr', 1440, 900)
  await L.open(decision1440.page, '/platform-services/my-approvals', SECTION)
  await settle(decision1440.page)
  await check('1440 decision reason is visible before submit', async () => {
    const card = decision1440.page.locator('li[data-approval^="wf:"]').first()
    if (await card.count() !== 1) throw new Error('workflow question missing')
    await card.locator('textarea').fill('The budget is closed for this quarter.')
    const value = await card.locator('textarea').inputValue()
    if (value !== 'The budget is closed for this quarter.') throw new Error('textarea value was ' + JSON.stringify(value))
    await assertAxeClean(decision1440.page, '1440 decision reason')
    const file = await cardShot(decision1440.page, 'decision-reason', 1440)
    return { file }
  })

  const decision390 = await L.signedIn(browser, 'a_hr', 390, 844)
  await L.open(decision390.page, '/platform-services/my-approvals', SECTION)
  await settle(decision390.page)
  await check('390 decision reason is visible without overflow', async () => {
    const card = decision390.page.locator('li[data-approval^="wf:"]').first()
    await card.locator('textarea').fill('The budget is closed for this quarter.')
    if (await card.locator('textarea').inputValue() !== 'The budget is closed for this quarter.') throw new Error('textarea value did not stick')
    const mobile = await assertMobile(decision390.page, '390 decision reason')
    await assertAxeClean(decision390.page, '390 decision reason')
    const file = await cardShot(decision390.page, 'decision-reason', 390)
    return { mobile, file }
  })

  const problemSets = { hr1440: hr1440.problems, hr390: hr390.problems, empty1440: empty1440.problems, empty390: empty390.problems, unavailable1440: unavailable1440.problems, unavailable390: unavailable390.problems, decision1440: decision1440.problems, decision390: decision390.problems }
  const problems = Object.fromEntries(Object.entries(problemSets).map(([key, value]) => [key, value]))
  if (Object.values(problems).some((value) => value.console.length || value.page.length || value.requests.length)) throw new Error('browser problems: ' + JSON.stringify(problems))
  console.log('RESULTS', results.filter((row) => row[0] === 'PASS').length, 'pass,', results.filter((row) => row[0] === 'FAIL').length, 'fail')
  console.log('PROBLEMS', JSON.stringify(problems))
  await browser.close()
})().catch((error) => { console.error('FAILED', String(error.message || error).split('\n')[0]); process.exit(1) })
