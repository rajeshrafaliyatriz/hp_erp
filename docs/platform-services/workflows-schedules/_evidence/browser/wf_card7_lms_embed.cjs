const assert = require('node:assert/strict')
const L = require('./wf_browser_lib.cjs')

const ROOT = 'C:/Users/MILAN/Downloads/g2gv0'
const SECTION = 'section[aria-label="Learning workflows"]'
const LMS_PATH = '/module/4/75/80'

async function waitReady(page) {
  await page.waitForFunction((selector) => {
    const section = document.querySelector(selector)
    if (!section) return false
    return Boolean(section.querySelector('[data-automation]') || /No workflows yet|No workflow matches|Nothing needs attention/.test(section.innerText))
  }, SECTION, { timeout: 120000 })
}

async function sectionModel(page) {
  return page.evaluate((selector) => {
    const root = document.querySelector(selector)
    if (!root) throw new Error('Learning workflows section is missing')
    const small = []
    for (const element of root.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea')) {
      const box = element.getBoundingClientRect()
      if (box.width === 0 || box.height === 0) continue
      if (box.width < 40 || box.height < 40) small.push(`${Math.round(box.width)}x${Math.round(box.height)} ${element.tagName.toLowerCase()}`)
    }
    return {
      rows: [...root.querySelectorAll('[data-automation]')].map((row) => ({ id: row.getAttribute('data-automation'), text: row.innerText.replace(/\s+/g, ' ') })),
      small,
      overflow: root.scrollWidth > root.clientWidth + 1,
    }
  }, SECTION)
}

async function scopedAxe(page) {
  await page.addScriptTag({ path: `${ROOT}/node_modules/axe-core/axe.min.js` })
  return page.evaluate(async (selector) => {
    const result = await window.axe.run(document.querySelector(selector), { resultTypes: ['violations'] })
    return result.violations.map((violation) => violation.id)
  }, SECTION)
}

function automationQuery(url) {
  const parsed = new URL(url)
  return parsed.pathname === '/api/platform/automations' ? parsed.searchParams : null
}

;(async () => {
  const browser = await L.launch()
  const desktop = await L.signedIn(browser, 'a_admin', 1440, 900)
  const mobile = await L.signedIn(browser, 'a_admin', 390, 844)
  const desktopRequests = []
  const shell404 = { desktop: [], mobile: [] }
  desktop.page.on('request', (request) => {
    if (request.url().includes('/api/platform/automations')) desktopRequests.push(request.url())
  })
  desktop.page.on('response', (response) => { if (response.status() === 404) shell404.desktop.push(response.url()) })
  mobile.page.on('response', (response) => { if (response.status() === 404) shell404.mobile.push(response.url()) })

  await L.open(desktop.page, LMS_PATH, SECTION)
  await waitReady(desktop.page)
  assert.ok((await desktop.page.locator('h2').allTextContents()).some((text) => /Learning workflows/.test(text)), 'the LMS dashboard owns the workflow section')
  const initialList = desktopRequests.map(automationQuery).find(Boolean)
  assert.ok(initialList, 'the LMS screen reads the workflow list')
  assert.equal(initialList.get('module'), 'lms', 'the embedded LMS panel asks only for LMS workflows')

  const panel = desktop.page.locator(SECTION)
  await panel.getByRole('button', { name: 'New workflow' }).first().click()
  const dialog = desktop.page.locator('[role="dialog"]')
  await dialog.waitFor({ state: 'visible', timeout: 20000 })
  await desktop.page.waitForFunction(() => [...document.querySelectorAll('[role="dialog"] button')].some((button) => /start from scratch/i.test(button.innerText)), null, { timeout: 60000 })
  await dialog.getByRole('button', { name: /start from scratch/i }).click()
  await dialog.locator('input[name="name"]').fill('LMS dashboard nudge')
  await dialog.locator('select[name="scope"]').selectOption('tenant')
  await dialog.locator('input[name="trigger-kind"][value="manual"]').check()
  await dialog.getByRole('button', { name: 'Add a step' }).click()
  await dialog.getByRole('option', { name: /put people on a course/i }).click()
  await dialog.locator('select[name="to"]').selectOption('owner')
  await dialog.locator('button').filter({ hasText: /Choose a course/ }).first().click()
  await dialog.getByRole('option', { name: 'WF LMS Sentinel Course' }).click()
  await dialog.getByRole('button', { name: /Save and switch on/i }).click()
  try {
    await desktop.page.waitForSelector('[data-automation]', { timeout: 60000 })
  } catch (error) {
    console.log('POST_SAVE_URL', desktop.page.url())
    console.log('POST_SAVE_BODY', (await desktop.page.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 1800))
    console.log('POST_SAVE_ROWS', await desktop.page.locator('[data-automation]').count())
    console.log('POST_SAVE_DIALOGS', await desktop.page.locator('[role="dialog"]').count())
    console.log('POST_SAVE_PROBLEMS', JSON.stringify(desktop.problems))
    console.log('POST_SAVE_AUTOMATION_REQUESTS', JSON.stringify(desktopRequests))
    console.log('POST_SAVE_SHOT', await L.shot(desktop.page, 'card7-lms-post-save-failure', 1440))
    throw error
  }
  const row = desktop.page.locator('[data-automation]', { hasText: 'LMS dashboard nudge' }).first()
  await row.waitFor({ state: 'visible', timeout: 30000 })
  const sentence = (await row.innerText()).replace(/\s+/g, ' ')
  assert.match(sentence, /LMS dashboard nudge|Every|remind|tell/i, 'the workflow row has a plain sentence')
  assert.doesNotMatch(sentence, /Area:/, 'the module panel does not expose another module selector')

  const rowButtons = await row.getByRole('button').evaluateAll((buttons) => buttons.map((button) => ({ text: button.innerText, aria: button.getAttribute('aria-label'), disabled: button.hasAttribute('disabled') })))
  console.log('ROW_BUTTONS', JSON.stringify(rowButtons))
  await row.getByRole('button', { name: /Run now: LMS dashboard nudge/i }).click()
  await desktop.page.waitForFunction((name) => document.body.innerText.includes(name) && /Started|waiting to start|run was started|within a minute/i.test(document.body.innerText), 'LMS dashboard nudge', { timeout: 30000 })
  await panel.getByRole('tab', { name: 'History' }).click()
  await desktop.page.waitForSelector('button[aria-label^="Open this run of LMS dashboard nudge"]', { timeout: 60000 })
  await desktop.page.locator('button[aria-label^="Open this run of LMS dashboard nudge"]').first().click()
  const runDrawer = desktop.page.locator('[role="dialog"]').last()
  await runDrawer.waitFor({ state: 'visible', timeout: 20000 })
  const runText = (await runDrawer.innerText()).replace(/\s+/g, ' ')
  assert.match(runText, /LMS dashboard nudge/, 'the LMS run is visible in its drawer')
  assert.match(runText, /Asha|pressed Run|tell you|remind|Done|Waiting/i, 'the run has a plain-language story')

  const desktopModel = await sectionModel(desktop.page)
  const desktopAxe = await scopedAxe(desktop.page)
  assert.deepEqual(desktopAxe, [], 'desktop LMS workflow section has no axe violations')
  const desktopShot = await L.shot(desktop.page, 'card7-lms-embed-desktop', 1440)

  await L.open(mobile.page, LMS_PATH, SECTION)
  await waitReady(mobile.page)
  const mobileModel = await sectionModel(mobile.page)
  assert.ok(mobileModel.rows.some((row) => row.text.includes('LMS dashboard nudge')), 'mobile LMS dashboard shows the created workflow')
  assert.deepEqual(mobileModel.small, [], 'mobile LMS workflow controls are at least 40px')
  assert.equal(mobileModel.overflow, false, 'mobile LMS workflow panel does not overflow')
  const mobileAxe = await scopedAxe(mobile.page)
  assert.deepEqual(mobileAxe, [], 'mobile LMS workflow section has no axe violations')
  const mobileShot = await L.shot(mobile.page, 'card7-lms-embed-mobile', 390)

  const shellAxe = await L.axe(mobile.page)
  const shellFindings = shellAxe.filter((item) => item.id === 'landmark-banner-is-top-level' || item.id === 'landmark-main-is-top-level').map((item) => item.id)
  assert.deepEqual(shellFindings.sort(), ['landmark-banner-is-top-level', 'landmark-main-is-top-level'])
  const shell404Paths = { desktop: shell404.desktop.map((url) => new URL(url).pathname), mobile: shell404.mobile.map((url) => new URL(url).pathname) }
  assert.deepEqual(shell404Paths, { desktop: ['/_vercel/insights/script.js'], mobile: ['/_vercel/insights/script.js'] }, 'the only local 404 is the unowned analytics shell asset')
  const unexpectedProblems = (problems) => ({ console: problems.console.filter((message) => !/Failed to load resource: the server responded with a status of 404/.test(message)), page: problems.page, requests: problems.requests })
  assert.deepEqual({ desktop: unexpectedProblems(desktop.problems), mobile: unexpectedProblems(mobile.problems) }, {
    desktop: { console: [], page: [], requests: [] },
    mobile: { console: [], page: [], requests: [] },
  })
  const workflowQueries = desktopRequests.map(automationQuery).filter(Boolean)
  assert.ok(workflowQueries.some((query) => query.get('module') === 'lms'), 'the workflow list request is module-scoped')
  console.log('RESULTS 7 pass, 0 fail')
  console.log('RUN_SENTENCE', sentence)
  console.log('RUN_DRAWER', runText)
  console.log('DESKTOP', JSON.stringify({ model: desktopModel, axe: desktopAxe, screenshot: desktopShot }))
  console.log('MOBILE', JSON.stringify({ model: mobileModel, axe: mobileAxe, screenshot: mobileShot }))
  console.log('SHELL_AXE_FINDINGS', shellFindings.join(','))
  console.log('SHELL_404_RESOURCES', JSON.stringify(shell404Paths))
  console.log('AUTOMATION_REQUESTS', JSON.stringify(workflowQueries.map((query) => query.toString())))
  await browser.close()
})().catch((error) => { console.error('FAILED', error.stack || error.message); process.exit(1) })
