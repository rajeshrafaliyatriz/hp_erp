/* A LOOK-ONLY scout of the new Field settings editor as sentinel administrator A (15 Dec 2026): opens it, lists what is on screen (headings, buttons, tabs) and takes one screenshot.
 * It changes nothing. Used to write the real pass's locators from what is actually there.
 *   node Docs/platform-services/field-settings/_evidence/browser/fs_scout.cjs [who] [route]
 */
const lib = require('./fs_browser_lib.cjs')

async function run() {
  const who = process.argv[2] || 'a_admin'
  const route = process.argv[3] || '/platform-services/fields-configuration'
  const browser = await lib.launch()
  try {
    const { page, problems } = await lib.signedIn(browser, who, 1440, 900)
    const started = Date.now()
    await page.goto(lib.WEB + route, { waitUntil: 'domcontentloaded', timeout: 180000 })
    await page.waitForTimeout(4000)
    await lib.settle(page, 60000)
    console.log('loaded in', Math.round((Date.now() - started) / 1000), 's; url', page.url().replace(/token=[^&]+/, 'token=***'))
    console.log('shot', await lib.shot(page, 'scout-' + who, 1440))

    const facts = await page.evaluate(() => ({
      headings: [...document.querySelectorAll('h1,h2,h3,h4')].map((h) => h.textContent.trim().slice(0, 80)),
      buttons: [...document.querySelectorAll('button')].map((b) => (b.getAttribute('aria-label') || b.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 70)).filter(Boolean),
      tabs: [...document.querySelectorAll('[role=tab]')].map((t) => t.textContent.trim().slice(0, 60)),
      select: [...document.querySelectorAll('select')].map((s) => ({ label: s.getAttribute('aria-label') || (s.labels && s.labels[0] && s.labels[0].textContent) || '', options: [...s.options].map((o) => o.textContent.trim()).slice(0, 20) })),
      textStart: (document.body.innerText || '').slice(0, 700),
    }))
    console.log(JSON.stringify(facts, null, 1))
    console.log('page errors:', problems.page.slice(0, 5), 'console errors:', problems.console.slice(0, 5))
    console.log('failed api calls:', problems.requests.slice(0, 10))
    console.log('api calls:', [...new Set(problems.calls)].slice(0, 12))
  } catch (e) {
    console.error('FATAL', String(e).slice(0, 500))
  } finally {
    await browser.close()
  }
}
run()
