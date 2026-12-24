// Lead's real-browser pass over the Help Guide screens (21 Dec 2026). Signs in as SYNTHETIC demo people of dev organisations 19 (test master) and 20.
// Reuses the Track C browser library (settle detection, no token in any log). Screens are saved OUTSIDE the repository.
//   node Docs/platform-services/help-guide/_evidence/hg_lead_browser.cjs <step> [more steps]
// steps: central | open | sheet | phone | author
const path = require('path')
const lib = require('./walkthroughs/hg_browser_lib.cjs')
const SHOTS = process.env.HG_LEAD_SHOTS || 'D:/dev/hg-lead-shots'
require('fs').mkdirSync(SHOTS, { recursive: true })

const log = (...a) => console.log(...a)
const shot = async (page, name) => { const f = path.join(SHOTS, name + '.png'); await page.screenshot({ path: f, fullPage: false }); log('  shot', f); return f }
const text = async (page, n = 700) => (await page.evaluate(() => document.body.innerText)).replace(/\s+/g, ' ').slice(0, n)
const report = (problems) => log('  problems:', JSON.stringify({ console: problems.console.slice(0, 4), page: problems.page.slice(0, 4), requests: problems.requests.slice(0, 8) }))

async function as(browser, who, width = 1440, height = 900) {
  const s = await lib.signedIn(browser, who, { width, height, dsf: 1 })
  s.page.on('pageerror', (e) => log('  PAGEERROR stack:', String(e.stack || e).split('\n').slice(0, 4).join(' | ').slice(0, 400)))
  return s
}
async function go(page, route) {
  await page.goto(lib.WEB + route, { waitUntil: 'domcontentloaded', timeout: 800000 })
  await lib.settle(page).catch(() => {})
}

const steps = {
  async reader(browser) {
    const { page, problems, context } = await as(browser, 'demo20_emp1')
    const seen = []
    let t0 = Date.now()
    const T = () => ((Date.now() - t0) / 1000).toFixed(1) + 's'
    page.on('response', (r) => { if (/help-guides/.test(r.url())) seen.push(`${T()} ${r.status()} ${r.request().method()} ${r.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0]} ${r.headers()['content-type'] || ''}`) })
    page.on('requestfailed', (r) => { if (/help-guides/.test(r.url())) seen.push(`${T()} FAILED ${r.method()} ${r.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0]} ${(r.failure() || {}).errorText}`) })
    await go(page, '/platform-services/help-guide?module=/module/task-management')
    t0 = Date.now()
    await page.locator('text=E2E Probe Guide').first().click({ timeout: 20000 }).catch(() => {})
    let firstIframe = null
    for (let i = 0; i < 60; i++) {
      await page.waitForTimeout(2000)
      if (firstIframe === null && (await page.locator('iframe').count())) firstIframe = T()
      if (firstIframe !== null && i > 8) break
    }
    log('  traffic:\n    ' + seen.join('\n    '))
    log('  iframe first seen at:', firstIframe, '| still opening:', await page.locator('text=Opening the guide').count())
    log('  frames:', page.frames().map((f) => f.url().split('?')[0].slice(0, 90)).join(' | '))
    await shot(page, 'reader-1440')
    report(problems)
    await context.close()
  },
  async sheet(browser) {
    const { page, problems, context } = await as(browser, 'demo20_emp1')
    await go(page, '/module/task-management/my-tasks')
    await shot(page, 'sheet-0-module-screen')
    log('  strip text:', (await page.locator('header, [role=banner]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 200))
    await page.getByRole('button', { name: /toggle platform services/i }).first().click({ timeout: 20000 }).catch((e) => log('  chevron click failed:', String(e).slice(0, 120)))
    const pill = page.getByRole('button', { name: /help guide/i }).first()
    await pill.waitFor({ state: 'visible', timeout: 300000 }).catch(() => {})
    await page.waitForTimeout(1500)
    await shot(page, 'sheet-1-strip-open')
    log('  pill visible:', await pill.isVisible().catch(() => false))
    await pill.click({ timeout: 20000 }).catch((e) => log('  pill click failed:', String(e).slice(0, 120)))
    await page.locator('[role=dialog]').first().waitFor({ state: 'visible', timeout: 120000 }).catch(() => {})
    await page.locator('text=E2E Probe Guide').first().waitFor({ state: 'visible', timeout: 240000 }).catch(() => {})
    await page.waitForTimeout(2000)
    await shot(page, 'sheet-2-open')
    log('  dialog text:', (await page.locator('[role=dialog]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 500))
    await page.keyboard.press('Escape')
    await page.waitForTimeout(1500)
    log('  sheet closed by Escape:', (await page.locator('[role=dialog]').count()) === 0, '| path now:', new URL(page.url()).pathname)
    report(problems)
    await context.close()
  },
  async phone(browser) {
    const { page, problems, context } = await as(browser, 'demo20_emp1', 390, 844)
    await go(page, '/platform-services/help-guide')
    await shot(page, 'phone-1-list')
    const sideways = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1)
    log('  horizontal scroll at 390:', sideways)
    await page.locator('text=E2E Probe Guide').first().click({ timeout: 20000 }).catch(() => {})
    await page.waitForTimeout(10000)
    await shot(page, 'phone-2-reader')
    log('  text:', await text(page, 400))
    report(problems)
    await context.close()
  },
  async author(browser) {
    const { page, problems, context } = await as(browser, 'demo19_admin')
    await go(page, '/documents')
    await shot(page, 'author-1-library')
    log('  text:', await text(page, 500))
    const rail = page.locator('text=Help guides').first()
    log('  rail item "Help guides" visible:', await rail.isVisible().catch(() => false))
    const upload = page.getByRole('button', { name: /upload/i }).first()
    await upload.click({ timeout: 20000 }).catch((e) => log('  upload click failed:', String(e).slice(0, 120)))
    await page.waitForTimeout(2500)
    await shot(page, 'author-2-upload-dialog')
    await page.locator('input[type=file]').first().setInputFiles('C:/Users/MILAN/Downloads/hp_erp/Docs/platform-services/help-guide/output/draft/org-departments.pdf')
    await page.waitForTimeout(3000)
    await shot(page, 'author-3-after-file')
    log('  dialog text after a PDF is chosen:', (await page.locator('[role=dialog]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 900))
    report(problems)
    await context.close()
  },
  async author2(browser) {
    const { page, problems, context } = await as(browser, 'demo19_admin')
    const seen = []
    const t0 = Date.now()
    const T = () => ((Date.now() - t0) / 1000).toFixed(0) + 's'
    page.on('response', (r) => { if (/help-guides/.test(r.url())) seen.push(`${T()} ${r.status()} ${r.request().method()} ${r.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0]}`) })
    await go(page, '/documents')
    await page.getByRole('button', { name: /upload/i }).first().click({ timeout: 30000 })
    await page.waitForTimeout(2000)
    await page.locator('input[type=file]').first().setInputFiles('C:/Users/MILAN/Downloads/hp_erp/Docs/platform-services/help-guide/output/draft/org-departments.pdf')
    const section = page.locator('text=/publish as a Help guide/i').first()
    await section.waitFor({ state: 'visible', timeout: 150000 }).catch(() => {})
    log('  Help section visible:', await section.isVisible().catch(() => false), 'at', T())
    log('  traffic: ' + seen.join(' ; '))
    await shot(page, 'author2-1-dialog')
    if (await section.isVisible().catch(() => false)) {
      await section.click()
      await page.waitForTimeout(3000)
      await shot(page, 'author2-2-section-open')
      log('  dialog text:', (await page.locator('[role=dialog]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 900))
    }
    report(problems)
    await context.close()
  },
  async author3(browser) {
    const { page, problems, context } = await as(browser, 'demo19_admin')
    const seen = []
    page.on('response', (r) => { if (/help-guides|account\/documents/.test(r.url()) && r.request().method() !== 'GET') seen.push(`${r.status()} ${r.request().method()} ${r.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0]}`) })
    await go(page, '/documents')
    await page.getByRole('button', { name: /upload/i }).first().click({ timeout: 30000 })
    await page.waitForTimeout(2000)
    await page.locator('input[type=file]').first().setInputFiles('C:/Users/MILAN/Downloads/hp_erp/Docs/platform-services/help-guide/output/draft/org-departments.pdf')
    const box = page.getByRole('checkbox', { name: /publish as a Help guide/i }).first()
    await box.waitFor({ state: 'visible', timeout: 200000 })
    await box.check()
    await page.getByLabel(/^Module/).first().selectOption({ label: 'Task Management' })
    await page.waitForTimeout(1500)
    await page.getByPlaceholder(/Apply for leave/i).fill('Lead test: create a department').catch((e) => log('  summary fill failed', String(e).slice(0, 100)))
    await shot(page, 'author3-1-filled')
    await page.locator('[role=dialog]').last().getByRole('button', { name: /^upload$/i }).last().click({ timeout: 20000 }).catch((e) => log('  upload click failed', String(e).slice(0, 120)))
    await page.waitForTimeout(40000)
    await shot(page, 'author3-2-after-upload')
    log('  writes: ' + seen.join(' ; '))
    log('  text:', await text(page, 300))
    report(problems)
    await context.close()
  },
  async reader2(browser) {
    const { page, problems, context } = await as(browser, 'demo20_emp1')
    await go(page, '/platform-services/help-guide?module=/module/task-management')
    await page.locator('text=E2E Probe Guide').first().click({ timeout: 60000 })
    const link = page.getByRole('link', { name: /open the pdf/i }).first()
    await link.waitFor({ state: 'visible', timeout: 240000 }).catch(() => {})
    await page.locator('iframe').first().waitFor({ state: 'attached', timeout: 120000 }).catch(() => {})
    await page.waitForTimeout(6000)
    const src = await page.locator('iframe').first().getAttribute('src').catch(() => null)
    log('  iframe fragment:', src ? '#' + src.split('#')[1] : 'none')
    log('  "Open the PDF" link:', await link.isVisible().catch(() => false), '| href kind:', ((await link.getAttribute('href').catch(() => '')) || '').split(':')[0], '| target:', await link.getAttribute('target').catch(() => ''))
    log('  header links:', JSON.stringify(await page.locator('main a, [role=main] a').allInnerTexts().catch(() => [])).slice(0, 300))
    await shot(page, 'reader2-1440')
    report(problems)
    await context.close()
  },
  async author4(browser) {
    const { page, problems, context } = await as(browser, 'demo19_admin')
    await go(page, '/documents')
    await page.getByRole('button', { name: /upload/i }).first().click({ timeout: 60000 })
    await page.waitForTimeout(1500)
    await page.locator('input[type=file]').first().setInputFiles('C:/Users/MILAN/Downloads/hp_erp/Docs/platform-services/help-guide/output/draft/org-departments.pdf')
    const box = page.getByRole('checkbox', { name: /publish as a Help guide/i }).first()
    await box.waitFor({ state: 'visible', timeout: 240000 })
    await box.check()
    await page.waitForTimeout(1500)
    const dlg = page.locator('[role=dialog]').last()
    const bb = await dlg.boundingBox()
    log('  upload dialog with the Help section open: height', Math.round(bb.height), 'px at viewport 900 (top', Math.round(bb.y) + ')')
    await shot(page, 'author4-1-compact')
    await page.keyboard.press('Escape')
    await page.waitForTimeout(1500)
    // open the detail of the Help guide document
    await page.locator('text=Help Guides').first().click({ timeout: 30000 }).catch(() => {})
    await page.waitForTimeout(8000)
    const row = page.locator('text=org-departments').first()
    log('  guide row in the Help Guides folder visible:', await row.isVisible().catch(() => false))
    await row.click({ timeout: 30000 }).catch((e) => log('  row click failed', String(e).slice(0, 100)))
    await page.waitForTimeout(6000)
    const tab = page.getByRole('tab', { name: /help guide/i }).first()
    log('  detail dialog has a Help guide tab:', await tab.isVisible().catch(() => false))
    await tab.click({ timeout: 20000 }).catch(() => {})
    await page.waitForTimeout(8000)
    await shot(page, 'author4-2-detail-help-tab')
    log('  detail dialog text:', (await page.locator('[role=dialog]').last().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 700))
    report(problems)
    await context.close()
  },
  async detail(browser) {
    const { page, problems, context } = await as(browser, 'demo19_admin')
    await go(page, '/documents')
    await page.locator('text=Help Guides').first().click({ timeout: 60000 })
    await page.locator('text=org-departments').first().waitFor({ state: 'visible', timeout: 240000 })
    await page.waitForTimeout(2000)
    await page.locator('[role=button]').filter({ hasText: 'org-departments' }).first().click({ timeout: 30000 })
    await page.locator('[role=dialog]').first().waitFor({ state: 'visible', timeout: 120000 }).catch(() => {})
    await page.waitForTimeout(8000)
    await shot(page, 'detail-1-open')
    log('  dialog buttons:', JSON.stringify(await page.locator('[role=dialog] button').allInnerTexts().catch(() => [])).slice(0, 300))
    const tab = page.locator('[role=dialog] button').filter({ hasText: /^Help guide$/ }).first()
    log('  Help guide tab visible:', await tab.isVisible().catch(() => false))
    await tab.click({ timeout: 20000 }).catch(() => {})
    await page.waitForTimeout(8000)
    await shot(page, 'detail-2-help-tab')
    log('  dialog text:', (await page.locator('[role=dialog]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 800))
    report(problems)
    await context.close()
  },
  async axe(browser) {
    const AXE = 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js'
    const run = async (page, label) => {
      await page.addScriptTag({ path: AXE })
      const v = await page.evaluate(async () => {
        const r = await window.axe.run(document, { resultTypes: ['violations'] })
        return r.violations.map((x) => ({ id: x.id, impact: x.impact, nodes: x.nodes.length, first: (x.nodes[0] && x.nodes[0].target && x.nodes[0].target.join(' ')) || '', detail: x.id === 'color-contrast' ? x.nodes.map((n) => { const d = (n.any[0] && n.any[0].data) || {}; return `${(n.html || '').slice(0, 90)} | fg ${d.fgColor} bg ${d.bgColor} ratio ${d.contrastRatio} need ${d.expectedContrastRatio}` }) : [] }))
      })
      log(`  axe ${label}: ${v.length} violation type(s)`)
      for (const x of v) { log(`    - ${x.impact} ${x.id} x${x.nodes}  e.g. ${x.first.slice(0, 110)}`); for (const d of x.detail) log('        ' + d) }
      return v
    }
    {
      const { page, context } = await as(browser, 'demo20_emp1')
      await go(page, '/platform-services/help-guide?module=/module/task-management')
      await page.locator('text=E2E Probe Guide').first().click({ timeout: 60000 })
      await page.locator('iframe').first().waitFor({ state: 'attached', timeout: 240000 }).catch(() => {})
      await page.waitForTimeout(4000)
      await run(page, 'central screen with a guide open')
      await context.close()
    }
    if (!process.env.HG_SKIP_SHEET) {
      const { page, context } = await as(browser, 'demo20_emp1')
      await go(page, '/module/task-management/my-tasks')
      await page.getByRole('button', { name: /toggle platform services/i }).first().click({ timeout: 20000 }).catch(() => {})
      const pill = page.getByRole('button', { name: /help guide/i }).first()
      await pill.waitFor({ state: 'visible', timeout: 240000 })
      await pill.click()
      await page.locator('text=This module').first().waitFor({ state: 'visible', timeout: 240000 }).catch(() => {})
      await page.waitForTimeout(1500)
      await run(page, 'in-module sheet')
      await context.close()
    }
    {
      const { page, context } = await as(browser, 'demo19_admin')
      await go(page, '/documents')
      await page.getByRole('button', { name: /upload/i }).first().click({ timeout: 60000 })
      await page.locator('input[type=file]').first().setInputFiles('C:/Users/MILAN/Downloads/hp_erp/Docs/platform-services/help-guide/output/draft/org-departments.pdf')
      const box = page.getByRole('checkbox', { name: /publish as a Help guide/i }).first()
      await box.waitFor({ state: 'visible', timeout: 240000 })
      await box.check()
      await page.waitForTimeout(1500)
      await run(page, 'upload dialog with the Help section')
      await context.close()
    }
  },
  // 23 Dec 2026, after the seed of 17 guides into master organisation 6 on dev: the real, populated state, as people of ANOTHER organisation.
  async seeded(browser) {
    const AXE = 'C:/Users/MILAN/Downloads/g2gv0/node_modules/axe-core/axe.min.js'
    const axe = async (page, label) => {
      await page.addScriptTag({ path: AXE })
      const v = await page.evaluate(async () => (await window.axe.run(document, { resultTypes: ['violations'] })).violations.map((x) => ({ id: x.id, impact: x.impact, nodes: x.nodes.length, first: (x.nodes[0] && x.nodes[0].target && x.nodes[0].target.join(' ')) || '' })))
      log(`  axe ${label}: ${v.length} violation type(s)`)
      for (const x of v) log(`    - ${x.impact} ${x.id} x${x.nodes}  e.g. ${x.first.slice(0, 110)}`)
    }
    {
      const { page, problems, context } = await as(browser, 'demo20_emp1')
      await go(page, '/platform-services/help-guide')
      await page.locator('text=Start here: set up your organisation').first().waitFor({ state: 'visible', timeout: 120000 }).catch(() => {})
      await shot(page, 'seeded-1-central-emp20-1440')
      log('  text:', await text(page, 900))
      await page.locator('text=Start here: set up your organisation').first().click({ timeout: 20000 }).catch((e) => log('  click failed', String(e).slice(0, 100)))
      await page.locator('iframe').first().waitFor({ state: 'attached', timeout: 120000 }).catch(() => {})
      await page.waitForTimeout(4000)
      await shot(page, 'seeded-2-reader-emp20-1440')
      log('  iframes:', await page.locator('iframe').count(), '| Open this screen link/button present:', await page.getByRole('link', { name: /open this screen/i }).count())
      await axe(page, 'central, a guide open (employee of org 20)')
      report(problems)
      await context.close()
    }
    {
      const { page, problems, context } = await as(browser, 'demo20_emp1', 390, 844)
      await go(page, '/platform-services/help-guide')
      await page.locator('text=Start here: set up your organisation').first().waitFor({ state: 'visible', timeout: 120000 }).catch(() => {})
      await shot(page, 'seeded-3-phone-list')
      log('  horizontal scroll at 390:', await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1))
      await page.locator('text=Start here: set up your organisation').first().click({ timeout: 20000 }).catch(() => {})
      await page.waitForTimeout(8000)
      await shot(page, 'seeded-4-phone-reader')
      log('  horizontal scroll at 390 with a guide open:', await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1))
      report(problems)
      await context.close()
    }
    {
      const { page, problems, context } = await as(browser, 'demo19_admin')
      await go(page, '/module/organizational-management/organization-setup/organization-profile')
      await page.getByRole('button', { name: /toggle platform services/i }).first().click({ timeout: 20000 }).catch((e) => log('  chevron click failed:', String(e).slice(0, 100)))
      const pill = page.getByRole('button', { name: /help guide/i }).first()
      await pill.waitFor({ state: 'visible', timeout: 240000 }).catch(() => {})
      await pill.click({ timeout: 20000 }).catch((e) => log('  pill click failed:', String(e).slice(0, 100)))
      await page.locator('[role=dialog]').first().waitFor({ state: 'visible', timeout: 120000 }).catch(() => {})
      await page.waitForTimeout(3000)
      await shot(page, 'seeded-5-sheet-profile-admin19')
      log('  sheet text:', (await page.locator('[role=dialog]').first().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 700))
      await axe(page, 'in-module sheet on Organization Profile (admin of org 19)')
      report(problems)
      await context.close()
    }
  },
  // 23 Dec 2026: keyboard-only walk of the Help guide screens (no mouse): Tab order, Enter on a guide, Escape and the return of focus.
  async keyboard(browser) {
    const name = (page) => page.evaluate(() => {
      const e = document.activeElement
      if (!e || e === document.body) return 'BODY'
      const label = e.getAttribute('aria-label') || (e.labels && e.labels[0] && e.labels[0].innerText) || e.innerText || e.getAttribute('placeholder') || e.getAttribute('title') || e.getAttribute('alt') || ''
      return `${e.tagName.toLowerCase()}${e.getAttribute('role') ? '[' + e.getAttribute('role') + ']' : ''} "${label.replace(/\s+/g, ' ').trim().slice(0, 60)}"`
    })
    {
      const { page, problems, context } = await as(browser, 'demo20_emp1')
      await go(page, '/platform-services/help-guide')
      await page.locator('text=Start here: set up your organisation').first().waitFor({ state: 'visible', timeout: 120000 }).catch(() => {})
      await page.locator('h1').first().focus().catch(() => {})
      await page.evaluate(() => { const s = document.querySelector('input[aria-label="Search guides"]'); if (s) s.focus() })
      log('  start focus:', await name(page))
      const seq = []
      for (let i = 0; i < 22; i++) { await page.keyboard.press('Tab'); seq.push(await name(page)) }
      log('  Tab order from the search box:\n    ' + seq.map((s, i) => `${i + 1}. ${s}`).join('\n    '))
      // open a guide with the keyboard only: focus the guide row by tabbing to it, press Enter
      await page.evaluate(() => { const s = document.querySelector('input[aria-label="Search guides"]'); if (s) s.focus() })
      let found = null
      for (let i = 0; i < 30 && !found; i++) { await page.keyboard.press('Tab'); const n = await name(page); if (/Start here: attendance/i.test(n)) found = n }
      log('  reached a guide row by Tab:', found)
      if (found) {
        await page.keyboard.press('Enter')
        await page.locator('iframe').first().waitFor({ state: 'attached', timeout: 120000 }).catch(() => {})
        await page.waitForTimeout(2500)
        log('  after Enter: iframe present =', (await page.locator('iframe').count()) > 0, '| focus now:', await name(page))
        const yes = page.getByRole('button', { name: /^Yes$/ }).first()
        await yes.focus().catch(() => {})
        log('  the "Yes" feedback button can take focus:', await yes.evaluate((e) => e === document.activeElement).catch(() => false))
      }
      report(problems)
      await context.close()
    }
    {
      const { page, problems, context } = await as(browser, 'demo19_admin')
      await go(page, '/module/organizational-management/organization-setup/organization-profile')
      await page.getByRole('button', { name: /toggle platform services/i }).first().click({ timeout: 20000 }).catch(() => {})
      const pill = page.getByRole('button', { name: /help guide/i }).first()
      await pill.waitFor({ state: 'visible', timeout: 240000 }).catch(() => {})
      await pill.focus()
      log('  pill focused by keyboard route:', await name(page))
      await page.keyboard.press('Enter')
      await page.locator('[role=dialog]').first().waitFor({ state: 'visible', timeout: 120000 }).catch(() => {})
      await page.waitForTimeout(1500)
      const inDialog = await page.evaluate(() => !!document.activeElement && !!document.activeElement.closest('[role=dialog]'))
      log('  sheet opened by Enter; focus is inside the sheet:', inDialog, '|', await name(page))
      const seq = []
      for (let i = 0; i < 14; i++) { await page.keyboard.press('Tab'); seq.push((await name(page)) + ((await page.evaluate(() => !!document.activeElement.closest('[role=dialog]'))) ? '' : '  <-- OUTSIDE the sheet')) }
      log('  Tab inside the sheet:\n    ' + seq.map((s, i) => `${i + 1}. ${s}`).join('\n    '))
      await page.keyboard.press('Escape')
      await page.waitForTimeout(1200)
      log('  Escape closed the sheet:', (await page.locator('[role=dialog]').count()) === 0, '| focus returned to:', await name(page))
      report(problems)
      await context.close()
    }
  },
  async central(browser) {
    const { page, problems, context } = await as(browser, 'demo20_emp1')
    await go(page, '/platform-services/help-guide')
    await shot(page, 'central-emp20-1440')
    log('  h1:', await page.locator('h1').first().innerText().catch(() => '-'))
    log('  text:', await text(page))
    report(problems)
    await context.close()
  },
  async open(browser) {
    const { page, problems, context } = await as(browser, 'demo20_emp1')
    await go(page, '/platform-services/help-guide?module=/module/task-management')
    await shot(page, 'central-module-1440')
    const row = page.locator('text=E2E Probe Guide').first()
    log('  guide row visible:', await row.isVisible().catch(() => false))
    await row.click({ timeout: 15000 }).catch((e) => log('  click failed', String(e).slice(0, 120)))
    await page.waitForTimeout(6000)
    await shot(page, 'central-reader-1440')
    log('  iframes:', await page.locator('iframe').count(), '| text:', await text(page, 500))
    report(problems)
    await context.close()
  },
}

;(async () => {
  const want = process.argv.slice(2)
  const browser = await lib.launch()
  try {
    for (const s of want) { log('== ' + s); await steps[s](browser) }
  } finally { await browser.close() }
})().catch((e) => { console.error('RUN ERROR', e.message); process.exit(1) })
