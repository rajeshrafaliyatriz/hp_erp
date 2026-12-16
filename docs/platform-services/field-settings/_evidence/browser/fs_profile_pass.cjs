/* S7: read-only custom fields on Employee Profile and My Profile. */
const lib = require('./fs_browser_lib.cjs')
const results = { started: new Date().toISOString(), web: lib.WEB, checks: [], screenshots: [], cases: [], problems: {} }
const check = (name, ok, detail) => { results.checks.push({ name, ok: Boolean(ok), detail: detail === undefined ? undefined : String(detail).slice(0, 240) }); console.log(ok ? '  ok   ' : '  FAIL ', name, ok ? '' : (detail === undefined ? '' : `-> ${String(detail).slice(0, 180)}`)) }
const bodyText = (page) => page.locator('body').innerText()
async function visit(browser, { who, width, route, screen, expectBlock }) {
  const { page, context, problems } = await lib.signedIn(browser, who, width, 820)
  const label = `${who}-${screen}-${width}`
  try {
    await page.goto(lib.WEB + route, { waitUntil: 'domcontentloaded', timeout: 120000 })
    await lib.sleep(3000)
    await lib.settle(page, 180000)
    if (screen.startsWith('my-profile')) await page.waitForSelector('text=Your record at work', { timeout: 30000 })
    else if (expectBlock) { await page.waitForSelector('h1:has-text("Employee Profiles")', { timeout: 30000 }); await page.getByRole('heading', { name: 'Additional details', exact: true }).waitFor({ state: 'visible', timeout: 90000 }) }
    else await page.waitForSelector('text=You don\'t have access to this screen', { timeout: 30000 })
    await lib.sleep(1500)
    const text = await bodyText(page)
    const heading = page.getByRole('heading', { name: 'Additional details', exact: true })
    const headingCount = await heading.count()
    const section = headingCount > 0 ? heading.first().locator('xpath=ancestor::section[1]') : page.locator('section').filter({ hasText: 'Additional details' }).first()
    const controls = headingCount > 0 ? await section.locator('input, select, textarea, button').count() : 0
    check(`${label}: ${expectBlock ? 'shows' : 'does not show'} Additional details`, expectBlock ? headingCount === 1 : headingCount === 0, text.includes('Additional details') ? 'heading found' : 'heading absent')
    if (expectBlock) check(`${label}: Additional details has no edit controls`, headingCount === 1 && controls === 0, `headingCount=${headingCount} controls=${controls}`)
    const shot = await lib.shot(page, `s7-${label}`, width)
    results.screenshots.push(shot)
    results.cases.push({ who, width, screen, route, headingCount, controls, expectedBlock: expectBlock, url: page.url() })
    results.problems[label] = { page: problems.page.slice(0, 5), console: problems.console.slice(0, 5), requests: problems.requests.slice(0, 8) }
  } finally { await context.close() }
}
async function main() {
  const browser = await lib.launch()
  try {
    for (const width of [1440, 390]) {
      await visit(browser, { who: 'a_emp', width, route: '/settings?s=profile', screen: 'my-profile', expectBlock: true })
      await visit(browser, { who: 'a_emp', width, route: '/module/talent-management/employee-profiles', screen: 'employee-profile-denied', expectBlock: false })
      await visit(browser, { who: 'a_hr', width, route: '/settings?s=profile', screen: 'my-profile', expectBlock: true })
      await visit(browser, { who: 'a_hr', width, route: '/module/talent-management/employee-profiles?user=842', screen: 'employee-profile', expectBlock: true })
    }
    await visit(browser, { who: 'c_emp', width: 1440, route: '/settings?s=profile', screen: 'my-profile-empty-org', expectBlock: false })
  } catch (error) { results.fatal = String(error).slice(0, 500); console.error('FATAL', results.fatal) }
  finally { results.finished = new Date().toISOString(); results.passed = results.checks.filter((item) => item.ok).length; results.failed = results.checks.filter((item) => !item.ok).length; require('fs').writeFileSync(require('path').join(__dirname, 'profile-pass-results.json'), JSON.stringify(results, null, 2)); console.log(`\n${results.passed} checks passed, ${results.failed} failed${results.fatal ? ` (FATAL: ${results.fatal.slice(0, 120)})` : ''}`); await browser.close() }
}
main()
