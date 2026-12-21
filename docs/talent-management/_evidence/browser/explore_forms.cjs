/*
 * Opens each Recruitment "Create New" form as the admin and prints every control: label, tag/type/role, whether it is required, and (for selects)
 * how it is built. Output -> OUT_DIR/forms/<name>.json + .png. Read-only: nothing is submitted.
 *   node explore_forms.cjs <label>
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')

const SESSION_DIR = process.env.SESSION_DIR || 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad'
const ORIGIN = 'http://localhost:3000'
const label = process.argv[2] || 'forms'
const outDir = path.join(__dirname, '..', '2026-12-21', label)
fs.mkdirSync(outDir, { recursive: true })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

async function waitContent(page, ms = 180000) {
  const start = Date.now()
  while (Date.now() - start < ms) {
    const ok = await page.evaluate(() => {
      const main = document.querySelector('main') || document.body
      return !!main.querySelector('h1, h2, [role="tablist"]') && main.innerText.trim().length > 200 && !/\bLoading\b/.test(main.innerText)
    }).catch(() => false)
    if (ok) return true
    await sleep(700)
  }
  return false
}

async function describeDialog(page) {
  return page.evaluate(() => {
    const dlg = document.querySelector('[role="dialog"]')
    if (!dlg) return null
    const text = (el) => (el ? el.innerText.trim().replace(/\s+/g, ' ') : '')
    const controls = Array.from(dlg.querySelectorAll('input, textarea, select, button[role="combobox"], [role="combobox"], [role="switch"], [role="checkbox"]')).map((el) => {
      const id = el.id
      const lab = (id && dlg.querySelector(`label[for="${CSS.escape(id)}"]`)) || el.closest('label') || el.parentElement?.querySelector('label')
      return {
        label: text(lab) || el.getAttribute('aria-label') || '',
        tag: el.tagName.toLowerCase(), type: el.getAttribute('type') || '', role: el.getAttribute('role') || '',
        placeholder: el.getAttribute('placeholder') || '', required: el.required || el.getAttribute('aria-required') === 'true',
        value: (el.value || el.innerText || '').toString().slice(0, 40),
      }
    })
    const buttons = Array.from(dlg.querySelectorAll('button')).map((b) => text(b)).filter(Boolean).slice(0, 14)
    return { title: text(dlg.querySelector('h2, [role="heading"]')), controls, buttons }
  })
}

async function main() {
  const sess = JSON.parse(fs.readFileSync(path.join(SESSION_DIR, 'session_admin.json'), 'utf8'))
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  await context.addCookies([{ name: 'gtg-session', value: '1', url: ORIGIN }])
  await context.addInitScript(([u, g]) => { try { localStorage.setItem('userData', u); localStorage.setItem('gtg-session', g) } catch (e) {} }, [JSON.stringify(sess.userData), JSON.stringify(sess.gtgSession)])
  const page = await context.newPage()
  // the HR candidate form calls an external AI provider after saving: never from a test
  await page.route('**/api/screenCandidate', (route) => route.fulfill({ status: 503, contentType: 'application/json', body: '{"error":"disabled in test"}' }))

  await page.goto(ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 180000 })
  console.log('recruitment loaded:', await waitContent(page))

  const out = {}
  for (const item of ['New Job Opening', 'Candidate Apply', 'Schedule Interview', 'Create Offer']) {
    await page.getByRole('button', { name: /Create New/ }).click()
    await page.getByRole('menuitem', { name: item }).click()
    await sleep(2500)
    out[item] = await describeDialog(page)
    await page.screenshot({ path: path.join(outDir, item.replace(/\s+/g, '-').toLowerCase() + '.png') })
    console.log(`${item}: ${out[item] ? out[item].controls.length + ' controls; title=' + out[item].title : 'NO DIALOG'}`)
    await page.keyboard.press('Escape')
    await sleep(800)
  }
  fs.writeFileSync(path.join(outDir, 'forms.json'), JSON.stringify(out, null, 2))
  await browser.close()
}
main().catch((e) => { console.error('ERR', e.message); process.exit(1) })
