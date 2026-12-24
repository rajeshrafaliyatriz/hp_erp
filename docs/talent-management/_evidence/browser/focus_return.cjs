/*
 * Where does keyboard focus go when a dialog or sheet is closed with Escape? (WAI-ARIA dialog pattern: back to the button that opened it.)
 *   node focus_return.cjs
 * LOCAL clone session; nothing is saved. Prints, for each dialog, what has focus right after Escape (tag, text, whether it is the opener).
 */
const fs = require('fs')
const path = require('path')
const { chromium } = require('D:/dev/.cache/npm-cache/_npx/e41f203b7505f1fb/node_modules/playwright-core')
const SESSION_DIR = 'C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/a7b0d76c-1334-4a45-9b3a-938e9587fe71/scratchpad'
const ORIGIN = 'http://localhost:3000'
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const active = (page) => page.evaluate(() => { const el = document.activeElement; if (!el) return 'none'; return `${el.tagName.toLowerCase()}${el.id ? '#' + el.id : ''} "${(el.getAttribute('aria-label') || el.innerText || '').replace(/\s+/g, ' ').trim().slice(0, 40)}" marked=${el.getAttribute('data-kbd-trigger')} connected=${el.isConnected}` })

async function main() {
  const sess = JSON.parse(fs.readFileSync(path.join(SESSION_DIR, 'session_admin.json'), 'utf8'))
  const browser = await chromium.launch({ executablePath: 'D:/dev/.cache/playwright/chromium-1248/chrome-win64/chrome.exe', headless: true })
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } })
  await context.addCookies([{ name: 'gtg-session', value: '1', url: ORIGIN }])
  await context.addInitScript(([u, g]) => { try { localStorage.setItem('userData', u); localStorage.setItem('gtg-session', g) } catch (e) {} }, [JSON.stringify(sess.userData), JSON.stringify(sess.gtgSession)])
  const page = await context.newPage()
  await page.goto(ORIGIN + '/module/talent-management/administration', { waitUntil: 'domcontentloaded', timeout: 240000 })
  for (let i = 0; i < 120; i += 1) { const ok = await page.evaluate(() => (document.querySelector('main') || document.body).innerText.length > 300).catch(() => false); if (ok) break; await sleep(1000) }
  await sleep(3000)
  await page.getByRole('tab', { name: /templates/i }).or(page.getByRole('button', { name: /^templates$/i })).first().click(); await sleep(4000)
  const trigger = page.getByRole('button', { name: /new template/i })
  await trigger.evaluate((el) => el.setAttribute('data-kbd-trigger', '1'))
  await trigger.focus()
  console.log('before open  :', await active(page))
  await page.keyboard.press('Enter'); await sleep(2500)
  console.log('after open   :', await active(page))
  await page.keyboard.press('Escape'); await sleep(2500)
  console.log('after Escape :', await active(page), '| dialogs open:', await page.locator('[role="dialog"]').count())
  const stillThere = await page.locator('[data-kbd-trigger="1"]').count()
  console.log('trigger element still the same node:', stillThere)
  await page.keyboard.press('Tab'); await sleep(300)
  console.log('next Tab goes to:', await active(page))
  await browser.close()
}
main().catch((e) => { console.error('ERR', e.message); process.exit(1) })
