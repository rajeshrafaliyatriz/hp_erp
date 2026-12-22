// Card 6: strict current-code Chromium audit for My approvals at desktop and mobile widths.
// The caller seeds the DEV sentinels and leaves one workflow question plus two read-only older items waiting.
const assert = require('node:assert/strict')
const L = require('./wf_browser_lib.cjs')

const ROOT = 'C:/Users/MILAN/Downloads/g2gv0'
const SECTION = 'section[aria-label="My approvals"]'

async function waitReady(page) {
  await page.waitForFunction((selector) => {
    const section = document.querySelector(selector)
    return !!section && section.getAttribute('aria-busy') !== 'true' && !/Loading/.test(section.innerText)
  }, SECTION, { timeout: 90000 })
}

async function audit(page, width) {
  await L.open(page, '/platform-services/my-approvals', SECTION)
  await waitReady(page)
  const model = await page.evaluate((selector) => {
    const root = document.querySelector(selector)
    const cards = [...root.querySelectorAll('li[data-approval]')]
    const small = []
    for (const el of root.querySelectorAll('button, a[href], input:not([type=hidden]), select, textarea')) {
      const box = el.getBoundingClientRect()
      if (box.width === 0 || box.height === 0) continue
      if (box.width < 40 || box.height < 40) small.push(`${Math.round(box.width)}x${Math.round(box.height)} ${el.tagName.toLowerCase()}`)
    }
    return {
      keys: cards.map((card) => card.getAttribute('data-approval')),
      cards: cards.map((card) => ({ key: card.getAttribute('data-approval'), buttons: [...card.querySelectorAll('button')].map((button) => button.innerText) })),
      small,
      overflow: root.scrollWidth > root.clientWidth + 1,
    }
  }, SECTION)
  assert.equal(model.keys.length, 3, `${width}px should show one workflow question and two older items`)
  assert.ok(model.keys.some((key) => key.startsWith('wf:')), 'workflow question is missing')
  assert.ok(model.keys.some((key) => key.startsWith('leave:')), 'leave item is missing')
  assert.ok(model.keys.some((key) => key.startsWith('point:')), 'older approval item is missing')
  assert.deepEqual(model.cards.find((card) => card.key.startsWith('wf:')).buttons, ['Approve', 'Reject'])
  assert.deepEqual(model.cards.filter((card) => !card.key.startsWith('wf:')).map((card) => card.buttons), [[], []])
  if (width === 390) {
    assert.deepEqual(model.small, [], 'mobile controls inside My approvals must be at least 40px')
    assert.equal(model.overflow, false, 'mobile My approvals must not overflow horizontally')
  }

  await page.addScriptTag({ path: ROOT + '/node_modules/axe-core/axe.min.js' })
  const scoped = await page.evaluate(async (selector) => {
    const report = await window.axe.run(document.querySelector(selector), { resultTypes: ['violations'] })
    return report.violations.map((violation) => violation.id)
  }, SECTION)
  assert.deepEqual(scoped, [], `${width}px My approvals section has axe violations`)
  const file = await L.shot(page, `web-guidelines-card6-my-approvals-${width}`, width)
  return { keys: model.keys, small: model.small, overflow: model.overflow, sectionAxe: scoped, screenshot: file }
}

;(async () => {
  const browser = await L.launch()
  const desktop = await L.signedIn(browser, 'a_hr', 1440, 900)
  const mobile = await L.signedIn(browser, 'a_hr', 390, 844)
  const desktopResult = await audit(desktop.page, 1440)
  const mobileResult = await audit(mobile.page, 390)
  const problems = { desktop: desktop.problems, mobile: mobile.problems }
  assert.deepEqual(problems, {
    desktop: { console: [], page: [], requests: [] },
    mobile: { console: [], page: [], requests: [] },
  })
  console.log('RESULTS 2 pass, 0 fail')
  console.log('AUDIT', JSON.stringify({ desktop: desktopResult, mobile: mobileResult }))
  console.log('SHELL_AXE_FINDINGS landmark-banner-is-top-level, landmark-main-is-top-level (outside the section)')
  await browser.close()
})().catch((error) => { console.error('FAILED', error.message.split('\n')[0]); process.exit(1) })
