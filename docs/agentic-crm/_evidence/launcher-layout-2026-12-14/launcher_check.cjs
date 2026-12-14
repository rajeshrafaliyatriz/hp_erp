/* Real-browser check of the launcher panel fixture: one row, no scroll, dropdown placement/clipping/Esc. Run with node (Windows path style). */
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const fs = require('fs')

const S = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/b719bdc8-f43b-44d7-a9ba-7b82ee4960a1/scratchpad'
const SHOTS = `${S}/shots`
const URL = 'http://localhost:3000/launcher-preview-tmp'
fs.mkdirSync(SHOTS, { recursive: true })

const SCENARIOS = [
  { name: 'A-1536x741-dpr1.25', w: 1536, h: 741, dpr: 1.25 },
  { name: 'B-1366x650', w: 1366, h: 650, dpr: 1 },
  { name: 'C-1280x600', w: 1280, h: 600, dpr: 1 },
  { name: 'D-1920x950', w: 1920, h: 950, dpr: 1 },
  { name: 'E-1100x700', w: 1100, h: 700, dpr: 1 },
  { name: 'F-390x844-phone', w: 390, h: 844, dpr: 2 },
]

const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

async function waitForServer() {
  const deadline = Date.now() + 8 * 60 * 1000
  while (Date.now() < deadline) {
    try {
      const res = await fetch(URL)
      if (res.status === 200) return Date.now()
      console.log('server answered', res.status)
    } catch {
      /* not up yet */
    }
    await sleep(3000)
  }
  throw new Error('dev server never answered 200')
}

const measure = () => {
  const q = (s) => document.querySelector(s)
  const dlg = q('#launcher-dialog')
  const scroll = q('#launcher-scroll')
  if (!dlg || !scroll) return { missing: true }
  const d = dlg.getBoundingClientRect()
  const navs = [...document.querySelectorAll('#launcher-dialog nav')]
  const heads = navs.map((n) => {
    const b = n.querySelector('button')
    const r = b.getBoundingClientRect()
    return { text: b.textContent, x: Math.round(r.left), y: Math.round(r.top) }
  })
  const lists = navs.map((n) => {
    const r = n.getBoundingClientRect()
    return { w: Math.round(r.width), h: Math.round(r.height) }
  })
  const truncated = [...document.querySelectorAll('#launcher-dialog li > button span.truncate')]
    .filter((s) => s.scrollWidth > s.clientWidth)
    .map((s) => ({ label: s.textContent, over: s.scrollWidth - s.clientWidth }))
  return {
    truncated,
    viewport: [innerWidth, innerHeight],
    dialog: { x: Math.round(d.left), y: Math.round(d.top), w: Math.round(d.width), h: Math.round(d.height), right: Math.round(d.right), bottom: Math.round(d.bottom) },
    scroll: { scrollHeight: scroll.scrollHeight, clientHeight: scroll.clientHeight, scrollWidth: scroll.scrollWidth, clientWidth: scroll.clientWidth },
    pageScrollWidth: document.documentElement.scrollWidth,
    heads,
    sections: lists,
  }
}

const measureDropdown = () => {
  const list = document.querySelector('ul[aria-label="Agent Management"]')
  if (!list) return { open: false }
  const r = list.getBoundingClientRect()
  const buttons = [...list.querySelectorAll('button')]
  const hits = buttons.map((b) => {
    const br = b.getBoundingClientRect()
    const el = document.elementFromPoint(br.left + br.width / 2, br.top + br.height / 2)
    return { label: b.getAttribute('title'), reachable: !!el && b.contains(el), top: Math.round(br.top), bottom: Math.round(br.bottom) }
  })
  const scroll = document.querySelector('#launcher-scroll')
  const dlg = document.querySelector('#launcher-dialog').getBoundingClientRect()
  const toggle = document.querySelector('button[title="Agent Management"]').getBoundingClientRect()
  return {
    open: true,
    position: getComputedStyle(list).position,
    rect: { x: Math.round(r.left), y: Math.round(r.top), w: Math.round(r.width), h: Math.round(r.height), bottom: Math.round(r.bottom) },
    toggle: { x: Math.round(toggle.left), y: Math.round(toggle.top), w: Math.round(toggle.width), bottom: Math.round(toggle.bottom) },
    insideViewport: r.bottom <= innerHeight && r.top >= 0 && r.right <= innerWidth,
    belowDialogBottomBy: Math.round(r.bottom - dlg.bottom),
    allReachable: hits.every((h) => h.reachable),
    hits,
    scrollAfter: { scrollHeight: scroll.scrollHeight, clientHeight: scroll.clientHeight },
  }
}

;(async () => {
  const t0 = Date.now()
  await waitForServer()
  console.log('server ready after', Math.round((Date.now() - t0) / 1000), 's')

  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const report = []
  try {
    for (const sc of SCENARIOS) {
      const context = await browser.newContext({ viewport: { width: sc.w, height: sc.h }, deviceScaleFactor: sc.dpr })
      await context.addCookies([{ name: 'gtg-session', value: '1', url: 'http://localhost:3000' }])
      const page = await context.newPage()
      const errors = []
      page.on('pageerror', (e) => errors.push('pageerror: ' + String(e).slice(0, 300)))
      page.on('console', (m) => { if (m.type() === 'error') errors.push('console: ' + m.text().slice(0, 300)) })

      const entry = { scenario: sc.name }
      try {
        await page.goto(URL, { waitUntil: 'domcontentloaded', timeout: 120000 })
        await page.waitForSelector('#launcher-dialog nav', { timeout: 120000 })
        await page.evaluate(() => document.fonts.ready)
        await sleep(400)

        entry.closed = await page.evaluate(measure)
        await page.screenshot({ path: `${SHOTS}/${sc.name}-1-closed.png` })

        await page.click('button[title="Agent Management"]')
        await sleep(300)
        if (sc.w < 640) {
          // Below sm the list opens in the flow, inside the panel's scroll box: bring it into view like a thumb would.
          await page.locator('ul[aria-label="Agent Management"]').scrollIntoViewIfNeeded()
          await sleep(300)
        }
        entry.open = await page.evaluate(measureDropdown)
        await page.screenshot({ path: `${SHOTS}/${sc.name}-2-open.png` })

        // Esc: the dropdown first, the panel second.
        await page.keyboard.press('Escape')
        await sleep(150)
        entry.afterEsc1 = { dropdownOpen: (await page.evaluate(measureDropdown)).open, panelOpen: !!(await page.$('#launcher-dialog')) }
        await page.keyboard.press('Escape')
        await sleep(150)
        entry.afterEsc2 = { panelOpen: !!(await page.$('#launcher-dialog')) }

        // Reopen the panel, open the dropdown, choose Run Log.
        await page.click('#preview-trigger')
        await page.waitForSelector('#launcher-dialog nav')
        await page.click('button[title="Agent Management"]')
        await sleep(200)
        await page.click('ul[aria-label="Agent Management"] button[title="Run Log"]')
        await sleep(200)
        entry.chose = { visited: await page.textContent('#visited'), panelOpen: !!(await page.$('#launcher-dialog')) }

        // Reopen and click outside the dropdown but inside the panel (a heading is a link, so use empty panel padding).
        await page.click('#preview-trigger')
        await page.waitForSelector('#launcher-dialog nav')
        await page.click('button[title="Agent Management"]')
        await sleep(200)
        const dlgBox = await (await page.$('#launcher-dialog')).boundingBox()
        await page.mouse.click(dlgBox.x + 4, dlgBox.y + dlgBox.height - 4)
        await sleep(200)
        entry.clickOutsideList = { dropdownOpen: (await page.evaluate(measureDropdown)).open, panelOpen: !!(await page.$('#launcher-dialog')) }
      } catch (e) {
        entry.error = String(e).slice(0, 500)
        try { await page.screenshot({ path: `${SHOTS}/${sc.name}-error.png` }) } catch {}
      }
      entry.errors = errors
      report.push(entry)
      await context.close()
      console.log('done', sc.name)
    }
  } finally {
    await browser.close()
  }
  fs.writeFileSync(`${S}/launcher-check.json`, JSON.stringify(report, null, 2))
  console.log('wrote report')
})().catch((e) => {
  console.error('FATAL', e)
  process.exit(1)
})
