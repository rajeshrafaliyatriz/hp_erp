// Card 4: strict real-Chromium baseline for the workflow builder's approval and Talent steps.
// This script only creates unsaved drafts in the drawer; the browser never saves a workflow.
const L = require('./wf_browser_lib.cjs')

const ROOT = 'C:/Users/MILAN/Downloads/g2gv0'
const PREFIX = process.env.WF_SHOT_PREFIX || 'before'
const EXPECTED_CARD_META = process.env.WF_EXPECTED_CARD_META || ''
const results = []

const normal = (value) => value.replace(/\s+/g, ' ').trim()
const dlg = (page) => page.locator('[role="dialog"]').last()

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

async function openBuilder(page) {
  await L.open(page, '/platform-services/workflow', '[role="tablist"]')
  await page.waitForFunction(() => !!document.querySelector('[data-automation]') || /No workflows|Nothing/.test(document.body.innerText), null, { timeout: 90000 })
  await page.getByRole('button', { name: /New workflow/ }).first().click()
  await dlg(page).waitFor({ timeout: 20000 })
  await page.waitForFunction(() => /ready-made|scratch/i.test(document.querySelector('[role="dialog"]').innerText), null, { timeout: 30000 })
  await L.sleep(700)
}

async function openScratch(page, name) {
  await dlg(page).locator('button', { hasText: /from scratch/i }).first().click()
  await dlg(page).getByLabel(/^Name/).waitFor({ timeout: 20000 })
  await dlg(page).getByLabel(/^Name/).fill(name)
  await dlg(page).locator('select').first().selectOption({ label: 'The whole organisation' })
  await L.sleep(400)
  await dlg(page).locator('input[type=radio]').nth(0).check({ force: true })
  await L.sleep(700)
  await dlg(page).getByRole('button', { name: /^Add a step/ }).click()
  await L.sleep(700)
  await page.getByText('Ask someone to approve', { exact: false }).last().click()
  await L.sleep(900)
}

async function axeDrawer(page, label) {
  await page.addScriptTag({ path: ROOT + '/node_modules/axe-core/axe.min.js' })
  const violations = await page.evaluate(async () => {
    const root = document.querySelector('[role="dialog"]')
    const report = await window.axe.run(root, { resultTypes: ['violations'] })
    return report.violations.map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.length, first: (v.nodes[0]?.target || []).join(' ') }))
  })
  if (violations.length) throw new Error(label + ' axe: ' + JSON.stringify(violations))
  return { violations: 0 }
}

async function drawerMetrics(page, label, width) {
  const data = await page.evaluate(() => {
    const root = document.querySelector('[role="dialog"]')
    if (!root) throw new Error('drawer missing')
    const small = []
    const radios = []
    const switches = []
    const sharedClose = []
    const minimum = window.innerWidth <= 390 ? 40 : 24
    for (const el of root.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea')) {
      const box = el.getBoundingClientRect()
      if (box.width === 0 || box.height === 0) continue
      if (box.width >= minimum && box.height >= minimum) continue
      const summary = `${Math.round(box.width)}x${Math.round(box.height)} ${el.tagName.toLowerCase()} "${(el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 50)}"`
      const card = el.closest('label')
      if (el.tagName === 'INPUT' && el.type === 'radio' && card && card.getBoundingClientRect().height >= 40) radios.push(summary)
      else if (el.getAttribute('role') === 'switch' && card && card.getBoundingClientRect().height >= 40) switches.push(summary)
      else if (el.tagName === 'BUTTON' && /^close$/i.test((el.textContent || '').trim()) && el.className.includes('absolute')) sharedClose.push(summary)
      else small.push(summary)
    }
    return {
      small,
      allowedRadioCount: radios.length,
      allowedSwitchCount: switches.length,
      sharedCloseCount: sharedClose.length,
      drawerOverflow: root.scrollWidth > root.clientWidth + 1,
      pageOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    }
  })
  if (data.small.length || data.drawerOverflow || data.pageOverflow) throw new Error(label + ' metrics: ' + JSON.stringify(data))
  return data
}

async function approval(page, width) {
  await openBuilder(page)
  await openScratch(page, `Card 4 approval baseline ${width}`)
  const chooser = dlg(page).locator('select').filter({ has: page.locator('option', { hasText: /Choose who/ }) }).last()
  const labels = await dlg(page).locator('label').allTextContents()
  const missing = ['Who decides', 'What they are asked', 'Details', 'Remind them after (hours)', 'A reason is needed to reject'].filter((expected) => !labels.some((label) => label.trim().startsWith(expected)))
  if (missing.length) throw new Error('approval fields missing: ' + missing.join(', '))
  const options = (await chooser.locator('option').allTextContents()).map((value) => value.trim()).filter((value) => value && !/^Choose who/.test(value))
  if (JSON.stringify(options) !== JSON.stringify(['A specific person', 'Everyone with a role'])) throw new Error('approval options: ' + JSON.stringify(options))
  const metrics = await drawerMetrics(page, `approval ${width}`, width)
  const axe = await axeDrawer(page, `approval ${width}`)
  const file = await L.shot(page, `unslop-builder-${PREFIX}-approval-${width}`, width)
  return { fields: labels.filter((label) => /Who decides|What they are asked|Details|Remind them after|A reason is needed/.test(label)), options, metrics, axe, file }
}

async function talent(page, width) {
  await openBuilder(page)
  const template = dlg(page).locator('button', { hasText: /Start onboarding when someone is hired/i }).first()
  await template.waitFor({ timeout: 20000 })
  const cardText = normal(await template.innerText())
  if (!/accepted job offer/i.test(cardText)) throw new Error('Talent template help is missing: ' + cardText)
  if (EXPECTED_CARD_META && !cardText.includes(EXPECTED_CARD_META)) throw new Error('Talent card metadata mismatch: ' + cardText)
  const cardFile = await L.shot(page, `unslop-builder-${PREFIX}-talent-card-${width}`, width)
  await template.click()
  await dlg(page).getByLabel(/^Name/).waitFor({ timeout: 20000 })
  await L.sleep(1000)
  const text = normal(await dlg(page).innerText())
  if (!text.includes('Start onboarding for the new hire')) throw new Error('Talent step missing: ' + text.slice(0, 500))
  const fields = await dlg(page).locator('[id^="wfb-step-0-param-"]').count()
  if (fields !== 0) throw new Error('Talent step has ' + fields + ' parameter fields')
  await page.waitForFunction(() => /When a new person joins,[^.]*start onboarding for the new hire\./.test(document.querySelector('[role="dialog"]').innerText.replace(/\s+/g, ' ')), null, { timeout: 30000 })
  const metrics = await drawerMetrics(page, `Talent ${width}`, width)
  const axe = await axeDrawer(page, `Talent ${width}`)
  const file = await L.shot(page, `unslop-builder-${PREFIX}-talent-${width}`, width)
  return { cardText, cardFile, fields, sentence: (normal(await dlg(page).innerText()).match(/When a new person joins,[^.]*\./) || [''])[0], metrics, axe, file }
}

;(async () => {
  const browser = await L.launch()
  const desktop = await L.signedIn(browser, 'a_admin', 1440, 900)
  const phone = await L.signedIn(browser, 'a_admin', 390, 844)

  await check('1440 approval drawer has accepted words and deliberate controls', () => approval(desktop.page, 1440))
  await check('390 approval drawer has accepted words and no small unexplained controls', () => approval(phone.page, 390))

  const talentDesktop = await L.signedIn(browser, 'a_admin', 1440, 900)
  const talentPhone = await L.signedIn(browser, 'a_admin', 390, 844)
  await check('1440 Talent drawer has a no-parameter onboarding step', () => talent(talentDesktop.page, 1440))
  await check('390 Talent drawer has a no-parameter onboarding step without overflow', () => talent(talentPhone.page, 390))

  const problems = { desktop: desktop.problems, phone: phone.problems, talentDesktop: talentDesktop.problems, talentPhone: talentPhone.problems }
  if (Object.values(problems).some((value) => value.console.length || value.page.length || value.requests.length)) throw new Error('browser problems: ' + JSON.stringify(problems))
  console.log('RESULTS', results.filter((row) => row[0] === 'PASS').length, 'pass,', results.filter((row) => row[0] === 'FAIL').length, 'fail')
  console.log('PROBLEMS', JSON.stringify(problems))
  await browser.close()
})().catch((error) => { console.error('FAILED', String(error.message || error).split('\n')[0]); process.exit(1) })
