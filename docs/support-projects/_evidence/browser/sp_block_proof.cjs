/* Proof that the browser library blocks every outside host (16 Dec 2026). It asks the page to POST to a host that is not this machine (an unresolvable .invalid name, so nothing could ever be reached
 * even if the block failed) and to localhost for contrast; the first must fail and be listed in problems.blocked, the second must not be blocked. Exit 0 = the block works. */
const lib = require('./sp_browser_lib.cjs')
;(async () => {
  const browser = await lib.launch()
  const { context, page, problems } = await lib.signedIn(browser, 'a_admin')
  await page.goto('about:blank')
  const outside = await page.evaluate(() => fetch('https://block-test.invalid/webhook-test/task-assigned', { method: 'POST', body: '{}' }).then(() => 'went out').catch((e) => 'failed: ' + e.message))
  const inside = await page.evaluate(() => fetch('http://127.0.0.1:1/never-listening', { method: 'GET' }).then(() => 'answered').catch((e) => 'failed: ' + e.message))
  console.log('outside host  ->', outside)
  console.log('this machine  ->', inside, '(a closed local port: a connection error is expected, and it is NOT counted as blocked)')
  console.log('problems.blocked =', JSON.stringify(problems.blocked))
  const ok = /failed/.test(outside) && problems.blocked.some((b) => b.host === 'block-test.invalid') && !problems.blocked.some((b) => b.host === '127.0.0.1')
  console.log(ok ? 'BLOCK PROOF: PASS' : 'BLOCK PROOF: FAIL')
  await context.close(); await browser.close()
  process.exit(ok ? 0 : 1)
})().catch((e) => { console.error(e); process.exit(2) })
