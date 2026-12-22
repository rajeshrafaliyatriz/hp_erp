/* Explore one page as a sentinel person: node au_e2e_explore.cjs <session.json> <person> <path> <png> [--strip] [--wait "text"] [--width 1440] */
const lib = require('./au_e2e_lib.cjs')

async function main() {
  const [sessionFile, who, path, png] = process.argv.slice(2)
  const arg = (name) => { const i = process.argv.indexOf(name); return i > -1 ? process.argv[i + 1] : null }
  const { browser, page, log } = await lib.open(sessionFile, who, Number(arg('--width') || 1440))
  await page.goto(lib.WEB + path, { waitUntil: 'domcontentloaded', timeout: 180000 })
  const needle = arg('--wait')
  if (needle) console.log('waited for "' + needle + '": ' + (await lib.waitText(page, needle)))
  else await page.waitForTimeout(8000)
  await page.waitForTimeout(Number(arg('--settle') || 0))
  if (process.argv.includes('--strip')) {
    await page.getByRole('button', { name: /toggle platform services/i }).first().click({ timeout: 20000 }).catch((e) => console.log('chevron click failed: ' + String(e).slice(0, 120)))
    await page.waitForTimeout(2500)
  }
  await page.screenshot({ path: png })
  console.log('URL: ' + page.url().replace(lib.WEB, ''))
  console.log('--- text ---\n' + (await lib.text(page, 2400)))
  console.log('--- api (' + log.api.length + ') ---\n' + log.api.slice(0, 30).join('\n'))
  console.log('--- requests (' + log.requests.length + ') ---\n' + log.requests.slice(0, 25).join('\n'))
  console.log('--- errors ---\n' + log.errors.slice(0, 8).join('\n'))
  await browser.close()
}
main().catch((e) => { console.error('SCRIPT ERROR: ' + String(e).slice(0, 400)); process.exit(1) })
