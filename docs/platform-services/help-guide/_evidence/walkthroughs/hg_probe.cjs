#!/usr/bin/env node
/* Exploration helper (not part of a guide): open one route as a demo person, wait for it to settle, print the visible controls and save a full-page screenshot OUTSIDE the repository.
 *   node hg_probe.cjs <who> <route> [outfile.png] [--click "Button name"]...
 * Prints no token and no URL query string. Closes the browser it opens. */
'use strict'
const lib = require('./hg_browser_lib.cjs')
const fs = require('fs')
const path = require('path')

async function main() {
  const args = process.argv.slice(2)
  const clicks = []
  const plain = []
  for (let i = 0; i < args.length; i++) { if (args[i] === '--click') clicks.push(args[++i]); else plain.push(args[i]) }
  const [who, route, out] = plain
  const browser = await lib.launch()
  try {
    const { context, page, problems, flight } = await lib.signedIn(browser, who)
    const ok = await lib.open(page, flight, route)
    console.log(`settled=${ok} url=${page.url().replace(/^https?:\/\/[^/]+/, '').split('?')[0]}`)
    for (const c of clicks) {
      const loc = page.getByRole('button', { name: new RegExp('^\\s*' + c.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\s*$', 'i') }).first()
      const n = await loc.count()
      if (!n) { const t = page.getByText(c, { exact: true }).first(); await t.click(); } else await loc.click()
      await lib.settle(page, flight, { quietMs: 1200 })
      console.log('clicked: ' + c)
    }
    const controls = await page.evaluate(() => {
      const vis = (el) => { const r = el.getBoundingClientRect(); const cs = getComputedStyle(el); return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' }
      const norm = (s) => String(s || '').replace(/\s+/g, ' ').trim()
      const pick = (sel) => Array.from(document.querySelectorAll(sel)).filter(vis).map((e) => norm(e.getAttribute('aria-label') || e.innerText || e.getAttribute('placeholder') || e.getAttribute('title'))).filter(Boolean)
      return {
        headings: pick('h1,h2,h3'),
        buttons: pick('button,[role=button]'),
        links: pick('a[href]').slice(0, 60),
        tabs: pick('[role=tab]'),
        options: pick('[role=option]'),
        fields: Array.from(document.querySelectorAll('input,select,textarea,[role=combobox]')).filter(vis).map((e) => norm(e.getAttribute('aria-label') || (e.id && document.querySelector(`label[for="${e.id}"]`) && document.querySelector(`label[for="${e.id}"]`).innerText) || e.getAttribute('placeholder') || e.name || e.type)),
      }
    })
    for (const [k, v] of Object.entries(controls)) console.log(k + ': ' + JSON.stringify([...new Set(v)]).slice(0, 1800))
    if (out) { fs.mkdirSync(path.dirname(out), { recursive: true }); await page.screenshot({ path: out, fullPage: false }); console.log('screenshot -> ' + out) }
    console.log('console errors: ' + JSON.stringify(problems.console.slice(0, 5)) + ' failed requests: ' + JSON.stringify(problems.requests.slice(0, 8)))
    await context.close()
  } finally {
    await browser.close()
  }
}
main().catch((e) => { console.error(String(e.stack || e).replace(/token=[^&\s]+/g, 'token=***')); process.exit(1) })
